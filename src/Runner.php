<?php
/**
 * Queues, runs and finishes smoke tests.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * The life of a run: queued (debounced, so a batch of updates makes one run),
 * running (the server tier checks every key URL), waiting for a browser (the
 * browser tier runs on the next admin page view), done or failed.
 *
 * Each result is compared with the baseline for its URL and tier: the last
 * green result, or one an admin accepted.
 */
class Runner implements Service {

	/** Triggers that come from changes to the site and are debounced. */
	public const AUTOMATIC = array( 'update', 'install', 'theme', 'deploy' );

	/** Most times a run waits for maintenance mode to end. */
	private const MAINTENANCE_TRIES = 20;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Storage.
	 *
	 * @var Runs
	 */
	private Runs $runs;

	/**
	 * Key URLs.
	 *
	 * @var Urls
	 */
	private Urls $urls;

	/**
	 * The server tier.
	 *
	 * @var Checker
	 */
	private Checker $checker;

	/**
	 * Error attribution.
	 *
	 * @var Attribution
	 */
	private Attribution $attribution;

	/**
	 * What the site can do, compared run to run.
	 *
	 * @var Capabilities|null
	 */
	private ?Capabilities $capabilities;

	/**
	 * The shop walk, or null to skip it.
	 *
	 * @var Shop|null
	 */
	private ?Shop $shop;

	/**
	 * The coverage set.
	 *
	 * @var Coverage|null
	 */
	private ?Coverage $coverage;

	/**
	 * Runs to start at the end of this request, when WP-Cron is off.
	 *
	 * @var int[]
	 */
	private array $at_shutdown = array();

	/**
	 * What the last baseline acceptance replaced.
	 *
	 * @var array[]
	 */
	private array $last_baseline_changes = array();

	/**
	 * Sets up the runner.
	 *
	 * @param Settings     $settings    Settings.
	 * @param Runs         $runs        Storage.
	 * @param Urls         $urls        Key URLs.
	 * @param Checker      $checker     The server tier.
	 * @param Attribution  $attribution Error attribution.
	 * @param Coverage     $coverage     The coverage set, or null to check key URLs only.
	 * @param Capabilities $capabilities What the site can do, or null to skip that check.
	 * @param Shop         $shop         The shop walk, or null to skip it.
	 */
	public function __construct( Settings $settings, Runs $runs, Urls $urls, Checker $checker, Attribution $attribution, ?Coverage $coverage = null, ?Capabilities $capabilities = null, ?Shop $shop = null ) {
		$this->coverage     = $coverage;
		$this->capabilities = $capabilities;
		$this->shop         = $shop;
		$this->settings     = $settings;
		$this->runs         = $runs;
		$this->urls         = $urls;
		$this->checker      = $checker;
		$this->attribution  = $attribution;
	}

	/**
	 * Hooks the scheduled runs.
	 */
	public function register(): void {
		add_action( Schema::RUN_HOOK, array( $this, 'scheduled' ) );
		add_action( Schema::DAILY_HOOK, array( $this, 'daily' ) );
		add_action( 'init', array( $this, 'schedule_daily' ) );
		add_action( 'axle_smoke_test_run_now', array( $this, 'run_now' ) );
	}

	/**
	 * Queues a full run for another plugin that asked for one.
	 *
	 * @param string $source Who asks, for example axle-read-only-mode. It comes back as the run's source.
	 */
	public function run_now( $source = '' ): void {
		$source = sanitize_key( (string) $source );
		$source = '' === $source ? 'external' : $source;

		$this->queue(
			'manual',
			array(
				'reason' => $source,
				'source' => $source,
			)
		);
	}

	/**
	 * The plugin's settings.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Storage, for the screens and commands.
	 *
	 * @return Runs
	 */
	public function runs(): Runs {
		return $this->runs;
	}

	/**
	 * The coverage set, for the screens and commands.
	 *
	 * @return Coverage|null
	 */
	public function coverage(): ?Coverage {
		return $this->coverage;
	}

	/**
	 * Key URLs, for the screens and commands.
	 *
	 * @return Urls
	 */
	public function urls(): Urls {
		return $this->urls;
	}

	/**
	 * Triggers that may start a run on their own.
	 *
	 * @return string[]
	 */
	public function enabled_triggers(): array {
		$enabled = (array) $this->settings->get( 'triggers' );

		/**
		 * Filters which events start a run on their own: update, install, theme and deploy.
		 *
		 * @param string[] $triggers Default from the settings: all four.
		 */
		$filtered = (array) apply_filters( 'axle_smoke_test_triggers', $enabled );

		return array_values( array_intersect( Settings::TRIGGERS, $filtered ) );
	}

	/**
	 * Seconds to wait after the last change before a queued run starts.
	 *
	 * @return int
	 */
	public static function debounce(): int {
		/**
		 * Filters how long a run waits after the last change in a batch of updates.
		 *
		 * @param int $seconds Default 60. Clamped to 0 to 3600.
		 */
		return Settings::filtered_int( 'debounce_seconds', 60, 0, HOUR_IN_SECONDS );
	}

	/**
	 * Queues a run. Changes that come in while a run waits join that run.
	 *
	 * @param string $trigger One of Runs::TRIGGERS.
	 * @param array  $context items, reason, urls.
	 * @param int    $user_id Who caused it.
	 * @return int Run ID, 0 when the trigger is switched off.
	 */
	public function queue( string $trigger, array $context = array(), int $user_id = 0 ): int {
		if ( in_array( $trigger, self::AUTOMATIC, true ) && ! in_array( $trigger, $this->enabled_triggers(), true ) ) {
			return 0;
		}

		$delay   = in_array( $trigger, self::AUTOMATIC, true ) ? self::debounce() : 0;
		$waiting = in_array( $trigger, self::AUTOMATIC, true ) ? $this->runs->latest( array( 'queued' ) ) : null;

		if ( $waiting && in_array( $waiting['trigger_type'], self::AUTOMATIC, true ) ) {
			$id      = (int) $waiting['id'];
			$context = self::merge_context( $waiting['context'], $context );
			// An update in the batch makes it an update run.
			$this->runs->update(
				$id,
				array(
					'context'      => $context,
					'trigger_type' => 'update' === $trigger ? 'update' : $waiting['trigger_type'],
				)
			);
			wp_clear_scheduled_hook( Schema::RUN_HOOK, array( $id ) );
		} else {
			$context['user'] = $user_id;
			$id              = $this->runs->create( $trigger, $context, $user_id );
			if ( ! $id ) {
				return 0;
			}
		}

		wp_schedule_single_event( time() + $delay, Schema::RUN_HOOK, array( $id ) );
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && ! in_array( $id, $this->at_shutdown, true ) ) {
			$this->at_shutdown[] = $id;
			if ( 1 === count( $this->at_shutdown ) ) {
				add_action( 'shutdown', array( $this, 'run_at_shutdown' ), 1000 );
			}
		}

		$run = $this->runs->get( $id );

		/**
		 * Fires when a run is queued, or when a change joins a queued run.
		 *
		 * @param array $run The run.
		 */
		do_action( 'axle_smoke_test_run_queued', $run );

		return $id;
	}

	/**
	 * Starts queued runs after the response was sent, for sites without WP-Cron.
	 */
	public function run_at_shutdown(): void {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		foreach ( $this->at_shutdown as $id ) {
			wp_clear_scheduled_hook( Schema::RUN_HOOK, array( $id ) );
			$this->execute( $id );
		}
		$this->at_shutdown = array();
	}

	/**
	 * The WP-Cron callback.
	 *
	 * @param int $id Run ID.
	 */
	public function scheduled( $id ): void {
		$this->execute( (int) $id );
	}

	/**
	 * Creates a run and runs the server tier now.
	 *
	 * @param string $trigger manual, cli, rest, schedule or rollback.
	 * @param array  $context reason, urls (keys), items, browser (false to skip the browser tier).
	 * @param int    $user_id Who started it.
	 * @return array|\WP_Error The run.
	 */
	public function start( string $trigger, array $context = array(), int $user_id = 0 ) {
		$context['user'] = $user_id;
		$id              = $this->runs->create( $trigger, $context, $user_id, 'queued' );
		if ( ! $id ) {
			return new \WP_Error( 'axle_smoke_test_db', __( 'The run could not be saved. Are the plugin tables missing?', 'axle-smoke-test' ) );
		}

		/** This action is documented in src/Runner.php */
		do_action( 'axle_smoke_test_run_queued', $this->runs->get( $id ) );

		return $this->execute( $id, true );
	}

	/**
	 * Runs the server tier of a queued run.
	 *
	 * @param int  $id  Run ID.
	 * @param bool $now Skip the maintenance-mode wait (a person is waiting).
	 * @return array|\WP_Error The run.
	 */
	public function execute( int $id, bool $now = false ) {
		$run = $this->runs->get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'axle_smoke_test_no_run', __( 'No such run.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}
		if ( 'queued' !== $run['status'] ) {
			return $run;
		}

		// Core puts the site in maintenance mode during updates. Check after it ends.
		if ( ! $now && file_exists( ABSPATH . '.maintenance' ) ) {
			$tries = (int) ( $run['context']['maintenance_tries'] ?? 0 );
			if ( $tries < self::MAINTENANCE_TRIES ) {
				$context                      = $run['context'];
				$context['maintenance_tries'] = $tries + 1;
				$this->runs->update( $id, array( 'context' => $context ) );
				wp_schedule_single_event( time() + 30, Schema::RUN_HOOK, array( $id ) );
				return $this->runs->get( $id ) ?? $run;
			}
		}

		if ( ! $this->runs->transition( $id, 'queued', 'running' ) ) {
			return $this->runs->get( $id ) ?? $run;
		}
		wp_clear_scheduled_hook( Schema::RUN_HOOK, array( $id ) );

		$started = microtime( true );
		$this->runs->update( $id, array( 'started_gmt' => current_time( 'mysql', true ) ) );
		$run = $this->runs->get( $id ) ?? $run;

		/**
		 * Fires when a run starts its server tier.
		 *
		 * @param array $run The run.
		 */
		do_action( 'axle_smoke_test_run_started', $run );

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- Up to 25 loopback requests in one go.
		}

		$loopback = $this->checker->loopback_works();
		if ( is_wp_error( $loopback ) ) {
			return $this->fail( $run, $loopback );
		}

		$urls = $this->urls->pick( array_map( 'strval', (array) ( $run['context']['urls'] ?? array() ) ) );
		if ( ! $urls ) {
			return $this->fail( $run, new \WP_Error( 'axle_smoke_test_no_urls', __( 'There are no key URLs to check.', 'axle-smoke-test' ) ) );
		}

		$user_id    = $this->admin_user( $run );
		$thresholds = Verdict::thresholds( $this->settings );
		$this->checker->reset();
		foreach ( $urls as $url ) {
			$result = $this->checker->check( $url, $user_id );
			$this->store( $run, $result, $thresholds );
		}
		$coverage = $this->check_coverage( $run, $user_id, $urls, $thresholds );
		AdminSession::sweep( $user_id );
		if ( $this->settings->get( 'role_checks' ) ) {
			foreach ( RoleUser::ids() as $test_user ) {
				AdminSession::sweep( $test_user );
			}
		}

		$context                 = $run['context'];
		$context['checked']      = wp_list_pluck( $urls, 'key' );
		$context['browser_urls'] = array_values(
			wp_list_pluck(
				array_filter(
					$urls,
					static function ( $url ) {
						return ! empty( $url['browser'] );
					} 
				),
				'key' 
			) 
		);
		$context['duration_ms']  = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( $coverage ) {
			$context['coverage'] = $coverage;
		}
		$capabilities = $this->capabilities ? $this->capabilities->check( $run ) : array();
		if ( $capabilities ) {
			$context['capabilities'] = $capabilities;
		}
		$shop = $this->shop ? $this->shop->check( $run ) : array();
		if ( $shop ) {
			$context['shop'] = $shop;
		}

		$wants_browser = $this->settings->get( 'browser_tier' ) && $context['browser_urls'] && false !== ( $context['browser'] ?? true );
		$this->runs->update(
			$id,
			array(
				'context'     => $context,
				'server_done' => 1,
				'status'      => $wants_browser ? 'waiting_browser' : 'done',
			)
		);

		return $this->evaluate( $id );
	}

	/**
	 * Checks the red server results of a finished run once more, after a pause.
	 * A slow first request after an update (cold OPcache, a restarted PHP
	 * process, a warming cache) looks like a failure and is not one.
	 *
	 * @param array $run A finished run.
	 * @return bool True when a page is still red, or when there was nothing to check again.
	 */
	public function confirm_red( array $run ): bool {
		$keys = array();
		foreach ( $this->runs->results( (int) $run['id'], 'server' ) as $result ) {
			if ( Verdict::RED === ( $result['verdict'] ?? '' ) ) {
				$keys[] = (string) $result['url_key'];
			}
		}
		$urls = $keys ? $this->urls->pick( $keys ) : array();
		if ( ! $urls ) {
			return true;
		}

		/**
		 * Filters the pause, in seconds, before red pages are checked again ahead of an automatic action.
		 *
		 * @param int   $seconds Default 5, between 0 and 30.
		 * @param array $run     The red run.
		 */
		$pause = (int) apply_filters( 'axle_smoke_test_retry_pause', 5, $run );
		$pause = max( 0, min( 30, $pause ) );
		if ( $pause > 0 ) {
			sleep( $pause );
		}

		$user_id    = $this->admin_user( $run );
		$thresholds = Verdict::thresholds( $this->settings );
		$this->checker->reset();
		$red = false;
		foreach ( $urls as $url ) {
			$result  = $this->checker->check( $url, $user_id );
			$verdict = Verdict::evaluate( $result, $this->runs->baseline( (string) $result['url_key'], (string) $result['tier'] ), $thresholds );
			if ( Verdict::RED === $verdict['verdict'] ) {
				$red = true;
				break;
			}
		}
		AdminSession::sweep( $user_id );

		return $red;
	}

	/**
	 * Checks the coverage set after the key URLs, inside the time budget.
	 *
	 * @param array   $run        The run.
	 * @param int     $user_id    User for wp-admin URLs.
	 * @param array[] $urls       The key URLs just checked.
	 * @param array   $thresholds Verdict thresholds.
	 * @return array planned, checked, skipped and the totals, or empty when coverage is off for this run.
	 */
	private function check_coverage( array $run, int $user_id, array $urls, array $thresholds ): array {
		if ( ! $this->coverage || ! $this->coverage->wanted( $run ) ) {
			return array();
		}

		$entries  = $this->coverage->entries( wp_list_pluck( $urls, 'url' ) );
		$deadline = microtime( true ) + Coverage::budget();
		$checked  = 0;
		foreach ( $entries as $entry ) {
			if ( microtime( true ) > $deadline ) {
				break;
			}
			$this->store( $run, $this->checker->check( $entry, $user_id ), $thresholds );
			++$checked;
		}

		return array(
			'planned' => count( $entries ),
			'checked' => $checked,
			'skipped' => count( $entries ) - $checked,
		) + $this->coverage->summary();
	}

	/**
	 * Marks a run failed.
	 *
	 * @param array     $run   The run.
	 * @param \WP_Error $error What went wrong.
	 * @return array The run.
	 */
	private function fail( array $run, \WP_Error $error ): array {
		$summary          = $run['summary'];
		$summary['error'] = $error->get_error_message();
		if ( 'http_request_failed' === $error->get_error_code() ) {
			$summary['loopback'] = self::core_loopback_result();
		}
		$this->runs->update(
			(int) $run['id'],
			array(
				'status'       => 'failed',
				'verdict'      => '',
				'summary'      => $summary,
				'finished_gmt' => current_time( 'mysql', true ),
			)
		);
		$run = $this->runs->get( (int) $run['id'] ) ?? $run;

		/**
		 * Fires when a run cannot check the site, for example because loopback requests are blocked.
		 *
		 * @param array     $run   The run.
		 * @param \WP_Error $error What went wrong.
		 */
		do_action( 'axle_smoke_test_run_failed', $run, $error );

		return $run;
	}

	/**
	 * What core's own loopback test in Site Health says.
	 *
	 * @return string
	 */
	public static function core_loopback_result(): string {
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		}
		$test = \WP_Site_Health::get_instance()->get_test_loopback_requests();

		return isset( $test['label'] ) ? wp_strip_all_tags( (string) $test['label'] . ' ' . (string) ( $test['description'] ?? '' ) ) : '';
	}

	/**
	 * The user the wp-admin URLs are opened as.
	 *
	 * @param array $run The run.
	 * @return int 0 to check them as signed out.
	 */
	private function admin_user( array $run ): int {
		$current = get_current_user_id();
		if ( $current && current_user_can( Settings::capability() ) ) {
			return $current;
		}
		if ( $this->settings->get( 'cron_admin_checks' ) ) {
			$user = (int) $this->settings->get( 'cron_user' );
			return $user > 0 && user_can( $user, Settings::capability() ) ? $user : 0;
		}

		return 0;
	}

	/**
	 * Saves a result with its verdict, and makes a green one the new baseline.
	 *
	 * @param array $run        The run.
	 * @param array $result     The result.
	 * @param array $thresholds Thresholds.
	 * @return array The stored result.
	 */
	private function store( array $run, array $result, array $thresholds ): array {
		$baseline = $this->runs->baseline( $result['url_key'], $result['tier'] );

		$result['meta'] = (array) ( $result['meta'] ?? array() );
		$accepted       = Rules::accepted( (string) $result['url_key'] );
		if ( $accepted ) {
			$result['meta']['accepted'] = $accepted;
		}
		$verdict = Verdict::evaluate( $result, $baseline, $thresholds );

		$result['run_id']                = (int) $run['id'];
		$result['verdict']               = $verdict['verdict'];
		$result['meta']['reasons']       = $verdict['reasons'];
		$result['meta']['compared_with'] = $baseline ? (int) $baseline['id'] : 0;
		if ( $baseline ) {
			$result['meta']['baseline_status'] = (int) $baseline['http_status'];
		}
		$result['id'] = $this->runs->add_result( $result );

		if ( Verdict::GREEN === $verdict['verdict'] && $result['id'] ) {
			$this->runs->set_baseline( $result );
			// A new baseline starts clean: what was accepted against the old one no longer applies.
			Rules::clear_accepted( (string) $result['url_key'] );
		}

		/**
		 * Fires after a URL was checked in one tier.
		 *
		 * @param array $result The result, with its verdict and reasons.
		 * @param array $run    The run.
		 */
		do_action( 'axle_smoke_test_url_checked', $result, $run );

		return $result;
	}

	/**
	 * Adds a browser or worker result.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $tier   browser or worker.
	 * @param array  $data   Collected data, see Rest\Controller::result_schema().
	 * @return array|\WP_Error The stored result.
	 */
	public function add_result( int $run_id, string $tier, array $data ) {
		$run = $this->runs->get( $run_id );
		if ( ! $run ) {
			return new \WP_Error( 'axle_smoke_test_no_run', __( 'No such run.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $tier, array( 'browser', 'worker' ), true ) ) {
			return new \WP_Error( 'axle_smoke_test_bad_tier', __( 'Results can only come from the browser or a worker.', 'axle-smoke-test' ), array( 'status' => 400 ) );
		}
		if ( in_array( $run['status'], array( 'queued', 'failed' ), true ) ) {
			return new \WP_Error( 'axle_smoke_test_not_running', __( 'This run is not waiting for results.', 'axle-smoke-test' ), array( 'status' => 409 ) );
		}

		$key = sanitize_key( (string) ( $data['url_key'] ?? '' ) );
		if ( ! in_array( $key, (array) ( $run['context']['checked'] ?? array() ), true ) ) {
			return new \WP_Error( 'axle_smoke_test_unknown_url', __( 'That URL is not part of this run.', 'axle-smoke-test' ), array( 'status' => 400 ) );
		}
		$url = $this->urls->find( $key );

		$result = $this->browser_result(
			$tier,
			$key,
			$url ? $url : array(
				'url'   => '',
				'label' => $key,
			),
			$data 
		);
		foreach ( $this->runs->results( $run_id, $tier ) as $existing ) {
			if ( $existing['url_key'] === $key ) {
				return new \WP_Error( 'axle_smoke_test_duplicate', __( 'This URL already has a result in this tier.', 'axle-smoke-test' ), array( 'status' => 409 ) );
			}
		}

		return $this->store( $run, $result, Verdict::thresholds( $this->settings ) );
	}

	/**
	 * A result from browser or worker data, cleaned and size-capped.
	 *
	 * @param string $tier Tier.
	 * @param string $key  URL key.
	 * @param array  $url  URL entry.
	 * @param array  $data Data.
	 * @return array
	 */
	private function browser_result( string $tier, string $key, array $url, array $data ): array {
		$text = static function ( $value, int $max = 500 ): string {
			return substr( sanitize_text_field( (string) $value ), 0, $max );
		};

		/**
		 * Filters patterns of JavaScript errors that never count, matched
		 * against the message. Plain text matches anywhere; /regex/ is a regex.
		 *
		 * @param string[] $patterns Default: none.
		 * @param array    $url      The URL entry.
		 */
		$ignored = (array) apply_filters( 'axle_smoke_test_ignored_js_errors', array(), $url );

		$js = array();
		foreach ( array_slice( (array) ( $data['js_errors'] ?? array() ), 0, 50 ) as $error ) {
			$error   = (array) $error;
			$message = $text( $error['message'] ?? '' );
			if ( '' === $message || Checker::matches_any( $message, $ignored ) ) {
				continue;
			}
			$file = esc_url_raw( (string) ( $error['url'] ?? '' ) );
			$js[] = array(
				'message' => $message,
				'url'     => $file,
				'line'    => (int) ( $error['line'] ?? 0 ),
				'kind'    => $text( $error['kind'] ?? 'error', 40 ),
				'source'  => $this->attribution->source( $file, $error ),
			);
		}

		$missing = array();
		foreach ( array_slice( (array) ( $data['failed'] ?? array() ), 0, 50 ) as $failed ) {
			$failed = (array) $failed;
			$asset  = esc_url_raw( (string) ( $failed['url'] ?? '' ) );
			if ( '' === $asset ) {
				continue;
			}
			$missing[] = array(
				'url'    => $asset,
				'status' => (int) ( $failed['status'] ?? 0 ),
				'kind'   => $text( $failed['kind'] ?? 'resource', 40 ),
				'source' => $this->attribution->source( $asset ),
			);
		}

		$layout = array();
		foreach ( array_slice( (array) ( $data['layout'] ?? array() ), 0, 60, true ) as $name => $box ) {
			$box                           = (array) $box;
			$layout[ $text( $name, 120 ) ] = array(
				'x'       => (int) round( (float) ( $box['x'] ?? 0 ) ),
				'y'       => (int) round( (float) ( $box['y'] ?? 0 ) ),
				'w'       => (int) round( (float) ( $box['w'] ?? 0 ) ),
				'h'       => (int) round( (float) ( $box['h'] ?? 0 ) ),
				'visible' => ! empty( $box['visible'] ),
			);
		}

		$meta = array(
			'label' => (string) ( $url['label'] ?? $key ),
			'csp'   => array_map( $text, array_slice( (array) ( $data['csp'] ?? array() ), 0, 20 ) ),
		);
		$must = Structure::selectors( (array) ( $url['rules']['must'] ?? array() ) );
		if ( $must ) {
			$meta['must_selectors'] = $must;
		}
		$accepted = Rules::accepted( $key );
		if ( $accepted ) {
			$meta['accepted'] = $accepted;
		}
		if ( ! empty( $data['error'] ) ) {
			$meta['error'] = $text( $data['error'] );
		}
		if ( isset( $data['load_ms'] ) ) {
			$meta['load_ms'] = max( 0, (int) $data['load_ms'] );
		}

		return array(
			'url_key'          => $key,
			'url'              => (string) ( $url['url'] ?? '' ),
			'tier'             => $tier,
			'http_status'      => max( 0, min( 599, (int) ( $data['http_status'] ?? 0 ) ) ),
			'ttfb_ms'          => max( 0, (int) ( $data['ttfb_ms'] ?? 0 ) ),
			'body_bytes'       => 0,
			'php_errors'       => array(),
			'js_errors'        => $js,
			'missing_assets'   => $missing,
			'html_hash'        => preg_match( '/^[a-f0-9]{64}$/', (string) ( $data['html_hash'] ?? '' ) ) ? (string) $data['html_hash'] : '',
			'text_fingerprint' => array(),
			'landmarks'        => array(),
			'layout'           => $layout,
			'thumb_path'       => isset( $data['thumb_path'] ) ? (string) $data['thumb_path'] : '',
			'meta'             => $meta,
		);
	}

	/**
	 * Marks the browser or worker tier finished and re-evaluates the run.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $tier   browser or worker.
	 * @return array|\WP_Error The run.
	 */
	public function complete( int $run_id, string $tier ) {
		$run = $this->runs->get( $run_id );
		if ( ! $run ) {
			return new \WP_Error( 'axle_smoke_test_no_run', __( 'No such run.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $tier, array( 'browser', 'worker' ), true ) ) {
			return new \WP_Error( 'axle_smoke_test_bad_tier', __( 'Only the browser or worker tier can be completed.', 'axle-smoke-test' ), array( 'status' => 400 ) );
		}

		$fields = array( $tier . '_done' => 1 );
		if ( 'waiting_browser' === $run['status'] ) {
			$fields['status'] = 'done';
		}
		$this->runs->update( $run_id, $fields );

		return $this->evaluate( $run_id );
	}

	/**
	 * Works out the run verdict and summary from its results, and announces it.
	 *
	 * @param int $run_id Run ID.
	 * @return array The run.
	 */
	public function evaluate( int $run_id ): array {
		$run     = $this->runs->get( $run_id );
		$results = $run ? $this->runs->results( $run_id ) : array();
		if ( ! $run ) {
			return array();
		}

		$per_url = array();
		$sources = array();
		$tiers   = array();
		foreach ( $results as $result ) {
			$key                      = $result['url_key'];
			$per_url[ $key ]          = Verdict::worst( $per_url[ $key ] ?? Verdict::GREEN, $result['verdict'] );
			$tiers[ $result['tier'] ] = true;
			foreach ( (array) ( $result['meta']['reasons'] ?? array() ) as $reason ) {
				if ( ! empty( $reason['source'] ) && 'unknown' !== $reason['source'] ) {
					$sources[ $reason['source'] ] = ( $sources[ $reason['source'] ] ?? 0 ) + 1;
				}
			}
		}
		arsort( $sources );

		$counts = array(
			Verdict::RED   => 0,
			Verdict::AMBER => 0,
			Verdict::GREEN => 0,
		);
		foreach ( $per_url as $verdict ) {
			++$counts[ $verdict ];
		}

		$verdict = $results ? Verdict::for_run( $run, array_values( $per_url ) ) : '';
		$items   = (array) ( $run['context']['items'] ?? array() );

		// A dead Add to cart on pages that all load: amber, never red, so it never starts an automatic rollback.
		$shop = (array) ( $run['context']['shop'] ?? array() );
		if ( 'failed' === ( $shop['status'] ?? '' ) && '' !== $verdict ) {
			$verdict = Verdict::worst( $verdict, Verdict::AMBER );
		}

		// Pages that are fine but a shortcode, block or route is gone: amber, and blamed on whoever registered it.
		$capabilities = (array) ( $run['context']['capabilities'] ?? array() );
		if ( ! empty( $capabilities['lost_total'] ) && empty( $capabilities['accepted'] ) && '' !== $verdict ) {
			$verdict = Verdict::worst( $verdict, Verdict::AMBER );
			foreach ( (array) ( $capabilities['sources'] ?? array() ) as $source => $count ) {
				$sources[ (string) $source ] = ( $sources[ (string) $source ] ?? 0 ) + (int) $count;
			}
			arsort( $sources );
		}

		$summary = array_merge(
			$run['summary'],
			array(
				'counts'       => $counts,
				'urls'         => count( $per_url ),
				'tiers'        => array_keys( $tiers ),
				'sources'      => $sources,
				'change'       => self::describe_change( $items ),
				'db_versions'  => self::changed_versions( (array) ( $run['context']['versions_before'] ?? array() ) ),
				'capabilities' => array_diff_key( $capabilities, array( 'rewrite' => true ) ),
				'shop'         => $shop,
			)
		);

		$fields = array(
			'verdict' => $verdict,
			'summary' => $summary,
		);
		if ( in_array( $run['status'], array( 'done', 'waiting_browser' ), true ) ) {
			$fields['finished_gmt'] = current_time( 'mysql', true );
		}
		$this->runs->update( $run_id, $fields );
		$run = $this->runs->get( $run_id ) ?? $run;

		// The shared shape other Axle plugins code against: id, verdict, source, finished.
		$run['source']   = '' !== (string) ( $run['context']['source'] ?? '' ) ? (string) $run['context']['source'] : (string) $run['trigger_type'];
		$run['finished'] = ! empty( $run['finished_gmt'] ) ? (int) strtotime( $run['finished_gmt'] . ' UTC' ) : time();
		$run['final']    = 'done' === $run['status'];

		/**
		 * Fires when a run has a verdict: after its server tier, and again
		 * when the browser or a worker adds results. $run['status'] is
		 * waiting_browser or done, and $run['final'] is true only for done.
		 * Wait for final before you act on a verdict.
		 *
		 * @param array   $run     The run, with id, verdict (green, amber, red), source (what started it: update, deploy, manual, or the slug that fired axle_smoke_test_run_now), finished (Unix time), final (bool), status and summary.
		 * @param array[] $results Its results.
		 */
		do_action( 'axle_smoke_test_run_finished', $run, $results );

		return $this->runs->get( $run_id ) ?? $run;
	}

	/**
	 * Accepts a run's results as the new baseline, for every URL or one.
	 *
	 * @param int    $run_id  Run ID.
	 * @param string $url_key Only this URL. Empty for all.
	 * @return int|\WP_Error Results accepted.
	 */
	public function accept_baseline( int $run_id, string $url_key = '' ) {
		$run = $this->runs->get( $run_id );
		if ( ! $run ) {
			return new \WP_Error( 'axle_smoke_test_no_run', __( 'No such run.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}

		$accepted = array();
		$changes  = array();
		foreach ( $this->runs->results( $run_id ) as $result ) {
			if ( ( '' !== $url_key && $result['url_key'] !== $url_key ) || Verdict::blocks_baseline( $result ) ) {
				continue;
			}
			$old       = $this->runs->baseline( (string) $result['url_key'], (string) $result['tier'] );
			$changes[] = array(
				'new'      => (int) $result['id'],
				'old'      => $old ? (int) $old['id'] : 0,
				'url_key'  => (string) $result['url_key'],
				'tier'     => (string) $result['tier'],
				'accepted' => Rules::accepted( (string) $result['url_key'] ),
			);
			$this->runs->set_baseline( $result );
			Rules::clear_accepted( (string) $result['url_key'] );
			$accepted[] = $result;
		}
		$this->last_baseline_changes = $changes;
		if ( ! $accepted ) {
			return new \WP_Error( 'axle_smoke_test_no_results', __( 'Nothing to accept: this run has no results for that URL, or they failed on status or a fatal error, which never become the baseline.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}

		/**
		 * Fires after results were accepted as the new baseline.
		 *
		 * @param array   $run      The run.
		 * @param array[] $accepted The results that are now the baseline.
		 * @param string  $url_key  The URL, or empty for the whole run.
		 */
		do_action( 'axle_smoke_test_baseline_accepted', $run, $accepted, $url_key );

		return count( $accepted );
	}

	/**
	 * What the last accept_baseline() call replaced, for an Undo.
	 *
	 * @return array[] new, old, url_key, tier, accepted per result.
	 */
	public function last_baseline_changes(): array {
		return $this->last_baseline_changes;
	}

	/**
	 * Takes an accepted baseline back: the old baselines and the findings
	 * that were accepted on those pages are in force again.
	 *
	 * @param array<int, mixed> $changes From last_baseline_changes().
	 * @return int Pages put back.
	 */
	public function undo_baseline( array $changes ): int {
		$count = 0;
		foreach ( $changes as $change ) {
			if ( ! is_array( $change ) || empty( $change['new'] ) ) {
				continue;
			}
			$this->runs->restore_baseline( (int) $change['new'], (int) ( $change['old'] ?? 0 ), (string) ( $change['url_key'] ?? '' ), (string) ( $change['tier'] ?? '' ) );
			foreach ( (array) ( $change['accepted'] ?? array() ) as $sig ) {
				Rules::accept( (string) ( $change['url_key'] ?? '' ), (string) $sig );
			}
			++$count;
		}

		/**
		 * Fires after an accepted baseline was taken back.
		 *
		 * @param array[] $changes What was put back.
		 */
		do_action( 'axle_smoke_test_baseline_restored', $changes );

		return $count;
	}

	/**
	 * Accepts one finding of the structure check for a URL: later runs stop
	 * reporting it, and this run's result no longer counts it.
	 *
	 * @param int    $run_id  Run ID.
	 * @param string $url_key URL key.
	 * @param string $sig     Finding signature.
	 * @return array|\WP_Error The run.
	 */
	public function accept_finding( int $run_id, string $url_key, string $sig ) {
		return $this->change_finding( $run_id, $url_key, $sig, true );
	}

	/**
	 * Takes an accepted finding back, so it is reported again.
	 *
	 * @param int    $run_id  Run ID.
	 * @param string $url_key URL key.
	 * @param string $sig     Finding signature.
	 * @return array|\WP_Error The run.
	 */
	public function restore_finding( int $run_id, string $url_key, string $sig ) {
		return $this->change_finding( $run_id, $url_key, $sig, false );
	}

	/**
	 * Moves a finding between a result's reasons and its accepted list.
	 *
	 * @param int    $run_id  Run ID.
	 * @param string $url_key URL key.
	 * @param string $sig     Finding signature.
	 * @param bool   $accept  Accept it, or take it back.
	 * @return array|\WP_Error The run.
	 */
	private function change_finding( int $run_id, string $url_key, string $sig, bool $accept ) {
		$run = $this->runs->get( $run_id );
		if ( ! $run ) {
			return new \WP_Error( 'axle_smoke_test_no_run', __( 'No such run.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}

		$changed = null;
		foreach ( $this->runs->results( $run_id ) as $result ) {
			if ( $result['url_key'] !== $url_key ) {
				continue;
			}
			$meta    = (array) $result['meta'];
			$reasons = (array) ( $meta['reasons'] ?? array() );
			$hidden  = (array) ( $meta['accepted_reasons'] ?? array() );
			$from    = $accept ? $reasons : $hidden;
			$to      = $accept ? $hidden : $reasons;
			foreach ( $from as $i => $reason ) {
				if ( ! empty( $reason['acceptable'] ) && ( $reason['sig'] ?? '' ) === $sig ) {
					$to[]       = $reason;
					$from[ $i ] = null;
					$changed    = $result;
				}
			}
			if ( ! $changed ) {
				continue;
			}
			$from                     = array_values( array_filter( $from ) );
			$meta['reasons']          = $accept ? $from : $to;
			$meta['accepted_reasons'] = $accept ? $to : $from;
			$verdict                  = Verdict::level_of( $meta['reasons'] );
			$this->runs->update_result(
				(int) $result['id'],
				array(
					'meta'    => $meta,
					'verdict' => $verdict,
				)
			);
			$changed['verdict'] = $verdict;
			$changed['meta']    = $meta;
			break;
		}
		if ( ! $changed ) {
			return new \WP_Error( 'axle_smoke_test_no_finding', __( 'That finding is not in this run any more.', 'axle-smoke-test' ), array( 'status' => 404 ) );
		}

		if ( $accept ) {
			Rules::accept( $url_key, $sig );
			if ( Verdict::GREEN === $changed['verdict'] && ! $changed['is_baseline'] ) {
				// Nothing left to report: this page as it is now becomes the baseline. Remember the old one, for Undo.
				$previous = $this->runs->baseline( $url_key, (string) $changed['tier'] );
				if ( $previous ) {
					$meta                      = (array) $changed['meta'];
					$meta['replaced_baseline'] = (int) $previous['id'];
					$meta['reasons']           = (array) ( $meta['reasons'] ?? array() );
					$this->runs->update_result( (int) $changed['id'], array( 'meta' => $meta ) );
				}
				$this->runs->set_baseline( $changed );
				Rules::clear_accepted( $url_key );
			}
		} else {
			Rules::unaccept( $url_key, $sig );
			$replaced = (int) ( $changed['meta']['replaced_baseline'] ?? 0 );
			if ( $replaced && $changed['is_baseline'] ) {
				$old = $this->runs->result( $replaced );
				if ( $old ) {
					$this->runs->set_baseline( $old );
				}
			}
		}

		/**
		 * Fires after a finding was accepted for a URL, or taken back.
		 *
		 * @param array  $run      The run.
		 * @param string $url_key  The URL.
		 * @param string $sig      The finding's signature.
		 * @param bool   $accepted True when accepted, false when taken back.
		 */
		do_action( 'axle_smoke_test_finding_accepted', $run, $url_key, $sig, $accept );

		return $this->evaluate( $run_id );
	}

	/**
	 * Schedules or removes the daily run, following the setting.
	 */
	public function schedule_daily(): void {
		$next = wp_next_scheduled( Schema::DAILY_HOOK );
		if ( $this->settings->get( 'daily' ) && ! $next ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Schema::DAILY_HOOK );
		} elseif ( ! $this->settings->get( 'daily' ) && $next ) {
			wp_clear_scheduled_hook( Schema::DAILY_HOOK );
		}
	}

	/**
	 * The scheduled daily run.
	 */
	public function daily(): void {
		if ( $this->settings->get( 'daily' ) ) {
			$this->start( 'schedule', array( 'reason' => __( 'Daily check', 'axle-smoke-test' ) ), 0 );
		}
	}

	/**
	 * "WooCommerce 9.8.1 to 9.9.0, Twenty Twenty-Five 1.2 to 1.3".
	 *
	 * @param array $items Changed items.
	 * @return string
	 */
	public static function describe_change( array $items ): string {
		$parts = array();
		foreach ( $items as $item ) {
			$item = (array) $item;
			$name = (string) ( $item['name'] ?? $item['id'] ?? '' );
			$from = (string) ( $item['from'] ?? '' );
			$to   = (string) ( $item['to'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			if ( '' !== $from && '' !== $to && $from !== $to ) {
				/* translators: 1: plugin or theme name, 2: old version, 3: new version. */
				$parts[] = sprintf( __( '%1$s %2$s to %3$s', 'axle-smoke-test' ), $name, $from, $to );
			} elseif ( '' !== $to ) {
				$parts[] = $name . ' ' . $to;
			} else {
				$parts[] = $name;
			}
		}

		return implode( ', ', array_unique( $parts ) );
	}

	/**
	 * Joins the context of a change into a queued run's context.
	 *
	 * @param array $old Queued context.
	 * @param array $added New context.
	 * @return array
	 */
	public static function merge_context( array $old, array $added ): array {
		$items = array();
		foreach ( array_merge( (array) ( $old['items'] ?? array() ), (array) ( $added['items'] ?? array() ) ) as $item ) {
			$item = (array) $item;
			$id   = ( $item['type'] ?? '' ) . ':' . ( $item['id'] ?? '' );
			if ( isset( $items[ $id ] ) ) {
				// Keep the first known "from" and the last "to".
				$first        = (string) ( $items[ $id ]['from'] ?? '' );
				$item['from'] = '' !== $first ? $first : (string) ( $item['from'] ?? '' );
			}
			$items[ $id ] = $item;
		}

		$merged                    = array_merge( $old, $added );
		$merged['items']           = array_values( $items );
		$merged['versions_before'] = array_merge( (array) ( $added['versions_before'] ?? array() ), (array) ( $old['versions_before'] ?? array() ) );
		$merged['user']            = (int) ( $old['user'] ?? 0 ) ? (int) $old['user'] : (int) ( $added['user'] ?? 0 );

		return $merged;
	}

	/**
	 * Options ending in _version or _db_version that changed since the
	 * snapshot taken before an update.
	 *
	 * @param array $before Option name => value.
	 * @return array[] Each: option, before, after.
	 */
	public static function changed_versions( array $before ): array {
		$changed = array();
		foreach ( $before as $option => $value ) {
			$now = get_option( (string) $option );
			if ( is_scalar( $now ) && (string) $now !== (string) $value ) {
				$changed[] = array(
					'option' => (string) $option,
					'before' => (string) $value,
					'after'  => (string) $now,
				);
			}
		}

		return $changed;
	}
}

<?php
/**
 * Tools > Smoke Test.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Admin;

use AryanX\Axle\SmokeTest\Doctor\Alerts;
use AryanX\Axle\SmokeTest\Doctor\Autoload;
use AryanX\Axle\SmokeTest\Doctor\Checks\Registry;
use AryanX\Axle\SmokeTest\Doctor\Fixes;
use AryanX\Axle\SmokeTest\Doctor\History;
use AryanX\Axle\SmokeTest\Doctor\Hosts;
use AryanX\Axle\SmokeTest\Doctor\Result;
use AryanX\Axle\SmokeTest\Doctor\Runner;
use AryanX\Axle\SmokeTest\Service;
use AryanX\Axle\SmokeTest\Doctor\Settings;
use AryanX\Axle\SmokeTest\Doctor\Store;
use AryanX\Axle\SmokeTest\Admin\AxleUi;

use const AryanX\Axle\SmokeTest\PLUGIN_FILE;
use const AryanX\Axle\SmokeTest\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The screen: Checks, Page cache, History, Compare, Slow queries and Settings tabs.
 *
 * On multisite the runtime is shared, so the full screen lives in Network
 * Admin (Settings > Smoke Test), and each site's Tools > Smoke Test
 * shows the checks about that site (autoloaded options, cron, uploads).
 * Forms post to admin-post.php and come back with a message.
 */
final class Page implements Service {

	public const SLUG = 'axle-smoke-test';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Runs the checks.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Snapshots.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * Fix data.
	 *
	 * @var Fixes
	 */
	private Fixes $fixes;

	/**
	 * Host detection.
	 *
	 * @var Hosts
	 */
	private Hosts $hosts;

	/**
	 * Autoloaded options.
	 *
	 * @var Autoload
	 */
	private Autoload $autoload;

	/**
	 * Alerts.
	 *
	 * @var Alerts
	 */
	private Alerts $alerts;

	/**
	 * The checks.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * The Compare tab.
	 *
	 * @var ComparePanel
	 */
	private ComparePanel $compare;

	/**
	 * The Page cache tab.
	 *
	 * @var PageCachePanel
	 */
	private PageCachePanel $page_cache;

	/**
	 * The timeline on the Compare tab.
	 *
	 * @var TimelinePanel
	 */
	private TimelinePanel $timeline;

	/**
	 * The slow queries of the latest report, for the check's row.
	 *
	 * @var array
	 */
	private array $slow = array();

	/**
	 * Sets up the screen.
	 *
	 * @param Settings       $settings Settings.
	 * @param Runner         $runner   Runs the checks.
	 * @param History        $history  Snapshots.
	 * @param Fixes          $fixes    Fix data.
	 * @param Hosts          $hosts    Host detection.
	 * @param Autoload       $autoload Autoloaded options.
	 * @param Alerts         $alerts   Alerts.
	 * @param Registry       $registry The checks.
	 * @param ComparePanel   $compare  The Compare tab.
	 * @param PageCachePanel $page_cache The Page cache tab.
	 * @param TimelinePanel  $timeline The timeline on the Compare tab.
	 */
	public function __construct( Settings $settings, Runner $runner, History $history, Fixes $fixes, Hosts $hosts, Autoload $autoload, Alerts $alerts, Registry $registry, ComparePanel $compare, PageCachePanel $page_cache, TimelinePanel $timeline ) {
		$this->settings   = $settings;
		$this->runner     = $runner;
		$this->history    = $history;
		$this->fixes      = $fixes;
		$this->hosts      = $hosts;
		$this->autoload   = $autoload;
		$this->alerts     = $alerts;
		$this->registry   = $registry;
		$this->compare    = $compare;
		$this->page_cache = $page_cache;
		$this->timeline   = $timeline;
	}

	/**
	 * Adds the menus and form handlers.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'network_admin_menu', array( $this, 'add_network_page' ) );
		add_action( 'admin_post_axle_smoke_test_doctor_run', array( $this, 'handle_run' ) );
		add_action( 'admin_post_axle_smoke_test_doctor_settings', array( $this, 'handle_settings' ) );
		add_action( 'admin_post_axle_smoke_test_doctor_autoload', array( $this, 'handle_autoload' ) );
		add_action( 'admin_post_axle_smoke_test_doctor_dismiss', array( $this, 'handle_dismiss' ) );
		add_action( 'admin_post_axle_smoke_test_doctor_recheck', array( $this, 'handle_recheck' ) );
		add_action( 'admin_post_axle_smoke_test_doctor_autoload_undo', array( $this, 'handle_autoload_undo' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'network_action_links' ) );
	}

	/**
	 * Adds a link to the screen in the plugin's row on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Settings::capability() ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open Smoke Test', 'axle-smoke-test' ) . '</a>' );
		}

		return $links;
	}

	/**
	 * The same link in Network Admin.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function network_action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Settings::capability() ) ) {
			array_unshift( $links, '<a href="' . esc_url( network_admin_url( 'settings.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open Smoke Test', 'axle-smoke-test' ) . '</a>' );
		}

		return $links;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  checks, history, compare, slow-queries or settings.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( string $tab = 'checks', array $args = array() ): string {
		$query = array_merge(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			$args
		);

		return is_multisite()
			? add_query_arg( $query, network_admin_url( 'settings.php' ) )
			: add_query_arg( $query, admin_url( 'tools.php' ) );
	}

	/**
	 * Whether this screen shows the shared runtime, not just one site.
	 *
	 * @return bool
	 */
	private static function full(): bool {
		return ! is_multisite() || is_network_admin();
	}

	/**
	 * Adds Tools > Smoke Test.
	 */
	public function add_page(): void {
		$hook = add_management_page( __( 'Smoke Test', 'axle-smoke-test' ), __( 'Smoke Test', 'axle-smoke-test' ), Settings::capability(), self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue' ) );
			add_action( "load-{$hook}", array( $this, 'help' ) );
		}
	}

	/**
	 * Adds Settings > Smoke Test in Network Admin.
	 */
	public function add_network_page(): void {
		$hook = add_submenu_page( 'settings.php', __( 'Smoke Test', 'axle-smoke-test' ), __( 'Smoke Test', 'axle-smoke-test' ), Settings::capability(), self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue' ) );
			add_action( "load-{$hook}", array( $this, 'help' ) );
		}
	}

	/**
	 * The Help tab of the current tab: an overview and one tab per job.
	 */
	public function help(): void {
		$tab  = self::full() ? self::tab() : 'checks';
		$tabs = array(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'axle-smoke-test' ),
				'content' => '<p>' . esc_html__( 'Smoke Test checks the server your site runs on, from inside a real web request. WP-CLI and cron have another PHP than your visitors, so the checks never use them for the values.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'Each problem comes with the fix for your host and a support ticket you can paste.', 'axle-smoke-test' ) . '</p>',
			),
		);

		switch ( $tab ) {
			case 'page-cache':
				$tabs[] = array(
					'id'      => 'cache-test',
					'title'   => __( 'Run the test', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'The test asks your home page, latest post and a page twice, as a visitor who is not logged in. It sends no cookies. The second answer shows whether a cache holds the page.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'It tries the public address first, so a CDN in front of the site is part of the test. If the server cannot reach that address, it uses its own address and says so.', 'axle-smoke-test' ) . '</p>',
				);
				$tabs[] = array(
					'id'      => 'cache-blame',
					'title'   => __( 'Who is to blame', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'When something on a page would stop a cache, the page is loaded once more and watches itself. A call to nocache_headers() is seen directly, so the plugin or theme is named for sure.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'PHP gives no way to see who sets a cookie or defines DONOTCACHEPAGE. For those, the test shows which hook it happened in and which plugins have code on that hook. It says "one of these" when it cannot tell, and it never guesses a name.', 'axle-smoke-test' ) . '</p>',
				);
				$tabs[] = array(
					'id'      => 'cache-fix',
					'title'   => __( 'Fix it', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Remove the cookie or header at its source, or load that feature on the pages that need it only. Your host\'s cache settings and a support ticket to paste are under the findings.', 'axle-smoke-test' ) . '</p>',
				);
				break;
			case 'compare':
				$tabs[] = array(
					'id'      => 'compare-day',
					'title'   => __( 'With another day', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'The key pages are timed from the server once a day and after each update, with page caches left out. A page that got slower is matched to the updates made since the last timing.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'Confirm it loads the page once without one plugin, to see whether that plugin adds the time. It needs a small must-use file that you switch on in the settings, and it acts on that one request only.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'A snapshot of every check is stored after each full run. A check that got worse than in the snapshot before is a regression: marked here, shown in an admin notice and emailed to the alert recipients.', 'axle-smoke-test' ) . '</p>',
				);
				$tabs[] = array(
					'id'      => 'compare-export',
					'title'   => __( 'Share a report', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Download this site\'s report as a JSON file, or copy it as text. Paths, hostnames, email addresses and IP addresses are replaced first, so the file holds nothing that names the server.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'If the other site runs Smoke Test too, make a one-time code instead. The code works once and for a few minutes.', 'axle-smoke-test' ) . '</p>',
				);
				$tabs[] = array(
					'id'      => 'compare-add',
					'title'   => __( 'Add a report', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Paste or upload a report from another site, or fetch it with a one-time code. The report is read as data only and checked field by field.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'Saved reports stay on this site until you remove them, so you can compare "before the host migration" with "after".', 'axle-smoke-test' ) . '</p>',
				);
				$tabs[] = array(
					'id'      => 'compare-read',
					'title'   => __( 'Read the comparison', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Differences come first. A check that has another verdict on each site is listed with the worse side. A setting that differs, such as how many files OPcache holds, says what that does to the speed.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'Checks with the same verdict but other numbers, and everything identical, are folded away below.', 'axle-smoke-test' ) . '</p>',
				);
				break;
			case 'settings':
				$tabs[] = array(
					'id'      => 'settings',
					'title'   => __( 'Settings', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Choose your host, which picks the fixes and tickets you see. Set how often front-end requests are sampled, and when a check counts as worse.', 'axle-smoke-test' ) . '</p>',
				);
				break;
			default:
				$tabs[] = array(
					'id'      => 'checks',
					'title'   => __( 'Reading the checks', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Critical needs a fix soon, recommended is worth doing, good is fine and info could not be judged. Open "Why it matters" for the reason and "How to fix" for the steps on your host.', 'axle-smoke-test' ) . '</p>',
				);
				$tabs[] = array(
					'id'      => 'autoload',
					'title'   => __( 'Autoloaded options', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Autoloaded options are read from the database on every request. "Turn autoload off" stops that for one option. The option and its value stay, and the Undo link in the notice turns it back on.', 'axle-smoke-test' ) . '</p>',
				);
		}

		AxleUi::help_tabs( $tabs );
	}

	/**
	 * The stylesheet and the script.
	 */
	public function enqueue(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-smoke-test-doctor', plugins_url( 'assets/doctor.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		wp_enqueue_script( 'axle-smoke-test-doctor', plugins_url( 'assets/doctor.js', PLUGIN_FILE ), array( 'wp-hooks', 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), VERSION, true );
		wp_set_script_translations( 'axle-smoke-test-doctor', 'axle-smoke-test' );
	}

	/**
	 * A status as a badge.
	 *
	 * @param string $status critical, recommended, good or info.
	 * @return string HTML.
	 */
	private static function badge( string $status ): string {
		$tones = array(
			Result::CRITICAL    => 'error',
			Result::RECOMMENDED => 'warning',
			Result::GOOD        => 'good',
		);

		return '<span class="axle-badge axle-badge--' . esc_attr( $tones[ $status ] ?? 'info' ) . ' ard-badge">' . esc_html( Result::status_label( $status ) ) . '</span>';
	}

	/**
	 * The current tab.
	 *
	 * @return string
	 */
	private static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'checks';
		// History and Compare are one tab, and Slow queries is a part of its check.
		$tab = 'history' === $tab ? 'compare' : ( 'slow-queries' === $tab ? 'checks' : $tab );

		return in_array( $tab, array( 'checks', 'page-cache', 'compare', 'settings' ), true ) ? $tab : 'checks';
	}

	/**
	 * The view of the Compare tab: day (with another day) or site (with another site).
	 *
	 * @return string
	 */
	public static function view(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		// phpcs:enable

		return 'site' === $view ? 'site' : 'day';
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'axle-smoke-test' ), 403 );
		}

		$tab  = self::full() ? self::tab() : 'checks';
		$tabs = array(
			'checks'     => __( 'Checks', 'axle-smoke-test' ),
			'page-cache' => __( 'Page cache', 'axle-smoke-test' ),
			'compare'    => __( 'Compare', 'axle-smoke-test' ),
			'settings'   => __( 'Settings', 'axle-smoke-test' ),
		);

		echo '<div class="wrap axle-ui ard-wrap">';
		echo '<h1>' . esc_html__( 'Smoke Test', 'axle-smoke-test' ) . '</h1>';
		$latest = self::full() ? $this->history->latest() : null;
		if ( $latest ) {
			$counts = (array) $latest['counts'];
			if ( ! empty( $counts[ Result::CRITICAL ] ) ) {
				/* translators: %d: number of critical checks. */
				echo '<span class="axle-status"><span class="axle-badge axle-badge--error">' . esc_html( sprintf( _n( '%d critical', '%d critical', (int) $counts[ Result::CRITICAL ], 'axle-smoke-test' ), (int) $counts[ Result::CRITICAL ] ) ) . '</span></span>';
			} elseif ( ! empty( $counts[ Result::RECOMMENDED ] ) ) {
				/* translators: %d: number of recommended checks. */
				echo '<span class="axle-status"><span class="axle-badge axle-badge--warning">' . esc_html( sprintf( _n( '%d recommended', '%d recommended', (int) $counts[ Result::RECOMMENDED ], 'axle-smoke-test' ), (int) $counts[ Result::RECOMMENDED ] ) ) . '</span></span>';
			} else {
				echo '<span class="axle-status"><span class="axle-badge axle-badge--good">' . esc_html__( 'All good', 'axle-smoke-test' ) . '</span></span>';
			}
		}
		echo '<hr class="wp-header-end">';
		$this->message();

		if ( self::full() ) {
			echo '<nav class="nav-tab-wrapper ard-tabs" aria-label="' . esc_attr__( 'Smoke Test sections', 'axle-smoke-test' ) . '">';
			foreach ( $tabs as $id => $label ) {
				printf(
					'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
					esc_url( self::url( $id ) ),
					$id === $tab ? ' nav-tab-active' : '',
					$id === $tab ? ' aria-current="page"' : '',
					esc_html( $label )
				);
			}
			echo '</nav>';
		}

		if ( 'settings' === $tab ) {
			echo '<p class="axle-intro">' . esc_html__( 'Choose your host, how requests are sampled and when a check counts as worse.', 'axle-smoke-test' ) . '</p>';
		} elseif ( 'checks' === $tab && self::full() ) {
			echo '<p class="axle-intro">' . esc_html__( 'Checks the PHP, cache and server settings your visitors really get, and tells you what to change on your host.', 'axle-smoke-test' ) . '</p>';
		}

		switch ( $tab ) {
			case 'page-cache':
				$this->page_cache->render();
				break;
			case 'compare':
				$this->render_compare();
				break;
			case 'settings':
				$this->render_settings();
				break;
			default:
				self::full() ? $this->render_checks() : $this->render_site_checks();
		}

		echo '<div class="ard-live screen-reader-text" role="status" aria-live="polite"></div>';
		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The message after a form.
	 */
	private function message(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		$message = isset( $_GET['ard-message'] ) ? sanitize_key( wp_unslash( $_GET['ard-message'] ) ) : '';
		$option  = isset( $_GET['ard-option'] ) ? sanitize_text_field( wp_unslash( $_GET['ard-option'] ) ) : '';
		// phpcs:enable
		$messages = array(
			'ran'       => array( 'success', __( 'The checks ran.', 'axle-smoke-test' ) ),
			'saved'     => array( 'success', __( 'Settings saved.', 'axle-smoke-test' ) ),
			/* translators: %s: option name. */
			'autoload'  => array( 'success', sprintf( __( 'Autoload is off for %s.', 'axle-smoke-test' ), $option ) ),
			/* translators: %s: option name. */
			'restored'  => array( 'success', sprintf( __( 'Autoload is back on for %s.', 'axle-smoke-test' ), $option ) ),
			/* translators: %s: option name. */
			'protected' => array( 'warning', sprintf( __( 'Autoload stays on for %s: WordPress needs it on every request.', 'axle-smoke-test' ), $option ) ),
			/* translators: %s: option name. */
			'unchanged' => array( 'warning', sprintf( __( 'Nothing changed for %s: autoload was already in that state, or the option is gone.', 'axle-smoke-test' ), $option ) ),
			'dismissed' => array( 'success', __( 'Notice dismissed.', 'axle-smoke-test' ) ),
			'loader'    => array( 'error', __( 'Settings saved, but Confirm it stays off: the must-use plugins folder is not writable, or a file of another name is in the way.', 'axle-smoke-test' ) ),
		);
		if ( 'rechecked' === $message ) {
			$messages['rechecked'] = $this->recheck_message();
		}
		if ( isset( $messages[ $message ] ) ) {
			$undo = '';
			if ( 'autoload' === $message && '' !== $option ) {
				$undo = ' <a href="' . esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'action' => 'axle_smoke_test_doctor_autoload_undo',
								'option' => rawurlencode( $option ),
							),
							admin_url( 'admin-post.php' ) 
						),
						'axle_smoke_test_doctor_autoload_undo' 
					) 
				) . '">' . esc_html__( 'Undo', 'axle-smoke-test' ) . '</a>';
			}
			printf( '<div class="notice notice-%1$s is-dismissible ard-notice" role="status"><p>%2$s%3$s</p></div>', esc_attr( $messages[ $message ][0] ), esc_html( $messages[ $message ][1] ), wp_kses( $undo, Html::allowed() ) );
		}
	}

	/**
	 * What the check says after "Test again".
	 *
	 * @return array{0: string, 1: string}
	 */
	private function recheck_message(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$id     = isset( $_GET['ard-check'] ) ? sanitize_key( wp_unslash( $_GET['ard-check'] ) ) : '';
		$report = $this->history->latest();
		$result = $report['results'][ $id ] ?? null;
		if ( ! is_array( $result ) ) {
			return array( 'success', __( 'Checked again.', 'axle-smoke-test' ) );
		}
		$good = Result::GOOD === ( $result['status'] ?? '' );

		return array(
			$good ? 'success' : 'warning',
			/* translators: 1: check name, 2: what it says now. */
			sprintf( __( '%1$s, checked again: %2$s. If you changed a PHP file, restart PHP first so it is read.', 'axle-smoke-test' ), (string) ( $result['label'] ?? $id ), (string) ( $result['summary'] ?? '' ) ),
		);
	}

	/**
	 * The "Run checks again" form.
	 *
	 * @param string $label Button label.
	 */
	private function run_form( string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-actions ard-run-form" data-ard-run>';
		wp_nonce_field( 'axle_smoke_test_doctor_run' );
		echo '<input type="hidden" name="action" value="axle_smoke_test_doctor_run">';
		echo '<button type="submit" class="button button-primary ard-run">' . esc_html( $label ) . '</button>';
		echo '<span class="ard-running" hidden><span class="spinner is-active"></span>' . esc_html__( 'Running the checks. This takes a few seconds.', 'axle-smoke-test' ) . '</span>';
		echo '</form>';
	}

	/**
	 * The Checks tab.
	 */
	private function render_checks(): void {
		$report = $this->history->latest();
		if ( ! $report ) {
			echo '<div class="axle-empty ard-empty" data-ard-autorun>';
			echo '<p>' . esc_html__( 'No checks have run yet. They run inside a web request, so the values are the ones your visitors get.', 'axle-smoke-test' ) . '</p>';
			$this->run_form( __( 'Run the checks', 'axle-smoke-test' ) );
			echo '</div>';

			return;
		}

		$this->slow = isset( $report['slow_queries'] ) && is_array( $report['slow_queries'] ) ? $report['slow_queries'] : array();
		$this->summary( $report );
		$this->groups( (array) $report['results'] );
	}

	/**
	 * Tools > Smoke Test on a site of a network: the checks about this site, run live.
	 */
	private function render_site_checks(): void {
		echo '<p class="axle-intro">' . esc_html__( 'PHP, OPcache and the object cache are shared by every site of this network. The network admin sees them under Network Admin > Settings > Smoke Test. These checks are about this site.', 'axle-smoke-test' ) . '</p>';
		$report     = $this->runner->run(
			array(
				'per_site' => true,
				'source'   => 'screen',
			)
		);
		$this->slow = isset( $report['slow_queries'] ) && is_array( $report['slow_queries'] ) ? $report['slow_queries'] : array();
		$this->groups( (array) $report['results'] );
	}

	/**
	 * The summary bar.
	 *
	 * @param array $report The report.
	 */
	private function summary( array $report ): void {
		$counts = (array) $report['counts'];
		// The host from the settings now, so a changed override shows at once.
		$host = $this->hosts->current();

		echo '<div class="axle-stats ard-summary">';
		$stats = array(
			Result::CRITICAL    => 'error',
			Result::RECOMMENDED => 'warning',
			Result::GOOD        => 'good',
		);
		foreach ( $stats as $status => $tone ) {
			printf(
				'<div class="axle-stat axle-stat--%1$s ard-count ard-count--%4$s"><span class="axle-stat__value ard-count-number">%2$d</span><span class="axle-stat__label">%3$s</span></div>',
				esc_attr( $tone ),
				(int) ( $counts[ $status ] ?? 0 ),
				esc_html( Result::status_label( $status ) ),
				esc_attr( $status )
			);
		}
		echo '</div>';

		echo '<section class="axle-card ard-host-card">';
		echo '<dl class="axle-facts">';
		echo '<dt>' . esc_html__( 'Host', 'axle-smoke-test' ) . '</dt><dd><strong class="ard-host-name">' . esc_html( $host['label'] ) . '</strong>';
		echo ' <a href="' . esc_url( self::url( 'settings' ) . '#ard-host' ) . '">' . esc_html__( 'Change', 'axle-smoke-test' ) . '<span class="screen-reader-text"> ' . esc_html__( 'the host', 'axle-smoke-test' ) . '</span></a>';
		echo '<details class="ard-evidence"><summary>' . esc_html__( 'How it was detected', 'axle-smoke-test' ) . '</summary><ul>';
		foreach ( $host['evidence'] as $line ) {
			echo '<li>' . esc_html( (string) $line ) . '</li>';
		}
		echo '</ul></details></dd>';
		echo '<dt>' . esc_html__( 'Last run', 'axle-smoke-test' ) . '</dt><dd>' . wp_kses( AxleUi::relative_time( (int) $report['time'] ), Html::allowed() ) . ', ';
		echo 'cli' === ( $report['sapi'] ?? '' ) ? esc_html__( 'in WP-CLI (the probe failed)', 'axle-smoke-test' ) : esc_html__( 'in the web server', 'axle-smoke-test' );
		echo '</dd></dl>';
		$this->run_form( __( 'Run checks again', 'axle-smoke-test' ) );
		echo '</section>';
	}

	/**
	 * The results, by group.
	 *
	 * @param array $results Results.
	 */
	private function groups( array $results ): void {
		$host = $this->hosts->current();
		foreach ( Registry::groups() as $group => $label ) {
			$rows = array_filter(
				$results,
				static function ( $result ) use ( $group ) {
					return ( $result['group'] ?? '' ) === $group;
				}
			);
			if ( ! $rows ) {
				continue;
			}
			uasort(
				$rows,
				static function ( $a, $b ) {
					return Result::rank( (string) $b['status'] ) <=> Result::rank( (string) $a['status'] );
				}
			);

			echo '<section class="ard-group" id="ard-group-' . esc_attr( $group ) . '" aria-labelledby="ard-group-' . esc_attr( $group ) . '-title">';
			echo '<h2 class="axle-card__title" id="ard-group-' . esc_attr( $group ) . '-title">' . esc_html( $label ) . '</h2>';
			foreach ( $rows as $result ) {
				$this->row( $result, $host );
			}
			echo '</section>';
		}
	}

	/**
	 * One result.
	 *
	 * @param array $result The result.
	 * @param array $host   The host.
	 */
	private function row( array $result, array $host ): void {
		$id     = (string) $result['id'];
		$status = (string) $result['status'];

		echo '<div class="axle-card ard-check ard-check--' . esc_attr( $status ) . '" id="ard-check-' . esc_attr( $id ) . '" data-check="' . esc_attr( $id ) . '">';
		echo '<div class="ard-check-head">';
		echo wp_kses( self::badge( $status ), Html::allowed() );
		echo '<h3 class="ard-check-title">' . esc_html( (string) $result['label'] ) . '</h3>';
		echo '<p class="ard-check-summary">' . esc_html( (string) $result['summary'] );
		if ( ! empty( $result['inferred'] ) ) {
			echo ' <span class="ard-inferred">' . esc_html__( '(inferred)', 'axle-smoke-test' ) . '</span>';
		}
		echo '</p></div>';

		if ( '' !== (string) $result['value'] || '' !== (string) $result['expected'] ) {
			echo '<dl class="axle-facts ard-values">';
			if ( '' !== (string) $result['value'] ) {
				echo '<dt>' . esc_html__( 'Value', 'axle-smoke-test' ) . '</dt><dd class="ard-value">' . esc_html( (string) $result['value'] ) . '</dd>';
			}
			if ( '' !== (string) $result['expected'] ) {
				echo '<dt>' . esc_html__( 'Expected', 'axle-smoke-test' ) . '</dt><dd class="ard-expected">' . esc_html( (string) $result['expected'] ) . '</dd>';
			}
			echo '</dl>';
		}

		echo '<details class="ard-why"><summary>' . esc_html__( 'Why it matters', 'axle-smoke-test' ) . '</summary>';
		echo '<p>' . esc_html( (string) $result['why'] ) . '</p>';
		if ( 'db_autoload' !== $id && ! empty( $result['details'] ) ) {
			echo '<ul class="ard-details">';
			foreach ( (array) $result['details'] as $line ) {
				echo '<li>' . esc_html( (string) $line ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</details>';

		if ( 'db_autoload' === $id ) {
			$this->autoload_table( $result );
		}
		if ( 'db_slow_queries' === $id ) {
			$this->slow_details();
		}
		if ( 'page_cache' === $id ) {
			echo '<p><a href="' . esc_url( self::url( 'page-cache' ) ) . '">' . esc_html__( 'See each page and what stops its cache', 'axle-smoke-test' ) . '</a></p>';
		}

		if ( in_array( $status, array( Result::CRITICAL, Result::RECOMMENDED ), true ) ) {
			$this->fix( $result, $host );
		}
		echo '</div>';
	}

	/**
	 * "How to fix on <host>", with the support ticket.
	 *
	 * @param array $result The result.
	 * @param array $host   The host.
	 */
	private function fix( array $result, array $host ): void {
		FixCard::render( $this->fixes, $result, $host );
	}

	/**
	 * The biggest autoloaded options, with "Turn autoload off".
	 *
	 * @param array $result The db_autoload result.
	 */
	private function autoload_table( array $result ): void {
		$top = (array) ( $result['data']['top'] ?? array() );
		if ( ! $top ) {
			return;
		}
		$large      = (array) ( $result['data']['large'] ?? array() );
		$transients = (array) ( $result['data']['transients'] ?? array() );
		$inactive   = (array) ( $result['data']['inactive'] ?? array() );

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Biggest autoloaded options', 'axle-smoke-test' ) . '"><table class="widefat striped ard-autoload"><caption>' . esc_html__( 'Biggest autoloaded options', 'axle-smoke-test' ) . '</caption><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Option', 'axle-smoke-test' ) . '</th>';
		echo '<th scope="col" class="num">' . esc_html__( 'Size', 'axle-smoke-test' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Owner', 'axle-smoke-test' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'axle-smoke-test' ) . '</span></th>';
		echo '</tr></thead><tbody>';
		foreach ( $top as $option ) {
			$name  = (string) $option['name'];
			$state = (string) ( $option['owner_status'] ?? '' );
			$flags = array();
			if ( in_array( $name, $large, true ) ) {
				$flags[] = __( 'over the size limit', 'axle-smoke-test' );
			}
			if ( 'inactive' === $state ) {
				$flags[] = __( 'plugin inactive', 'axle-smoke-test' );
			}
			echo '<tr data-option="' . esc_attr( $name ) . '"><td><code>' . esc_html( $name ) . '</code>';
			if ( $flags ) {
				echo ' <span class="axle-badge axle-badge--warning ard-flag">' . esc_html( implode( ', ', $flags ) ) . '</span>';
			}
			echo '</td><td class="num">' . esc_html( size_format( (int) $option['size'], 1 ) ) . '</td>';
			echo '<td>' . esc_html( '' !== (string) $option['owner'] ? (string) $option['owner'] : __( 'Unknown', 'axle-smoke-test' ) ) . '</td><td>';
			if ( 'core' !== $state ) {
				$this->autoload_button( $name );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		foreach (
			array(
				array( $transients, __( 'Autoloaded transients', 'axle-smoke-test' ) ),
				array( array_diff( $inactive, array_column( $top, 'name' ) ), __( 'Autoloaded options of inactive plugins', 'axle-smoke-test' ) ),
			) as $list
		) {
			if ( $list[0] ) {
				echo '<h3>' . esc_html( $list[1] ) . '</h3><ul class="ard-option-list">';
				foreach ( $list[0] as $name ) {
					echo '<li><code>' . esc_html( (string) $name ) . '</code> ';
					$this->autoload_button( (string) $name );
					echo '</li>';
				}
				echo '</ul>';
			}
		}
	}

	/**
	 * A "Turn autoload off" button for one option.
	 *
	 * @param string $name Option name.
	 */
	private function autoload_button( string $name ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ard-inline-form">';
		wp_nonce_field( 'axle_smoke_test_doctor_autoload', '_wpnonce', true, true );
		echo '<input type="hidden" name="action" value="axle_smoke_test_doctor_autoload">';
		echo '<input type="hidden" name="option" value="' . esc_attr( $name ) . '">';
		echo '<button type="submit" class="button button-small">' . esc_html__( 'Turn autoload off', 'axle-smoke-test' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></button>';
		echo '</form>';
	}

	/**
	 * The Compare tab: with another day, or with another site.
	 */
	private function render_compare(): void {
		$view  = self::view();
		$views = array(
			'day'  => __( 'With another day', 'axle-smoke-test' ),
			'site' => __( 'With another site', 'axle-smoke-test' ),
		);
		echo '<ul class="subsubsub ard-views" aria-label="' . esc_attr__( 'Compare views', 'axle-smoke-test' ) . '">';
		$last = array_key_last( $views );
		foreach ( $views as $id => $label ) {
			printf(
				'<li><a href="%1$s"%2$s%3$s>%4$s</a>%5$s</li>',
				esc_url( self::url( 'compare', array( 'view' => $id ) ) ),
				$id === $view ? ' class="current" aria-current="page"' : '',
				'',
				esc_html( $label ),
				$id !== $last ? ' |' : ''
			);
		}
		echo '</ul><br class="clear">';

		if ( 'site' === $view ) {
			$this->compare->render();

			return;
		}
		$this->timeline->render();
		$this->render_history();
	}

	/**
	 * The snapshots: each check over time, and one row per snapshot.
	 */
	private function render_history(): void {
		$snapshots = $this->history->all();
		echo '<p class="axle-intro">' . esc_html__( 'A snapshot is stored after each full run, and the checks run once a day on their own. A check that got worse is marked as a regression and emailed to the alert recipients.', 'axle-smoke-test' ) . '</p>';
		if ( ! $snapshots ) {
			echo '<div class="axle-empty ard-empty"><p>' . esc_html__( 'No snapshots yet. One is stored after each full run, so run the checks from the Checks tab.', 'axle-smoke-test' ) . '</p></div>';

			return;
		}

		$latest = end( $snapshots );
		$labels = array();
		foreach ( $this->registry->all() as $id => $check ) {
			$labels[ $id ] = $check->label();
		}

		echo '<h2 class="axle-card__title">' . esc_html__( 'Each check over time', 'axle-smoke-test' ) . '</h2>';
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Each check over time', 'axle-smoke-test' ) . '"><table class="widefat striped ard-history-checks"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Check', 'axle-smoke-test' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status, oldest first', 'axle-smoke-test' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Now', 'axle-smoke-test' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( (array) $latest['results'] as $id => $now ) {
			$regressed = in_array( $id, (array) ( $latest['regressions'] ?? array() ), true );
			echo '<tr class="' . ( $regressed ? 'ard-regressed' : '' ) . '" data-check="' . esc_attr( (string) $id ) . '"><th scope="row"><a href="' . esc_url( self::url( 'checks' ) . '#ard-check-' . rawurlencode( (string) $id ) ) . '">' . esc_html( $labels[ $id ] ?? (string) $id ) . '</a>';
			if ( $regressed ) {
				echo ' <span class="axle-badge axle-badge--error ard-flag">' . esc_html__( 'Regression', 'axle-smoke-test' ) . '</span>';
			}
			echo '</th><td><ol class="ard-spark">';
			foreach ( $snapshots as $snapshot ) {
				$status = (string) ( $snapshot['results'][ $id ]['status'] ?? '' );
				$when   = wp_strip_all_tags( AxleUi::relative_time( (int) $snapshot['time'] ) );
				$label  = '' !== $status ? Result::status_label( $status ) : __( 'Not run', 'axle-smoke-test' );
				echo '<li class="ard-spark-dot ard-spark-dot--' . esc_attr( '' !== $status ? $status : 'none' ) . '" title="' . esc_attr( $when . ': ' . $label ) . '"><span class="screen-reader-text">' . esc_html( $when . ': ' . $label ) . '</span></li>';
			}
			echo '</ol></td>';
			echo '<td>' . wp_kses( self::badge( (string) $now['status'] ), Html::allowed() ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<h2 class="axle-card__title ard-snapshots-title">' . esc_html__( 'Snapshots', 'axle-smoke-test' ) . '</h2>';
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Snapshots', 'axle-smoke-test' ) . '"><table class="widefat striped ard-snapshots"><thead><tr>';
		foreach ( array( __( 'Time', 'axle-smoke-test' ), __( 'Host', 'axle-smoke-test' ), __( 'Critical', 'axle-smoke-test' ), __( 'Recommended', 'axle-smoke-test' ), __( 'Good', 'axle-smoke-test' ), __( 'Regressions', 'axle-smoke-test' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$hosts = Hosts::labels();
		foreach ( array_reverse( $snapshots ) as $snapshot ) {
			$counts      = Runner::counts( (array) $snapshot['results'] );
			$regressions = array_map(
				static function ( $id ) use ( $labels ) {
					return $labels[ $id ] ?? $id;
				},
				(array) ( $snapshot['regressions'] ?? array() )
			);
			echo '<tr' . ( $regressions ? ' class="ard-regressed"' : '' ) . '>';
			echo '<td>' . wp_kses( AxleUi::relative_time( (int) $snapshot['time'] ), Html::allowed() ) . '</td>';
			echo '<td>' . esc_html( $hosts[ $snapshot['host'] ] ?? (string) $snapshot['host'] ) . '</td>';
			echo '<td>' . (int) $counts[ Result::CRITICAL ] . '</td><td>' . (int) $counts[ Result::RECOMMENDED ] . '</td><td>' . (int) $counts[ Result::GOOD ] . '</td>';
			echo '<td>' . esc_html( $regressions ? implode( ', ', $regressions ) : '-' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The queries behind the slow queries check: the pages loaded and the
	 * queries by total time, in an expanding block of the check's row.
	 */
	private function slow_details(): void {
		$slow = $this->slow;
		if ( ! $slow ) {
			return;
		}

		$limit = (float) ( $slow['threshold_ms'] ?? Settings::slow_query_ms() );
		echo '<details class="ard-slow-details"><summary>' . esc_html__( 'Queries by total time', 'axle-smoke-test' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Each run loads the key pages of the site with query logging on and groups the queries by shape, with numbers and strings taken out. Slowest total time first.', 'axle-smoke-test' ) . '</p>';
		echo '<h4>' . esc_html__( 'Pages loaded', 'axle-smoke-test' ) . '</h4><ul class="ard-pages">';
		foreach ( (array) ( $slow['probed'] ?? array() ) as $url ) {
			echo '<li><a href="' . esc_url( (string) $url ) . '">' . esc_html( (string) $url ) . '</a></li>';
		}
		foreach ( (array) ( $slow['failed'] ?? array() ) as $url ) {
			/* translators: %s: URL and error. */
			echo '<li>' . esc_html( sprintf( __( 'Failed: %s', 'axle-smoke-test' ), (string) $url ) ) . '</li>';
		}
		echo '</ul>';

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Queries by total time', 'axle-smoke-test' ) . '"><table class="widefat striped ard-slow"><caption>' . esc_html__( 'Queries by total time', 'axle-smoke-test' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Query', 'axle-smoke-test' ), __( 'Component', 'axle-smoke-test' ), __( 'Calls', 'axle-smoke-test' ), __( 'Total ms', 'axle-smoke-test' ), __( 'Average ms', 'axle-smoke-test' ), __( 'Slowest ms', 'axle-smoke-test' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( (array) ( $slow['digests'] ?? array() ), 0, 50 ) as $digest ) {
			$calls = max( 1, (int) $digest['calls'] );
			$over  = (float) $digest['max_ms'] >= $limit;
			echo '<tr' . ( $over ? ' class="ard-regressed"' : '' ) . '><td><code class="ard-sql">' . esc_html( (string) $digest['sql'] ) . '</code></td>';
			echo '<td>' . esc_html( (string) $digest['component'] ) . '</td>';
			echo '<td class="num">' . (int) $digest['calls'] . '</td>';
			echo '<td class="num">' . esc_html( number_format_i18n( (float) $digest['total_ms'], 2 ) ) . '</td>';
			echo '<td class="num">' . esc_html( number_format_i18n( (float) $digest['total_ms'] / $calls, 2 ) ) . '</td>';
			echo '<td class="num">' . esc_html( number_format_i18n( (float) $digest['max_ms'], 2 ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></details>';
	}

	/**
	 * The Settings tab.
	 */
	private function render_settings(): void {
		$settings   = $this->settings->all();
		$thresholds = $this->settings->thresholds();
		$detected   = $this->hosts->current();
		$labels     = array(
			'opcache_memory_pct'  => __( 'OPcache memory used (%)', 'axle-smoke-test' ),
			'opcache_strings_pct' => __( 'Interned strings buffer used (%)', 'axle-smoke-test' ),
			'opcache_keys_pct'    => __( 'OPcache file slots used (%)', 'axle-smoke-test' ),
			'opcache_hit_rate'    => __( 'Lowest OPcache hit rate (%)', 'axle-smoke-test' ),
			'object_hit_rate'     => __( 'Lowest object cache hit rate (%)', 'axle-smoke-test' ),
			'autoload_single_kb'  => __( 'Largest single autoloaded option (KB)', 'axle-smoke-test' ),
			'cron_late_minutes'   => __( 'Cron events late by (minutes)', 'axle-smoke-test' ),
			'loopback_ms'         => __( 'Slowest loopback (ms)', 'axle-smoke-test' ),
			'disk_free_mb'        => __( 'Least free disk space (MB)', 'axle-smoke-test' ),
			'eol_warning_days'    => __( 'Warn before end of support (days)', 'axle-smoke-test' ),
			'bootstrap_ms'        => __( 'Slowest plugin load when OPcache is hidden (ms)', 'axle-smoke-test' ),
			'timing_ms'           => __( 'Page got slower by at least (ms)', 'axle-smoke-test' ),
			'timing_pct'          => __( 'and by at least (%)', 'axle-smoke-test' ),
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ard-settings">';
		wp_nonce_field( 'axle_smoke_test_doctor_settings' );
		echo '<input type="hidden" name="action" value="axle_smoke_test_doctor_settings">';
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'General', 'axle-smoke-test' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="ard-host">' . esc_html__( 'Host', 'axle-smoke-test' ) . '</label></th><td>';
		echo '<select id="ard-host" name="host" aria-describedby="ard-host-help">';
		/* translators: %s: detected host name. */
		echo '<option value="auto"' . selected( 'auto', $settings['host'], false ) . '>' . esc_html( sprintf( __( 'Detect it (%s)', 'axle-smoke-test' ), $detected['overridden'] ? $detected['detected'] : $detected['label'] ) ) . '</option>';
		foreach ( Hosts::labels() as $id => $label ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $id, $settings['host'], false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description" id="ard-host-help">' . esc_html__( 'Picks which fixes and support tickets you see. Evidence:', 'axle-smoke-test' ) . ' ' . esc_html( implode( '; ', (array) $detected['evidence'] ) ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Front-end sampling', 'axle-smoke-test' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Front-end sampling', 'axle-smoke-test' ) . '</legend>';
		echo '<input type="hidden" name="sampling" value="0"><label><input type="checkbox" name="sampling" value="1"' . checked( ! empty( $settings['sampling'] ), true, false ) . '> ' . esc_html__( 'Sample front-end requests for the object cache hit rate and peak memory', 'axle-smoke-test' ) . '</label><br>';
		echo '<label for="ard-sample-rate">' . esc_html__( 'One request in', 'axle-smoke-test' ) . '</label> <input type="number" min="1" max="10000" class="small-text" id="ard-sample-rate" name="sample_rate" value="' . esc_attr( (string) $settings['sample_rate'] ) . '">';
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'PHP patch level', 'axle-smoke-test' ) . '</th><td>';
		echo '<input type="hidden" name="patch_check" value="0"><label><input type="checkbox" name="patch_check" value="1" aria-describedby="ard-patch-help"' . checked( ! empty( $settings['patch_check'] ), true, false ) . '> ' . esc_html__( 'Compare PHP with the latest releases on php.net', 'axle-smoke-test' ) . '</label>';
		echo '<p class="description" id="ard-patch-help">' . esc_html__( 'Fetches the public release list from php.net once a week. Nothing about this site is sent. Off by default.', 'axle-smoke-test' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Page timing', 'axle-smoke-test' ) . '</th><td>';
		echo '<input type="hidden" name="timing" value="0"><label><input type="checkbox" name="timing" value="1" aria-describedby="ard-timing-help"' . checked( ! empty( $settings['timing'] ), true, false ) . '> ' . esc_html__( 'Time the key pages every day and after each update', 'axle-smoke-test' ) . '</label>';
		echo '<p class="description" id="ard-timing-help">' . esc_html__( 'Loads your key pages from the server with page caches left out, and matches a slowdown to the updates made since the last timing. Requests go to this site only.', 'axle-smoke-test' ) . '</p></td></tr>';

		echo '<tr id="ard-confirm"><th scope="row">' . esc_html__( 'Confirm it', 'axle-smoke-test' ) . '</th><td>';
		echo '<input type="hidden" name="confirm" value="0"><label><input type="checkbox" name="confirm" value="1" aria-describedby="ard-confirm-help"' . checked( ! empty( $settings['confirm'] ), true, false ) . '> ' . esc_html__( 'Allow loading one page once without one plugin, to see if that plugin made it slower', 'axle-smoke-test' ) . '</label>';
		/* translators: %s: file name. */
		echo '<p class="description" id="ard-confirm-help">' . esc_html( sprintf( __( 'Adds one small file to the must-use plugins folder (%s). It does nothing for visitors: it acts only on a request that carries a single-use token made a moment ago, and every other request loads every plugin. The file is removed when you turn this off, deactivate the plugin or delete it.', 'axle-smoke-test' ), \AryanX\Axle\SmokeTest\Doctor\Timing\Loader::FILE ) ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="ard-recipients">' . esc_html__( 'Alert recipients', 'axle-smoke-test' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="ard-recipients" name="recipients" aria-describedby="ard-recipients-help" value="' . esc_attr( (string) $settings['recipients'] ) . '">';
		echo '<p class="description" id="ard-recipients-help">' . esc_html__( 'Email addresses, separated by commas, for when a check gets worse. Empty: the site admin email.', 'axle-smoke-test' ) . '</p></td></tr>';
		echo '</tbody></table></section>';

		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Thresholds', 'axle-smoke-test' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		foreach ( $labels as $key => $label ) {
			echo '<tr><th scope="row"><label for="ard-t-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<input type="number" step="any" min="0" class="small-text" id="ard-t-' . esc_attr( $key ) . '" name="thresholds[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $thresholds[ $key ] ) . '">';
			echo '</td></tr>';
		}
		echo '</tbody></table></section>';
		submit_button( __( 'Save settings', 'axle-smoke-test' ) );
		echo '</form>';
	}

	/**
	 * Checks the capability and nonce of a form.
	 *
	 * @param string $action Nonce action.
	 */
	private static function verify( string $action ): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-smoke-test' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the screen with a message.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Query arguments.
	 */
	private static function back( string $tab, array $args ): void {
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	/**
	 * Runs the checks from the form.
	 */
	public function handle_run(): void {
		self::verify( 'axle_smoke_test_doctor_run' );
		$this->runner->run( array( 'source' => 'screen' ) );
		self::back( 'checks', array( 'ard-message' => 'ran' ) );
	}

	/**
	 * Saves the settings.
	 */
	public function handle_settings(): void {
		self::verify( 'axle_smoke_test_doctor_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in self::verify().
		$input = array();
		foreach ( array( 'host', 'sampling', 'sample_rate', 'patch_check', 'recipients', 'timing', 'confirm' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$input[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		if ( isset( $_POST['thresholds'] ) && is_array( $_POST['thresholds'] ) ) {
			$input['thresholds'] = array_map( 'sanitize_text_field', wp_unslash( $_POST['thresholds'] ) );
		}
		// phpcs:enable
		$this->settings->save( $input );
		$unwritable = ! empty( $input['confirm'] ) && ! $this->settings->get( 'confirm' );
		self::back( 'settings', array( 'ard-message' => $unwritable ? 'loader' : 'saved' ) );
	}

	/**
	 * Turns autoload off for one option, then checks autoload again.
	 */
	public function handle_autoload(): void {
		self::verify( 'axle_smoke_test_doctor_autoload' );
		$option = isset( $_POST['option'] ) ? sanitize_text_field( wp_unslash( $_POST['option'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in self::verify().
		$done   = $this->autoload->disable( array( $option ) );
		$this->refresh( 'db_autoload' );
		self::back(
			'checks',
			array(
				'ard-message' => $done['changed'] ? 'autoload' : ( self::is_protected_name( $option ) ? 'protected' : 'unchanged' ),
				'ard-option'  => rawurlencode( $option ),
			)
		);
	}

	/**
	 * Whether Smoke Test refuses to touch an option.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function is_protected_name( string $name ): bool {
		return Autoload::is_protected( $name );
	}

	/**
	 * Turns autoload back on for an option, to undo "Turn autoload off".
	 */
	public function handle_autoload_undo(): void {
		self::verify( 'axle_smoke_test_doctor_autoload_undo' );
		$option = isset( $_GET['option'] ) ? sanitize_text_field( wp_unslash( $_GET['option'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in self::verify().
		$done   = $this->autoload->enable( array( $option ) );
		$this->refresh( 'db_autoload' );
		self::back(
			'checks',
			array(
				'ard-message' => $done['changed'] ? 'restored' : 'unchanged',
				'ard-option'  => rawurlencode( $option ),
			)
		);
	}

	/**
	 * Runs one check again, after the person applied a setting.
	 */
	public function handle_recheck(): void {
		self::verify( 'axle_smoke_test_doctor_recheck' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in self::verify().
		$id = isset( $_POST['check'] ) ? sanitize_key( wp_unslash( $_POST['check'] ) ) : '';
		if ( '' === $id || ! $this->registry->get( $id ) ) {
			self::back( 'checks', array() );
		}
		$this->refresh( $id );

		/**
		 * Fires after a check was run again by hand, so the fix can be confirmed.
		 *
		 * @param string $id Check ID.
		 */
		do_action( 'axle_smoke_test_doctor_check_retested', $id );
		self::back(
			'checks',
			array(
				'ard-message' => 'rechecked',
				'ard-check'   => $id,
			)
		);
	}

	/**
	 * Dismisses the regression notice.
	 */
	public function handle_dismiss(): void {
		self::verify( 'axle_smoke_test_doctor_dismiss' );
		$notice = $this->alerts->notice();
		Notice::dismiss_for( get_current_user_id(), (int) ( $notice['time'] ?? 0 ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url() );
		exit;
	}

	/**
	 * Runs one check again and updates it in the stored report.
	 *
	 * @param string $id Check ID.
	 */
	public function refresh( string $id ): void {
		$report = $this->history->latest();
		if ( ! $report ) {
			return;
		}
		$fresh = $this->runner->run_local(
			array(
				'checks' => array( $id ),
				'save'   => false,
			)
		);
		if ( isset( $fresh['results'][ $id ] ) ) {
			$report['results'][ $id ] = $fresh['results'][ $id ];
			$report['counts']         = Runner::counts( (array) $report['results'] );
			Store::set( History::REPORT, $report );
		}
	}
}

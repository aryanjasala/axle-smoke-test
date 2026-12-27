<?php
/**
 * What the site can do: a list of registered things, compared run to run.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * Pages can all be green while an update quietly removes a shortcode, a
 * block, a REST route or a recurring cron event. Each run reads what is
 * registered, in a clean front-end request of this site, and compares it
 * with the list from the last run that lost nothing. What disappeared is
 * blamed on the plugin or theme whose code registered it, found from the
 * file of its callback. Read only: nothing is written outside the options.
 */
class Capabilities implements Service {

	public const BASELINE_OPTION = 'axle_smoke_test_capabilities';
	public const PENDING_OPTION  = 'axle_smoke_test_capabilities_pending';
	public const HEADER          = 'X-Axle-Smoke-Capabilities';

	/** Most names kept per type, and most names shown per type in a run. */
	private const MAX_NAMES = 5000;
	private const MAX_SHOWN = 20;

	/** The types a snapshot holds. */
	public const TYPES = array( 'post_types', 'taxonomies', 'blocks', 'shortcodes', 'rest_routes', 'cron_hooks' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the service.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Answers the snapshot request, late, when every plugin has registered.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_serve' ), 9999 );
	}

	/**
	 * Sends the snapshot when the request carries a valid one-time token.
	 */
	public static function maybe_serve(): void {
		Probe::serve( self::HEADER, array( self::class, 'collect' ) );
	}

	/**
	 * Reads what is registered now.
	 *
	 * @return array{v: int, taken: int, types: array<string, string[]>, owners: array<string, array<string, string>>, rewrite: int}
	 */
	public static function collect(): array {
		global $shortcode_tags;

		/**
		 * Filters which types of registrations a snapshot holds.
		 *
		 * @param string[] $types Default post_types, taxonomies, blocks, shortcodes, rest_routes, cron_hooks.
		 */
		$wanted = array_map( 'strval', (array) apply_filters( 'axle_smoke_test_capability_types', self::TYPES ) );
		$types  = array();
		$owners = array();
		$source = new Attribution();
		$owner  = static function ( $callback ) use ( $source ): string {
			$file = self::callback_file( $callback );
			if ( '' === $file ) {
				return '';
			}
			$found = $source->source( $file );
			return 'core' === $found || 'unknown' === $found ? '' : $found;
		};
		$add    = static function ( string $type, string $name, string $by = '' ) use ( &$types, &$owners ): void {
			if ( self::is_server_check( $name ) ) {
				return;
			}
			$types[ $type ][] = $name;
			if ( '' !== $by ) {
				$owners[ $type ][ $name ] = $by;
			}
		};

		if ( in_array( 'post_types', $wanted, true ) ) {
			foreach ( array_keys( get_post_types() ) as $name ) {
				$add( 'post_types', (string) $name );
			}
		}
		if ( in_array( 'taxonomies', $wanted, true ) ) {
			foreach ( array_keys( get_taxonomies() ) as $name ) {
				$add( 'taxonomies', (string) $name );
			}
		}
		if ( in_array( 'blocks', $wanted, true ) && class_exists( '\WP_Block_Type_Registry' ) ) {
			foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $block ) {
				$add( 'blocks', (string) $name, $owner( $block->render_callback ) );
			}
		}
		if ( in_array( 'shortcodes', $wanted, true ) ) {
			foreach ( (array) $shortcode_tags as $tag => $callback ) {
				$add( 'shortcodes', (string) $tag, $owner( $callback ) );
			}
		}
		if ( in_array( 'rest_routes', $wanted, true ) && function_exists( 'rest_get_server' ) ) {
			foreach ( rest_get_server()->get_routes() as $route => $endpoints ) {
				$first = isset( $endpoints[0]['callback'] ) ? $endpoints[0]['callback'] : null;
				$add( 'rest_routes', (string) $route, $first ? $owner( $first ) : '' );
			}
		}
		if ( in_array( 'cron_hooks', $wanted, true ) ) {
			foreach ( self::recurring_hooks() as $hook ) {
				$by = '';
				if ( isset( $GLOBALS['wp_filter'][ $hook ] ) && $GLOBALS['wp_filter'][ $hook ] instanceof \WP_Hook ) {
					foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $callbacks ) {
						foreach ( $callbacks as $registered ) {
							$by = $owner( $registered['function'] );
							if ( '' !== $by ) {
								break 2;
							}
						}
					}
				}
				$add( 'cron_hooks', $hook, $by );
			}
		}

		foreach ( $types as $type => $names ) {
			$names = array_values( array_unique( $names ) );
			sort( $names );
			$types[ $type ] = array_slice( $names, 0, self::MAX_NAMES );
		}

		$rules    = get_option( 'rewrite_rules' );
		$snapshot = array(
			'v'       => 1,
			'taken'   => time(),
			'types'   => $types,
			'owners'  => $owners,
			'rewrite' => is_array( $rules ) ? count( $rules ) : 0,
		);

		/**
		 * Filters the snapshot of what the site can do, before it is compared.
		 *
		 * @param array $snapshot v, taken, types (type => sorted names), owners (type => name => plugin:<folder>, theme:<stylesheet> or mu-plugin:<file>) and rewrite (rule count).
		 */
		$filtered = apply_filters( 'axle_smoke_test_capability_snapshot', $snapshot );

		return isset( $filtered['types'] ) ? $filtered : $snapshot;
	}

	/**
	 * Whether a REST route or a cron hook belongs to the server checks, here or
	 * in the Axle Runtime Doctor plugin they came from. Switching them off or
	 * moving them over is a choice, not a loss.
	 *
	 * @param string $name Route or hook.
	 * @return bool
	 */
	private static function is_server_check( string $name ): bool {
		foreach ( array( 'axle_smoke_test_doctor_', '/axle-smoke-test/v1/doctor', 'axle_runtime_doctor_', '/axle-runtime-doctor/v1' ) as $start ) {
			if ( 0 === strpos( $name, $start ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hooks that repeat. One-off events come and go, so they are not a capability.
	 *
	 * @return string[]
	 */
	private static function recurring_hooks(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( (array) $events as $hook => $instances ) {
				foreach ( (array) $instances as $event ) {
					if ( ! empty( $event['schedule'] ) ) {
						$hooks[] = (string) $hook;
						break;
					}
				}
			}
		}

		return array_values( array_unique( $hooks ) );
	}

	/**
	 * The file a callback is defined in.
	 *
	 * @param mixed $callback A callable.
	 * @return string Empty when it cannot be found.
	 */
	public static function callback_file( $callback ): string {
		try {
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$reflection = new \ReflectionMethod( $callback );
			} elseif ( $callback instanceof \Closure || is_string( $callback ) ) {
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
		} catch ( \ReflectionException $e ) {
			return '';
		}

		return (string) $reflection->getFileName();
	}

	/**
	 * Takes a snapshot in a clean request to this site's front page.
	 *
	 * @return array|\WP_Error
	 */
	public function fetch() {
		$data = Probe::fetch( $this->settings, self::HEADER, 'capabilities' );
		if ( ! is_wp_error( $data ) && ( ! isset( $data['types'] ) || ! is_array( $data['types'] ) ) ) {
			return new \WP_Error( 'axle_smoke_test_capabilities', __( 'The site did not answer with its list of registrations. A page cache or a firewall may be in the way.', 'axle-smoke-test' ) );
		}

		return $data;
	}

	/**
	 * What the last accepted list had that this one does not, and what is new.
	 *
	 * @param array $before The baseline snapshot.
	 * @param array $after  The snapshot just taken.
	 * @return array{lost: array<string, array>, lost_total: int, gained: array<string, int>, sources: array<string, int>, rewrite: array{before: int, after: int}}
	 */
	public static function diff( array $before, array $after ): array {
		$lost    = array();
		$gained  = array();
		$sources = array();
		$total   = 0;
		$kinds   = array_unique( array_merge( array_keys( (array) ( $before['types'] ?? array() ) ), array_keys( (array) ( $after['types'] ?? array() ) ) ) );
		foreach ( $kinds as $type ) {
			$old = array_filter(
				array_map( 'strval', (array) ( $before['types'][ $type ] ?? array() ) ),
				static function ( string $name ): bool {
					return ! self::is_server_check( $name );
				}
			);
			$new = array_map( 'strval', (array) ( $after['types'][ $type ] ?? array() ) );
			// A type missing from one side (a filter changed the list) is not a loss.
			if ( ! isset( $before['types'][ $type ], $after['types'][ $type ] ) ) {
				continue;
			}
			$gone = array_values( array_diff( $old, $new ) );
			$more = array_diff( $new, $old );
			if ( $more ) {
				$gained[ $type ] = count( $more );
			}
			if ( ! $gone ) {
				continue;
			}
			$by = array();
			foreach ( $gone as $name ) {
				$who = (string) ( $before['owners'][ $type ][ $name ] ?? '' );
				if ( '' !== $who ) {
					$by[ $who ]      = ( $by[ $who ] ?? 0 ) + 1;
					$sources[ $who ] = ( $sources[ $who ] ?? 0 ) + 1;
				}
			}
			arsort( $by );
			$total        += count( $gone );
			$lost[ $type ] = array(
				'count'   => count( $gone ),
				'names'   => array_slice( $gone, 0, self::MAX_SHOWN ),
				'sources' => $by,
			);
		}
		arsort( $sources );

		return array(
			'lost'       => $lost,
			'lost_total' => $total,
			'gained'     => $gained,
			'sources'    => $sources,
			'rewrite'    => array(
				'before' => (int) ( $before['rewrite'] ?? 0 ),
				'after'  => (int) ( $after['rewrite'] ?? 0 ),
			),
		);
	}

	/**
	 * The stored list from the last run that lost nothing.
	 *
	 * @return array
	 */
	public static function baseline(): array {
		$stored = get_option( self::BASELINE_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Takes a snapshot for a run and compares it with the baseline. A run that
	 * lost nothing becomes the new baseline. One that lost something waits
	 * for a person to accept it, or for a rollback to bring it back.
	 *
	 * @param array $run The run.
	 * @return array What to keep on the run, empty when the check is off.
	 */
	public function check( array $run ): array {
		/**
		 * Filters whether a run compares what the site can do with the last run.
		 *
		 * @param bool  $enabled Default: the "What the site can do" setting (on).
		 * @param array $run     The run.
		 */
		if ( ! apply_filters( 'axle_smoke_test_capability_check', (bool) $this->settings->get( 'capability_diff' ), $run ) ) {
			return array();
		}

		// A search for the culprit puts old files back on purpose: not what the list should learn from.
		if ( ! empty( $run['context']['culprit'] ) ) {
			return array();
		}

		$snapshot = $this->fetch();
		if ( is_wp_error( $snapshot ) ) {
			return array( 'unavailable' => $snapshot->get_error_message() );
		}

		$baseline = self::baseline();
		if ( ! $baseline ) {
			update_option( self::BASELINE_OPTION, $snapshot, false );
			return array( 'first' => true );
		}

		$diff = self::diff( $baseline, $snapshot );
		if ( ! $diff['lost_total'] ) {
			update_option( self::BASELINE_OPTION, $snapshot, false );
			delete_option( self::PENDING_OPTION );
			return $diff;
		}

		update_option(
			self::PENDING_OPTION,
			array(
				'run'      => (int) ( $run['id'] ?? 0 ),
				'snapshot' => $snapshot,
			),
			false
		);

		/**
		 * Fires when a run finds registrations the site had before and no longer has.
		 *
		 * @param array $diff lost (type => count, names, sources), lost_total, gained, sources and rewrite.
		 * @param array $run  The run.
		 */
		do_action( 'axle_smoke_test_capabilities_lost', $diff, $run );

		return $diff;
	}

	/**
	 * Accepts what a run found as the new list, for when the loss was meant.
	 *
	 * @param Runner $runner Runner, to re-evaluate the run.
	 * @param int    $run_id Run ID.
	 * @return array|\WP_Error The run.
	 */
	public static function accept( Runner $runner, int $run_id ) {
		$run     = $runner->runs()->get( $run_id );
		$pending = get_option( self::PENDING_OPTION, array() );
		if ( ! $run || ! is_array( $pending ) || (int) ( $pending['run'] ?? 0 ) !== $run_id || empty( $pending['snapshot'] ) ) {
			return new \WP_Error( 'axle_smoke_test_nothing_to_accept', __( 'This run has nothing to accept, or a newer run has taken its place.', 'axle-smoke-test' ), array( 'status' => 409 ) );
		}

		update_option( self::BASELINE_OPTION, $pending['snapshot'], false );
		delete_option( self::PENDING_OPTION );

		$context                             = (array) $run['context'];
		$context['capabilities']['accepted'] = true;
		$runner->runs()->update( $run_id, array( 'context' => $context ) );

		/**
		 * Fires when a person accepts that the site lost registrations.
		 *
		 * @param array $run The run.
		 */
		do_action( 'axle_smoke_test_capabilities_accepted', $run );

		return $runner->evaluate( $run_id );
	}
}

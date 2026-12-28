<?php
/**
 * Changes to the server that are not updates: PHP, the web server, the object
 * cache drop-in and an OPcache restart.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Timing;

use AryanX\Axle\SmokeTest\Doctor\Runner;
use AryanX\Axle\SmokeTest\Service;
use AryanX\Axle\SmokeTest\Doctor\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Compares what the server looks like now with what it looked like at the last
 * look, and logs each difference in the update log, so the timeline and the
 * "after ..." text of a slowdown name it. It only looks inside web requests:
 * WP-CLI has another PHP.
 */
final class Markers implements Service {

	public const OPTION = 'axle_smoke_test_doctor_markers';

	/**
	 * The update log.
	 *
	 * @var Updates
	 */
	private Updates $updates;

	/**
	 * Sets up the markers.
	 *
	 * @param Updates $updates Where changes are logged.
	 */
	public function __construct( Updates $updates ) {
		$this->updates = $updates;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'axle_smoke_test_doctor_checks_finished', array( $this, 'observe' ) );
		add_action( 'axle_smoke_test_doctor_timing_started', array( $this, 'observe' ) );
	}

	/**
	 * Looks at the server, in a web request only. A run an ability asked for
	 * is read-only: it neither sets the baseline nor logs a change.
	 *
	 * @param mixed $report The report of a finished run, or what started a timing run.
	 */
	public function observe( $report = null ): void {
		if ( ! self::may_observe( Runner::sapi(), $report ) ) {
			return;
		}

		$this->compare( self::current(), time() );
	}

	/**
	 * Whether a look at the server is allowed: in a web request, and not for a run an ability asked for.
	 *
	 * @param string $sapi   web or cli.
	 * @param mixed  $report The report of a finished run, or what started a timing run.
	 * @return bool
	 */
	public static function may_observe( string $sapi, $report = null ): bool {
		return 'web' === $sapi && ! ( is_array( $report ) && 'ability' === ( $report['source'] ?? '' ) );
	}

	/**
	 * What the server looks like now.
	 *
	 * @return array{php: string, server: string, object_cache: string, opcache: string}
	 */
	public static function current(): array {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$cache    = '';
		$file     = WP_CONTENT_DIR . '/object-cache.php';
		if ( is_readable( $file ) ) {
			$head  = get_file_data(
				$file,
				array(
					'name'    => 'Plugin Name',
					'version' => 'Version',
				) 
			);
			$cache = trim( ( '' !== $head['name'] ? $head['name'] : 'object-cache.php' ) . ' ' . $head['version'] );
		}
		$started = '';
		if ( function_exists( 'opcache_get_status' ) ) {
			$status = @opcache_get_status( false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPressVIPMinimum.Functions.RestrictedFunctions.config_settings_opcache_get_status -- Read only; blocked by opcache.restrict_api on some hosts.
			if ( is_array( $status ) && isset( $status['opcache_statistics']['start_time'] ) ) {
				$started = (string) (int) $status['opcache_statistics']['start_time'];
			}
		}

		/**
		 * Filters what Smoke Test remembers about the server between runs,
		 * to log a change. Remove a key to stop watching it.
		 *
		 * @param array $markers php, server, object_cache, opcache (the time OPcache started).
		 */
		$markers = (array) apply_filters(
			'axle_smoke_test_doctor_markers',
			array(
				'php'          => PHP_VERSION,
				'server'       => $software,
				'object_cache' => $cache,
				'opcache'      => $started,
			)
		);

		return array_map( 'strval', array_filter( $markers, 'is_scalar' ) );
	}

	/**
	 * Logs what differs from the last look, and remembers this one.
	 *
	 * @param array $now  Markers now.
	 * @param int   $time Time now.
	 * @return array[] The events logged.
	 */
	public function compare( array $now, int $time ): array {
		$stored = Store::get( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['markers'] ) ) {
			Store::set(
				self::OPTION,
				array(
					'markers' => $now,
					'logged'  => array(),
				)
			);

			return array();
		}

		$before = (array) $stored['markers'];
		$logged = (array) ( $stored['logged'] ?? array() );
		$events = array();
		foreach ( self::labels() as $key => $label ) {
			if ( ! isset( $now[ $key ], $before[ $key ] ) || (string) $now[ $key ] === (string) $before[ $key ] ) {
				continue;
			}

			// A server that flaps between two values would fill the log: one entry per marker per hour.
			if ( $time - (int) ( $logged[ $key ] ?? 0 ) < HOUR_IN_SECONDS ) {
				continue;
			}

			$event = array(
				'type'   => $key,
				'slug'   => $key,
				'name'   => $label,
				'from'   => 'opcache' === $key ? '' : (string) $before[ $key ],
				'to'     => 'opcache' === $key ? '' : (string) $now[ $key ],
				'source' => 'markers',
			);
			if ( $this->updates->record( $event ) ) {
				$logged[ $key ] = $time;
				$events[]       = $event;
			}
		}

		Store::set(
			self::OPTION,
			array(
				'markers' => array_merge( $before, $now ),
				'logged'  => $logged,
			)
		);

		return $events;
	}

	/**
	 * What each marker is called in the log.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'php'          => __( 'PHP', 'axle-smoke-test' ),
			'server'       => __( 'Web server', 'axle-smoke-test' ),
			'object_cache' => __( 'Object cache drop-in', 'axle-smoke-test' ),
			'opcache'      => __( 'OPcache restarted', 'axle-smoke-test' ),
		);
	}

	/**
	 * Whether an update log type is a change to the server, not to code.
	 *
	 * @param string $type Update type.
	 * @return bool
	 */
	public static function is_server_change( string $type ): bool {
		return in_array( $type, array_keys( self::labels() ), true );
	}
}

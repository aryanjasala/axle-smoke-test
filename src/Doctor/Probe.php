<?php
/**
 * The loopback probe: runs checks inside a real web request.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

use AryanX\Axle\SmokeTest\Admin\AxleUi;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use AryanX\Axle\SmokeTest\Service;
use const AryanX\Axle\SmokeTest\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI and cron run in a different PHP than visitors get: OPcache is
 * usually off on the command line and the ini values differ. So they ask the
 * web server to run the checks, through a REST route that only answers a
 * single-use token, valid for 60 seconds and stored hashed.
 *
 * The same probe reads a cache key back (the object cache roundtrip),
 * reports OPcache coverage in a second request, and, on front-end pages,
 * logs the page's queries for the slow query check.
 */
final class Probe implements Service {

	public const HEADER   = 'X-Axle-Smoke-Test-Doctor-Probe';
	public const NS       = 'axle-smoke-test/v1/doctor';
	public const PREFIX   = 'axle_smoke_test_doctor_probe_';
	public const OUT      = 'axle_smoke_test_doctor_probe_out_';
	private const MODES   = array( 'run', 'read', 'timing', 'ping' );
	private const SECONDS = 60;

	/**
	 * When the plugin booted in this request, for the timing probe.
	 *
	 * @var float
	 */
	public static float $booted = 0.0;

	/**
	 * What the token of this request allows.
	 *
	 * @var array|null
	 */
	private ?array $grant = null;

	/**
	 * Whether this request is a front-end query probe.
	 *
	 * @var bool
	 */
	private static bool $capturing = false;

	/**
	 * Whether this request is a front-end timing probe.
	 *
	 * @var bool
	 */
	private static bool $timed = false;

	/**
	 * Adds the REST route.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers /axle-smoke-test/v1/doctor/probe.
	 */
	public function routes(): void {
		register_rest_route(
			self::NS,
			'/probe',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);
	}

	/**
	 * Lets the request in only with a valid token, and uses it up.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function authorize( $request ) {
		$token = (string) $request->get_header( 'x_axle_smoke_test_doctor_probe' );
		$grant = '' !== $token ? self::consume( $token, self::MODES ) : null;
		if ( ! $grant ) {
			return new WP_Error( 'rest_forbidden', __( 'This probe needs a valid token.', 'axle-smoke-test' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$this->grant = $grant;

		return true;
	}

	/**
	 * Answers the probe.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( $request ) {
		unset( $request );
		$grant = $this->grant ?? array(
			'mode' => '',
			'args' => array(),
		);
		$args  = (array) $grant['args'];

		switch ( $grant['mode'] ) {
			case 'run':
				$plugin = Plugin::instance();
				if ( ! $plugin ) {
					return new WP_Error( 'axle_smoke_test_doctor_not_ready', 'Not ready.', array( 'status' => 500 ) );
				}

				return new WP_REST_Response( $plugin->runner()->run_local( $args ) );
			case 'read':
				$key = (string) ( $args['key'] ?? '' );

				return new WP_REST_Response(
					array(
						'found'    => '' !== $key && 'ok' === wp_cache_get( $key, 'axle_smoke_test_doctor' ),
						'coverage' => Facts::observe_coverage(),
					)
				);
			case 'timing':
				$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::$booted;

				return new WP_REST_Response( array( 'ms' => round( max( 0, self::$booted - $start ) * 1000, 1 ) ) );
		}

		return new WP_REST_Response( array( 'ok' => true ) );
	}

	/**
	 * Creates a single-use token.
	 *
	 * @param string $mode run, read, timing, ping, queries or share.
	 * @param array  $args What the probe should do.
	 * @param int    $ttl  Seconds the token stays valid. Default 60.
	 * @return string The token, to send in the X-Axle-Smoke-Test-Doctor-Probe header.
	 */
	public static function issue( string $mode, array $args = array(), int $ttl = self::SECONDS ): string {
		$token = wp_generate_password( 40, false, false );
		// An option, not a transient: an object cache that forgets between requests would lose it.
		add_option(
			self::PREFIX . self::hash( $token ),
			array(
				'mode'    => $mode,
				'args'    => $args,
				'hash'    => self::hash( $token ),
				'expires' => time() + max( 1, $ttl ),
			),
			'',
			false
		);

		return $token;
	}

	/**
	 * Uses up a token. A token works once: the row is deleted, and only the
	 * request whose delete succeeds gets the grant, so two requests that send
	 * the same token at the same moment cannot both win.
	 *
	 * @param string          $token Token.
	 * @param string|string[] $modes Only when the token is for one of these modes.
	 * @return array|null mode, args. Null when the token is unknown, used or expired.
	 */
	public static function consume( string $token, $modes = null ): ?array {
		$hash  = self::hash( $token );
		$name  = self::PREFIX . $hash;
		$grant = get_option( $name );
		if ( ! is_array( $grant ) ) {
			return null;
		}
		// The row is found by the hash of the token, and the hash is compared again in constant time.
		if ( isset( $grant['hash'] ) && ! hash_equals( (string) $grant['hash'], $hash ) ) {
			return null;
		}
		if ( null !== $modes && ! in_array( (string) ( $grant['mode'] ?? '' ), (array) $modes, true ) ) {
			return null;
		}
		if ( ! delete_option( $name ) ) {
			return null;
		}
		if ( (int) ( $grant['expires'] ?? 0 ) < time() ) {
			return null;
		}

		return array(
			'mode' => (string) ( $grant['mode'] ?? '' ),
			'args' => (array) ( $grant['args'] ?? array() ),
		);
	}

	/**
	 * The stored name of a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function hash( string $token ): string {
		return substr( hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * Where loopback requests go: the home URL, unless filtered.
	 *
	 * @return string
	 */
	public static function base_url(): string {
		$home = untrailingslashit( home_url() );

		/**
		 * Filters the address the probe uses to call the site from the server,
		 * for servers that cannot reach their own public address, such as
		 * http://127.0.0.1 or a Docker service name.
		 *
		 * @param string $url Default: the home URL.
		 */
		$url = (string) apply_filters( 'axle_smoke_test_doctor_loopback_url', $home );

		return in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ? untrailingslashit( $url ) : $home;
	}

	/**
	 * A site URL, rewritten to go through the loopback address.
	 *
	 * @param string $url A URL on the site.
	 * @return string
	 */
	public static function loopback( string $url ): string {
		$home = untrailingslashit( home_url() );

		return 0 === strpos( $url, $home ) ? self::base_url() . substr( $url, strlen( $home ) ) : $url;
	}

	/**
	 * Whether a host is this machine or a private network address, where the
	 * probe may skip certificate checks. A public host keeps them on, so the
	 * token never travels over a connection that is not verified.
	 *
	 * @param string $host Host name or IP address.
	 * @return bool
	 */
	public static function is_local_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		if ( '' === $host || 'localhost' === $host || ( false === strpos( $host, '.' ) && false === strpos( $host, ':' ) ) ) {
			// A bare name such as a Docker service.
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		return '.localhost' === substr( $host, -10 ) || '.local' === substr( $host, -6 ) || '.test' === substr( $host, -5 );
	}

	/**
	 * Arguments for a loopback request.
	 *
	 * @param string $token   Probe token.
	 * @param int    $timeout Seconds.
	 * @param string $url     Where it goes, so Staging Guard's gate lets it through.
	 * @return array
	 */
	private static function request_args( string $token, int $timeout, string $url = '' ): array {
		$target = self::loopback( '' !== $url ? $url : home_url( '/' ) );

		return array(
			'timeout'     => $timeout,
			'redirection' => 0,
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter for loopback requests.
			'sslverify'   => apply_filters( 'https_local_ssl_verify', ! self::is_local_host( (string) wp_parse_url( $target, PHP_URL_HOST ) ) ),
			'headers'     => array(
				self::HEADER    => $token,
				'Cache-Control' => 'no-cache',
				'Content-Type'  => 'application/json',
			) + ( '' !== $url ? AxleUi::loopback_headers( $url ) : array() ),
		);
	}

	/**
	 * Asks the web server to do something and returns its answer.
	 *
	 * @param string $mode    run, read, timing or ping.
	 * @param array  $args    What to do.
	 * @param int    $timeout Seconds.
	 * @return array|WP_Error
	 */
	public static function call( string $mode, array $args = array(), int $timeout = 20 ) {
		$token    = self::issue( $mode, $args );
		$public   = add_query_arg( 'rest_route', '/' . self::NS . '/probe', home_url( '/' ) );
		$url      = self::loopback( $public );
		$response = wp_remote_post( $url, self::request_args( $token, $timeout, $public ) + array( 'body' => '{}' ) );

		if ( is_wp_error( $response ) ) {
			delete_option( self::PREFIX . self::hash( $token ) );
			$error = new WP_Error( 'axle_smoke_test_doctor_probe_failed', $response->get_error_message() );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 200 === $code && is_array( $body ) ) {
				return $body;
			}
			/* translators: %d: HTTP status. */
			$error = new WP_Error( 'axle_smoke_test_doctor_probe_failed', sprintf( __( 'The site answered the probe with HTTP %d.', 'axle-smoke-test' ), $code ) );
		}

		/**
		 * Fires when a loopback probe fails.
		 *
		 * @param WP_Error $error The error.
		 * @param string   $mode  What the probe was for.
		 * @param string   $url   Where it went.
		 */
		do_action( 'axle_smoke_test_doctor_probe_failed', $error, $mode, $url );

		return $error;
	}

	/**
	 * Loads a front-end page with query logging on and returns its queries.
	 *
	 * @param string $url Page URL.
	 * @return array|WP_Error status, digests.
	 */
	public static function page_queries( string $url ) {
		$token = self::issue( 'queries' );
		$out   = self::OUT . self::hash( $token );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A loopback to this site, which must wait for the whole page.
		$response = wp_remote_get( self::loopback( $url ), self::request_args( $token, 20, $url ) );
		$found    = get_option( $out );
		delete_option( $out );
		delete_option( self::PREFIX . self::hash( $token ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_array( $found ) ) {
			/* translators: %d: HTTP status. */
			return new WP_Error( 'axle_smoke_test_doctor_no_queries', sprintf( __( 'HTTP %d, no queries recorded', 'axle-smoke-test' ), (int) wp_remote_retrieve_response_code( $response ) ) );
		}

		return $found + array( 'status' => (int) wp_remote_retrieve_response_code( $response ) );
	}

	/**
	 * Turns on query logging when this request is a front-end query probe.
	 * Runs on plugins_loaded, before the page's own queries.
	 */
	public static function maybe_capture(): void {
		$token = isset( $_SERVER['HTTP_X_AXLE_SMOKE_TEST_DOCTOR_PROBE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_AXLE_SMOKE_TEST_DOCTOR_PROBE'] ) ) : '';
		$grant = '' !== $token ? self::consume( $token, array( 'queries', 'timed' ) ) : null;
		if ( ! $grant ) {
			return;
		}

		self::$capturing = true;
		if ( 'timed' === $grant['mode'] ) {
			self::start_timing( $token );

			return;
		}
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.WP.DiscouragedConstants.SAVEQUERIESDeclarationFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Only for this single, token-authenticated probe request.
		}
		// The probe calls the loopback address, which may not be the canonical one.
		remove_action( 'template_redirect', 'redirect_canonical' );
		add_filter( 'log_query_custom_data', array( self::class, 'tag_query' ), 10, 1 );
		$out = self::OUT . self::hash( $token );
		add_action(
			'shutdown',
			static function () use ( $out ) {
				self::save_queries( $out );
			},
			0
		);
	}

	/**
	 * Marks this request as a timing probe: no page cache, no canonical
	 * redirect, and the server time saved for the caller at shutdown.
	 *
	 * @param string $token The token this request carried (already used up).
	 */
	private static function start_timing( string $token ): void {
		self::$timed = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant page cache plugins read. Only on this single, token-authenticated probe request.
		}
		remove_action( 'template_redirect', 'redirect_canonical' );
		add_action( 'send_headers', 'nocache_headers' );
		$out = self::OUT . self::hash( $token );
		add_action(
			'shutdown',
			static function () use ( $out ) {
				$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::$booted;
				add_option(
					$out,
					array(
						'ms'      => round( max( 0, microtime( true ) - $start ) * 1000, 1 ),
						'status'  => (int) http_response_code(),
						'skipped' => defined( 'AXLE_SMOKE_TEST_DOCTOR_PROBE_SKIPPED' ) ? (string) constant( 'AXLE_SMOKE_TEST_DOCTOR_PROBE_SKIPPED' ) : '',
					),
					'',
					false
				);
			},
			0
		);
	}

	/**
	 * Whether this request is a timing probe.
	 *
	 * @return bool
	 */
	public static function timed(): bool {
		return self::$timed;
	}

	/**
	 * Loads one front-end page as a timing probe and returns how long the
	 * server took. The page is loaded as a visitor would: no cookies, with
	 * every page cache told to step aside.
	 *
	 * @param string $url     Page URL.
	 * @param string $without A plugin file (folder/file.php) to leave out of this one request. Needs the opt-in loader.
	 * @return array|WP_Error ms (server time), wall_ms, status, skipped (the plugin left out), cached.
	 */
	public static function time_page( string $url, string $without = '' ) {
		$token = self::issue( 'timed' );
		if ( '' !== $without ) {
			Timing\Loader::allow( $token, $without );
		}
		$out    = self::OUT . self::hash( $token );
		$target = add_query_arg( 'axle_rd_nc', wp_generate_password( 8, false, false ), $url );
		$args   = self::request_args( $token, 30, $url );

		$args['headers']['Pragma'] = 'no-cache';
		unset( $args['headers']['Content-Type'] );

		$start = microtime( true );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A loopback to this site, which must wait for the whole page.
		$response = wp_remote_get( self::loopback( $target ), $args );
		$wall     = ( microtime( true ) - $start ) * 1000;
		$found    = get_option( $out );
		delete_option( $out );
		delete_option( self::PREFIX . self::hash( $token ) );
		Timing\Loader::forget( $token );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_array( $found ) ) {
			/* translators: %d: HTTP status. */
			return new WP_Error( 'axle_smoke_test_doctor_no_timing', sprintf( __( 'HTTP %d, no timing recorded', 'axle-smoke-test' ), (int) wp_remote_retrieve_response_code( $response ) ) );
		}

		$raw     = wp_remote_retrieve_headers( $response );
		$headers = PageCache\Analyzer::normalise( is_array( $raw ) ? $raw : $raw->getAll() );

		return array(
			'ms'      => (float) $found['ms'],
			'wall_ms' => round( $wall, 1 ),
			'status'  => (int) $found['status'],
			'skipped' => (string) $found['skipped'],
			'cached'  => PageCache\Analyzer::HIT === PageCache\Analyzer::answer( $headers )['state'],
		);
	}

	/**
	 * Whether this request is a query probe.
	 *
	 * @return bool
	 */
	public static function capturing(): bool {
		return self::$capturing;
	}

	/**
	 * Adds the component that sent each query: a plugin, theme, must-use plugin or core.
	 *
	 * @param array $data Custom query data.
	 * @return array
	 */
	public static function tag_query( $data ): array {
		$data = (array) $data;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only on the probe request, to name the component that sent each query.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$component = self::component( (string) ( $frame['file'] ?? '' ) );
			if ( '' !== $component ) {
				$data['axle_smoke_test_doctor_component'] = $component;
				return $data;
			}
		}
		$data['axle_smoke_test_doctor_component'] = 'core';

		return $data;
	}

	/**
	 * Names the component a file belongs to.
	 *
	 * @param string $file File path.
	 * @return string plugin:slug, theme:slug, mu-plugin:file, or empty for core and this plugin.
	 */
	public static function component( string $file ): string {
		$file = wp_normalize_path( $file );
		$self = wp_normalize_path( dirname( PLUGIN_FILE ) ) . '/';
		if ( '' === $file || 0 === strpos( $file, $self ) ) {
			return '';
		}
		$roots = array(
			'plugin'    => wp_normalize_path( WP_PLUGIN_DIR ) . '/',
			'mu-plugin' => wp_normalize_path( WPMU_PLUGIN_DIR ) . '/',
			'theme'     => wp_normalize_path( get_theme_root() ) . '/',
		);
		foreach ( $roots as $type => $root ) {
			if ( 0 === strpos( $file, $root ) ) {
				$parts = explode( '/', substr( $file, strlen( $root ) ) );

				return $type . ':' . $parts[0];
			}
		}

		return '';
	}

	/**
	 * Strips literals from a query, so queries with the same shape group
	 * together and no values are stored.
	 *
	 * @param string $sql Query.
	 * @return string
	 */
	public static function digest( string $sql ): string {
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/s", '?', $sql );
		$sql = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/s', '?', $sql );
		$sql = (string) preg_replace( '/(?<![\w.])-?\d+(?:\.\d+)?\b/', '?', $sql );
		$sql = (string) preg_replace( '/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '(?, ...)', $sql );
		$sql = (string) preg_replace( '/\s+/', ' ', trim( $sql ) );

		return substr( $sql, 0, 400 );
	}

	/**
	 * Groups logged queries by digest.
	 *
	 * @param array $queries wpdb::$queries rows: sql, seconds, callers, start, custom data.
	 * @return array[] sql, calls, total_ms, max_ms, component; slowest total first.
	 */
	public static function group( array $queries ): array {
		$groups = array();
		foreach ( $queries as $query ) {
			if ( ! is_array( $query ) || ! isset( $query[0], $query[1] ) ) {
				continue;
			}
			$sql = self::digest( (string) $query[0] );
			$ms  = (float) $query[1] * 1000;
			if ( ! isset( $groups[ $sql ] ) ) {
				$groups[ $sql ] = array(
					'sql'       => $sql,
					'calls'     => 0,
					'total_ms'  => 0.0,
					'max_ms'    => 0.0,
					'component' => (string) ( $query[4]['axle_smoke_test_doctor_component'] ?? 'core' ),
				);
			}
			++$groups[ $sql ]['calls'];
			$groups[ $sql ]['total_ms'] += $ms;
			$groups[ $sql ]['max_ms']    = max( $groups[ $sql ]['max_ms'], $ms );
		}

		usort(
			$groups,
			static function ( $a, $b ) {
				return $b['total_ms'] <=> $a['total_ms'];
			}
		);

		return array_map(
			static function ( $group ) {
				$group['total_ms'] = round( $group['total_ms'], 2 );
				$group['max_ms']   = round( $group['max_ms'], 2 );
				return $group;
			},
			$groups
		);
	}

	/**
	 * Saves this page's grouped queries for the caller.
	 *
	 * @param string $out Option name.
	 */
	private static function save_queries( string $out ): void {
		global $wpdb;
		$queries = isset( $wpdb->queries ) && is_array( $wpdb->queries ) ? $wpdb->queries : array();
		$total   = 0.0;
		foreach ( $queries as $query ) {
			$total += (float) ( $query[1] ?? 0 );
		}
		add_option(
			$out,
			array(
				'count'    => count( $queries ),
				'total_ms' => round( $total * 1000, 2 ),
				'digests'  => array_slice( self::group( $queries ), 0, 50 ),
			),
			'',
			false
		);
	}

	/**
	 * Deletes expired tokens and leftover probe output.
	 *
	 * @return int Rows deleted.
	 */
	public static function purge(): int {
		global $wpdb;
		$deleted = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Housekeeping of probe tokens, once a day.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500", $wpdb->esc_like( 'axle_smoke_test_doctor_probe_' ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$value = get_option( (string) $name );
			if ( ! is_array( $value ) || ! isset( $value['expires'] ) || (int) $value['expires'] < time() ) {
				$deleted += delete_option( (string) $name ) ? 1 : 0;
			}
		}

		return $deleted;
	}
}

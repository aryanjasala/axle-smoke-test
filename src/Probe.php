<?php
/**
 * One-time loopback requests that make this site report on itself.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * A probe is a request to this site's front page that carries a one-time
 * token in a header. Late in that request, when every plugin has loaded, the
 * plugin answers with JSON instead of the page. Without a valid token the
 * request is not touched. The token lives two minutes and is used once.
 */
final class Probe {

	/**
	 * The transient that holds a request token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function token_key( string $token ): string {
		return 'axle_smoke_test_probe_' . substr( hash( 'sha256', $token ), 0, 32 );
	}

	/**
	 * Answers with the callback's array when the request carries a valid token in the header.
	 *
	 * @param string   $header   Header name.
	 * @param callable $callback Returns the array to send.
	 */
	public static function serve( string $header, callable $callback ): void {
		$name  = 'HTTP_' . strtoupper( str_replace( '-', '_', $header ) );
		$token = isset( $_SERVER[ $name ] ) ? (string) wp_unslash( $_SERVER[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only [a-f0-9] is accepted, below.
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) || ! get_transient( self::token_key( $token ) ) ) {
			return;
		}
		delete_transient( self::token_key( $token ) );

		nocache_headers();
		wp_send_json( (array) call_user_func( $callback ) );
	}

	/**
	 * Asks this site for a probe's answer.
	 *
	 * @param Settings $settings Settings, for the staging password.
	 * @param string   $header   Header name the probe listens for.
	 * @param string   $key      Name for the request args filter.
	 * @return array|\WP_Error The decoded answer. The error carries the HTTP status in its data.
	 */
	public static function fetch( Settings $settings, string $header, string $key ) {
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::token_key( $token ), 1, 2 * MINUTE_IN_SECONDS );

		$headers   = array( $header => $token );
		$auth_user = (string) $settings->get( 'auth_user' );
		if ( '' !== $auth_user ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth header.
			$headers['Authorization'] = 'Basic ' . base64_encode( $auth_user . ':' . $settings->secret( 'auth_pass' ) );
		}
		$url  = add_query_arg( 'axle_smoke_nocache', (string) time() . wp_rand( 100, 999 ), home_url( '/' ) );
		$args = array(
			'timeout'     => 30, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- A loopback to this site, in the background.
			'redirection' => 0,
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
			'user-agent'  => 'Axle Smoke Test/' . VERSION . '; ' . home_url( '/' ),
			'headers'     => array_merge( $headers, Checker::gate_headers( $url ), array( 'Cache-Control' => 'no-cache' ) ),
		);
		/** This filter is documented in src/Checker.php */
		$filtered = apply_filters( 'axle_smoke_test_request_args', $args, array( 'key' => $key ) );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A loopback to this site.
		$response = wp_remote_get( $url, is_array( $filtered ) ? $filtered : $args );
		delete_transient( self::token_key( $token ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $data ) ) {
			return new \WP_Error( 'axle_smoke_test_probe', __( 'The site did not answer the check. A page cache or a firewall may be in the way.', 'axle-smoke-test' ), array( 'status' => $status ) );
		}

		return $data;
	}
}

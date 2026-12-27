<?php
/**
 * Exact settings to apply for a failing check, per host and per way of changing them.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a result into structured fix data: the directives to change, the new
 * and the old value of each, a snippet for every place that can hold them (the
 * PHP configuration, .user.ini, .htaccess, Nginx or a host panel), the rollback,
 * and a check that the value really changed.
 *
 * Hosts that do not let a site change PHP settings get the words to send to
 * support instead of a snippet that would do nothing.
 */
final class Snippets {

	private const PERDIR = 6;
	private const SYSTEM = 4;

	/**
	 * The checks that can be fixed by a PHP setting.
	 *
	 * @return string[]
	 */
	public static function checks(): array {
		return array( 'opcache_enabled', 'opcache_memory', 'opcache_strings', 'opcache_keys', 'php_memory', 'php_execution_time', 'php_input_vars', 'php_uploads', 'php_display_errors' );
	}

	/**
	 * The settings to change for a result.
	 *
	 * @param string $check   Check ID.
	 * @param array  $result  The result, as an array.
	 * @param array  $current Current ini values, key => value. Default: read from PHP.
	 * @return array<string, string> Directive => new value. Empty when no setting fixes the check.
	 */
	public static function directives( string $check, array $result, array $current = array() ): array {
		$now  = static function ( string $key ) use ( $current ): string {
			return array_key_exists( $key, $current ) ? (string) $current[ $key ] : (string) ini_get( $key );
		};
		$data = (array) ( $result['data'] ?? array() );

		switch ( $check ) {
			case 'opcache_enabled':
				$out = array( 'opcache.enable' => '1' );
				break;
			case 'opcache_memory':
				$out = array( 'opcache.memory_consumption' => (string) min( 1024, max( 256, 2 * (int) $now( 'opcache.memory_consumption' ) ) ) );
				break;
			case 'opcache_strings':
				$out = array( 'opcache.interned_strings_buffer' => (string) min( 128, max( 16, 2 * (int) $now( 'opcache.interned_strings_buffer' ) ) ) );
				break;
			case 'opcache_keys':
				$out = ! empty( $data['suggested'] ) ? array( 'opcache.max_accelerated_files' => (string) (int) $data['suggested'] ) : array();
				break;
			case 'php_memory':
				$out = self::bytes( $now( 'memory_limit' ) ) < 256 * 1048576 ? array( 'memory_limit' => '256M' ) : array( 'memory_limit' => '512M' );
				break;
			case 'php_execution_time':
				$out = array( 'max_execution_time' => '60' );
				break;
			case 'php_input_vars':
				$out = ! empty( $data['suggested'] ) ? array( 'max_input_vars' => (string) (int) $data['suggested'] ) : array();
				break;
			case 'php_uploads':
				$upload = self::bytes( $now( 'upload_max_filesize' ) );
				$post   = self::bytes( $now( 'post_max_size' ) );
				$out    = $post > 0 && $post < $upload ? array( 'post_max_size' => self::megabytes( $upload ) ) : array();
				break;
			case 'php_display_errors':
				$out = array( 'display_errors' => '0' );
				break;
			default:
				$out = array();
		}

		/**
		 * Filters the settings Smoke Test suggests for a check.
		 *
		 * @param array  $out    Directive => new value.
		 * @param string $check  Check ID.
		 * @param array  $result The result.
		 */
		$filtered = (array) apply_filters( 'axle_smoke_test_doctor_snippet_directives', $out, $check, $result );

		return array_map( 'strval', array_filter( $filtered, 'is_scalar' ) );
	}

	/**
	 * The full plan for a result on a host.
	 *
	 * @param array $result The result.
	 * @param array $host   The host: id, label, type, server.
	 * @param array $env    Overrides for tests: current (ini values), access (ini key => PHP_INI_* level), sapi, hosts (data).
	 * @return array|null Null when no PHP setting fixes the check, or it is fine.
	 */
	public static function plan( array $result, array $host, array $env = array() ): ?array {
		$check = (string) ( $result['id'] ?? '' );
		if ( ! in_array( $check, self::checks(), true ) || Result::GOOD === ( $result['status'] ?? '' ) ) {
			return null;
		}

		$current    = (array) ( $env['current'] ?? array() );
		$directives = self::directives( $check, $result, $current );
		if ( ! $directives ) {
			return null;
		}

		$data   = isset( $env['data'] ) ? (array) $env['data'] : Fixes::read_json( 'snippets.json' );
		$id     = (string) ( $host['id'] ?? '' );
		$server = (string) ( $host['server'] ?? '' );
		$config = (array) ( $data['hosts'][ $id ] ?? array() );
		$policy = (string) ( $config['policy'] ?? ( 'managed' === ( $host['type'] ?? '' ) ? 'support' : ( 'panel' === ( $host['type'] ?? '' ) ? 'panel' : 'files' ) ) );
		$sapi   = (string) ( $env['sapi'] ?? PHP_SAPI );
		$access = (array) ( $env['access'] ?? self::access( array_keys( $directives ) ) );

		$rows = array();
		foreach ( $directives as $key => $value ) {
			$was    = array_key_exists( $key, $current ) ? (string) $current[ $key ] : (string) ini_get( $key );
			$rows[] = array(
				'key'      => $key,
				'value'    => $value,
				'was'      => $was,
				'level'    => (int) ( $access[ $key ] ?? self::SYSTEM ),
				'verified' => self::same( $key, $was, $value ),
			);
		}

		$plan = array(
			'check'      => $check,
			'host'       => $id,
			'policy'     => $policy,
			'directives' => $rows,
			'targets'    => array(),
			'note'       => (string) ( $config['note'] ?? '' ),
			'panel'      => (string) ( $config['panel'] ?? '' ),
			'restart'    => '',
		);

		if ( 'support' === $policy ) {
			return self::filtered( $plan, $result, $host );
		}

		$files = $config['files'] ?? true;
		if ( 'panel' === $policy && false === $files ) {
			return self::filtered( $plan, $result, $host );
		}

		$server_data     = (array) ( $data['servers'][ $server ] ?? $data['servers'][''] ?? array() );
		$plan['restart'] = (string) ( $config['restart'] ?? $server_data['restart'] ?? '' );
		$file            = (string) ( $config['file'] ?? $server_data['file'] ?? '' );

		$plan['targets'][] = self::target(
			'php_ini',
			__( 'PHP configuration', 'axle-smoke-test' ),
			$file,
			$rows,
			static function () {
				return true;
			},
			static function ( $row, $value ) {
				return $row['key'] . ' = ' . $value;
			} 
		);

		$can_user = ! in_array( $sapi, array( 'apache2handler', 'cli', 'cli-server' ), true );
		$perdir   = static function ( $row ) {
			return ( (int) $row['level'] & self::PERDIR ) === self::PERDIR || ( (int) $row['level'] & 1 ) === 1 || ( (int) $row['level'] & 2 ) === 2;
		};
		if ( $can_user ) {
			$plan['targets'][] = self::target(
				'user_ini',
				__( '.user.ini', 'axle-smoke-test' ),
				'.user.ini ' . __( 'next to wp-config.php, or in the folder with index.php', 'axle-smoke-test' ),
				$rows,
				$perdir,
				static function ( $row, $value ) {
					return $row['key'] . ' = ' . $value;
				} 
			);
		}
		if ( 'apache' === $server && 'apache2handler' === $sapi ) {
			$plan['targets'][] = self::target(
				'htaccess',
				'.htaccess',
				'.htaccess ' . __( 'in the WordPress folder', 'axle-smoke-test' ),
				$rows,
				$perdir,
				static function ( $row, $value ) {
					return 'php_value ' . $row['key'] . ' ' . $value;
				} 
			);
		}
		if ( 'nginx' === $server && $can_user ) {
			$plan['targets'][] = self::target(
				'nginx',
				'Nginx',
				__( 'the location block that passes .php files to PHP-FPM', 'axle-smoke-test' ),
				$rows,
				$perdir,
				static function ( $row, $value ) {
					return 'fastcgi_param PHP_VALUE "' . $row['key'] . '=' . $value . '";';
				} 
			);
		}

		$plan['targets'] = array_values(
			array_filter(
				$plan['targets'],
				static function ( $target ) {
					return '' !== $target['snippet'];
				}
			)
		);

		return self::filtered( $plan, $result, $host );
	}

	/**
	 * Applies the filter to a plan.
	 *
	 * @param array $plan   The plan.
	 * @param array $result The result.
	 * @param array $host   The host.
	 * @return array
	 */
	private static function filtered( array $plan, array $result, array $host ): array {
		/**
		 * Filters the structured fix for a check: directives, targets, rollback.
		 *
		 * @param array $plan   check, host, policy (support, panel, files), directives, targets, note, panel, restart.
		 * @param array $result The result.
		 * @param array $host   The host.
		 */
		return (array) apply_filters( 'axle_smoke_test_doctor_snippet_plan', $plan, $result, $host );
	}

	/**
	 * One place that can hold the settings: the lines to add and the lines to undo them.
	 *
	 * @param string   $id      Target ID.
	 * @param string   $label   Name.
	 * @param string   $file    Where it goes.
	 * @param array[]  $rows    Directive rows.
	 * @param callable $allowed Whether this place can hold a directive.
	 * @param callable $line    Builds one line from a row and a value.
	 * @return array{id: string, label: string, file: string, snippet: string, rollback: string, skipped: string[]}
	 */
	private static function target( string $id, string $label, string $file, array $rows, callable $allowed, callable $line ): array {
		$add     = array();
		$undo    = array();
		$skipped = array();
		foreach ( $rows as $row ) {
			if ( ! $allowed( $row ) ) {
				$skipped[] = (string) $row['key'];
				continue;
			}
			$add[]  = $line( $row, $row['value'] );
			$undo[] = '' !== (string) $row['was'] ? $line( $row, $row['was'] ) : '';
		}

		$removing = implode( "\n", $add );
		$rollback = $add ? sprintf(
			/* translators: %s: the lines that were added. */
			__( "Delete these lines again:\n%s", 'axle-smoke-test' ),
			$removing
		) : '';
		if ( $add && array_filter( $undo ) ) {
			$rollback .= "\n\n" . sprintf(
				/* translators: %s: lines with the earlier values. */
				__( "Or put the earlier values back:\n%s", 'axle-smoke-test' ),
				implode( "\n", array_filter( $undo ) )
			);
		}

		return array(
			'id'       => $id,
			'label'    => $label,
			'file'     => $file,
			'snippet'  => implode( "\n", $add ),
			'rollback' => $rollback,
			'skipped'  => $skipped,
		);
	}

	/**
	 * The level at which each setting can be changed.
	 *
	 * @param string[] $keys Setting names.
	 * @return array<string, int>
	 */
	public static function access( array $keys ): array {
		$all = function_exists( 'ini_get_all' ) ? @ini_get_all( null, true ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Can be disabled by the host.
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = is_array( $all ) && isset( $all[ $key ]['access'] ) ? (int) $all[ $key ]['access'] : self::SYSTEM;
		}

		return $out;
	}

	/**
	 * Reads each setting now and says whether it has the new value.
	 *
	 * @param array $plan A plan.
	 * @return array[] key, value (wanted), now, applied.
	 */
	public static function verify( array $plan ): array {
		$out = array();
		foreach ( (array) ( $plan['directives'] ?? array() ) as $row ) {
			$now   = (string) ini_get( (string) $row['key'] );
			$out[] = array(
				'key'     => (string) $row['key'],
				'value'   => (string) $row['value'],
				'now'     => $now,
				'applied' => self::same( (string) $row['key'], $now, (string) $row['value'] ),
			);
		}

		return $out;
	}

	/**
	 * Whether two ini values mean the same.
	 *
	 * @param string $key A setting.
	 * @param string $a   One value.
	 * @param string $b   Another.
	 * @return bool
	 */
	public static function same( string $key, string $a, string $b ): bool {
		if ( in_array( $key, array( 'display_errors', 'opcache.enable' ), true ) ) {
			$flag = static function ( string $value ): bool {
				return in_array( strtolower( trim( $value ) ), array( '1', 'on', 'true', 'yes', 'stdout', 'stderr' ), true );
			};

			return $flag( $a ) === $flag( $b );
		}
		if ( preg_match( '/^-?\d+[kmg]?$/i', trim( $a ) ) && preg_match( '/^-?\d+[kmg]?$/i', trim( $b ) ) ) {
			// opcache.memory_consumption is in MB, with no unit.
			$bytes = static function ( string $value ) use ( $key ): int {
				return 0 === strpos( $key, 'opcache.memory_consumption' ) && ctype_digit( trim( $value ) ) ? (int) $value * 1048576 : self::bytes( $value );
			};

			return $bytes( $a ) === $bytes( $b );
		}

		return trim( $a ) === trim( $b );
	}

	/**
	 * An ini size in bytes.
	 *
	 * @param string $value Such as 256M or 2G.
	 * @return int
	 */
	public static function bytes( string $value ): int {
		$value = trim( $value );
		$last  = strtolower( substr( $value, -1 ) );
		$n     = (int) $value;
		switch ( $last ) {
			case 'g':
				$n *= 1024;
				// Fall through.
			case 'm':
				$n *= 1024;
				// Fall through.
			case 'k':
				$n *= 1024;
		}

		return $n;
	}

	/**
	 * Bytes as an ini value in whole megabytes, rounded up.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	private static function megabytes( int $bytes ): string {
		return (int) ceil( $bytes / 1048576 ) . 'M';
	}
}

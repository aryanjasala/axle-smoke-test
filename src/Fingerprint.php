<?php
/**
 * A fingerprint of the site's code, to notice deploys.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * Collects what changes when code is deployed outside WordPress (git, rsync,
 * a CI pipeline): the version and main-file modification time of every
 * plugin and theme, each git checkout (HEAD, the branch file, packed-refs)
 * and composer.lock.
 */
final class Fingerprint {

	public const OPTION = 'axle_smoke_test_fingerprint';

	/**
	 * The parts of the fingerprint, by name.
	 *
	 * @return array<string, string>
	 */
	public static function parts(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$parts = array();
		wp_clean_plugins_cache( false );
		foreach ( get_plugins() as $file => $data ) {
			$path                       = WP_PLUGIN_DIR . '/' . $file;
			$parts[ 'plugin:' . $file ] = (string) ( $data['Version'] ?? '' ) . '@' . ( file_exists( $path ) ? (int) filemtime( $path ) : 0 );
		}
		$theme_dirs = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$theme_dirs[ $stylesheet ]       = $theme->get_stylesheet_directory();
			$path                            = $theme->get_stylesheet_directory() . '/style.css';
			$parts[ 'theme:' . $stylesheet ] = (string) $theme->get( 'Version' ) . '@' . ( file_exists( $path ) ? (int) filemtime( $path ) : 0 );
		}
		$heads = array( ABSPATH . '.git/HEAD', WP_CONTENT_DIR . '/.git/HEAD', WP_PLUGIN_DIR . '/.git/HEAD', WP_CONTENT_DIR . '/themes/.git/HEAD', dirname( ABSPATH ) . '/.git/HEAD' );
		foreach ( array_keys( $parts ) as $name ) {
			if ( 0 === strpos( $name, 'plugin:' ) && false !== strpos( $name, '/' ) ) {
				$heads[] = WP_PLUGIN_DIR . '/' . dirname( substr( $name, 7 ) ) . '/.git/HEAD';
			} elseif ( 0 === strpos( $name, 'theme:' ) ) {
				$heads[] = $theme_dirs[ substr( $name, 6 ) ] . '/.git/HEAD';
			}
		}
		foreach ( array_unique( $heads ) as $head ) {
			$parts = array_merge( $parts, self::git_parts( $head ) );
		}
		foreach ( array( ABSPATH . 'composer.lock', WP_CONTENT_DIR . '/composer.lock', dirname( ABSPATH ) . '/composer.lock' ) as $lock ) {
			if ( is_readable( $lock ) ) {
				$parts[ 'composer:' . $lock ] = (string) md5_file( $lock );
			}
		}
		$parts['core'] = (string) get_bloginfo( 'version' );

		/**
		 * Filters what makes up the code fingerprint the deploy check compares.
		 *
		 * @param array<string, string> $parts Name => value, e.g. "plugin:akismet/akismet.php" => "5.3@1714000000".
		 */
		$filtered = (array) apply_filters( 'axle_smoke_test_fingerprint_parts', $parts );

		return array_map( 'strval', $filtered );
	}

	/**
	 * What a git checkout looks like now: HEAD and the commit it points at.
	 * A fast-forward pull leaves .git/HEAD alone (it names a branch) and moves
	 * the branch file, or packed-refs after a gc, so those count too.
	 *
	 * @param string $head Path of a .git/HEAD file.
	 * @return array<string, string>
	 */
	public static function git_parts( string $head ): array {
		if ( ! is_readable( $head ) ) {
			return array();
		}
		$parts   = array();
		$lines   = file( $head, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$content = trim( $lines ? (string) $lines[0] : '' );
		$stamp   = static function ( string $path ): string {
			return (string) md5_file( $path ) . '@' . (int) filemtime( $path );
		};

		$parts[ 'git:' . $head ] = $stamp( $head );
		$dir                     = dirname( $head );
		if ( 0 === strpos( $content, 'ref: ' ) ) {
			$ref = substr( $content, 5 );
			if ( false === strpos( $ref, '..' ) ) {
				$file = $dir . '/' . $ref;
				if ( is_readable( $file ) ) {
					$parts[ 'git-ref:' . $file ] = $stamp( $file );
				}
			}
		}
		if ( is_readable( $dir . '/packed-refs' ) ) {
			$parts[ 'git-packed:' . $dir ] = $stamp( $dir . '/packed-refs' );
		}

		return $parts;
	}

	/**
	 * The names of parts that differ between two fingerprints.
	 *
	 * @param array $before Old parts.
	 * @param array $after  New parts.
	 * @return string[]
	 */
	public static function diff( array $before, array $after ): array {
		$changed = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $name ) {
			if ( ( $before[ $name ] ?? null ) !== ( $after[ $name ] ?? null ) ) {
				$changed[] = (string) $name;
			}
		}
		sort( $changed );

		return $changed;
	}

	/**
	 * The stored fingerprint.
	 *
	 * @return array<string, string>
	 */
	public static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Saves a fingerprint.
	 *
	 * @param array $parts Parts.
	 */
	public static function save( array $parts ): void {
		update_option( self::OPTION, $parts, false );
	}

	/**
	 * Changed items for a run's context, from the changed part names.
	 *
	 * @param array    $before  Old parts.
	 * @param array    $after   New parts.
	 * @param string[] $changed Changed part names.
	 * @return array[]
	 */
	public static function items( array $before, array $after, array $changed ): array {
		$items = array();
		foreach ( $changed as $name ) {
			list( $type, $id ) = array_pad( explode( ':', $name, 2 ), 2, '' );
			$from              = (string) strtok( (string) ( $before[ $name ] ?? '' ), '@' );
			$to                = (string) strtok( (string) ( $after[ $name ] ?? '' ), '@' );
			$label             = $id;
			if ( 'plugin' === $type ) {
				$plugins = get_plugins();
				$label   = (string) ( $plugins[ $id ]['Name'] ?? $id );
			} elseif ( 'theme' === $type ) {
				$theme = wp_get_theme( $id );
				$label = $theme->exists() ? (string) $theme->get( 'Name' ) : $id;
			} elseif ( 'core' === $type || 'core' === $name ) {
				$type  = 'core';
				$label = 'WordPress';
				$from  = (string) ( $before['core'] ?? '' );
				$to    = (string) ( $after['core'] ?? '' );
			} else {
				$label = 0 === strpos( $type, 'git' ) ? __( 'Git checkout', 'axle-smoke-test' ) : __( 'Composer packages', 'axle-smoke-test' );
				$from  = '';
				$to    = '';
			}
			$items[] = array(
				'type' => $type,
				'id'   => $id,
				'name' => $label,
				'from' => $from,
				'to'   => $to,
			);
		}

		return $items;
	}
}

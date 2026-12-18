<?php
/**
 * File access for backups, thumbnails and the early must-use plugin.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the WordPress filesystem API and closes the plugin's folders to the web.
 */
final class Storage {

	public const KEY_OPTION = 'axle_smoke_test_store_key';

	/**
	 * The filesystem, when WordPress can write files directly.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	public static function fs(): ?\WP_Filesystem_Base {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem instanceof \WP_Filesystem_Base ) {
			if ( 'direct' !== get_filesystem_method() ) {
				return null;
			}
			WP_Filesystem();
		}

		return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * Adds an empty index.php and deny rules for Apache and IIS to a folder.
	 * Nginx ignores both: docs/REFERENCE.md has the location block.
	 *
	 * @param string $dir Folder.
	 */
	public static function protect( string $dir ): void {
		$fs = self::fs();
		if ( ! $fs ) {
			return;
		}

		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Axle Smoke Test: nothing in this folder is public.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
		);
		foreach ( $files as $name => $contents ) {
			$path = trailingslashit( $dir ) . $name;
			if ( ! $fs->exists( $path ) ) {
				$fs->put_contents( $path, $contents, FS_CHMOD_FILE );
			}
		}
	}

	/**
	 * The random part of the folder names. A server that ignores .htaccess
	 * (nginx) serves a guessed file URL, so the folder name is not guessable.
	 *
	 * @return string
	 */
	public static function key(): string {
		$key = get_option( self::KEY_OPTION, '' );
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z0-9]{32}$/', $key ) ) {
			$key = wp_generate_password( 32, false );
			update_option( self::KEY_OPTION, $key, false );
		}

		return $key;
	}

	/**
	 * The thumbnails folder in uploads.
	 *
	 * @return string
	 */
	public static function thumbs_dir(): string {
		$uploads = wp_get_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'axle-smoke-test-' . self::key();
	}

	/**
	 * The folder older versions used, still read for thumbnails saved there.
	 *
	 * @return string
	 */
	public static function legacy_thumbs_dir(): string {
		$uploads = wp_get_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'axle-smoke-test';
	}

	/**
	 * The path of a saved thumbnail, in the new folder or the old one.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function thumb_path( string $name ): string {
		$name = basename( $name );
		$path = self::thumbs_dir() . '/' . $name;

		return is_file( $path ) || ! is_file( self::legacy_thumbs_dir() . '/' . $name ) ? $path : self::legacy_thumbs_dir() . '/' . $name;
	}

	/**
	 * Deletes a folder and everything in it.
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	public static function delete_dir( string $dir ): bool {
		$fs = self::fs();
		return $fs && $fs->exists( $dir ) ? (bool) $fs->delete( $dir, true ) : false;
	}
}

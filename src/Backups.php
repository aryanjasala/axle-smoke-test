<?php
/**
 * Zips each plugin and theme before it is updated.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * Before a plugin or theme update replaces the files, zips the current
 * folder to a folder with a random name in the uploads folder, which is closed to the web.
 * Keeps the last two per item, for 14 days, and skips folders over 100 MB.
 */
class Backups implements Service {

	public const OPTION = 'axle_smoke_test_backups';

	/**
	 * Why a backup was not made during this request, by "type:item".
	 *
	 * @var array<string, string>
	 */
	private static array $failures = array();

	/**
	 * Hooks into updates.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_install', array( $this, 'before_update' ), 10, 2 );
	}

	/**
	 * The backups folder, in uploads like everything else the plugin writes.
	 *
	 * @return string
	 */
	public static function dir(): string {
		return Storage::thumbs_dir() . '/backups';
	}

	/**
	 * The folders older versions used, still read for backups made there.
	 *
	 * @return string[]
	 */
	public static function legacy_dirs(): array {
		return array(
			WP_CONTENT_DIR . '/axle-smoke-test-' . Storage::key() . '/backups',
			WP_CONTENT_DIR . '/axle-smoke-test/backups',
		);
	}

	/**
	 * Zips a plugin or theme about to be updated. Never stops the update.
	 *
	 * @param mixed $response   Passed through.
	 * @param array $hook_extra plugin or theme.
	 * @return mixed
	 */
	public function before_update( $response, $hook_extra ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$hook_extra = (array) $hook_extra;
		if ( ! empty( $hook_extra['plugin'] ) ) {
			$file = (string) $hook_extra['plugin'];
			$this->attempt( 'plugin', $file, Triggers::plugin_version( $file ) );
		} elseif ( ! empty( $hook_extra['theme'] ) ) {
			$theme = wp_get_theme( (string) $hook_extra['theme'] );
			if ( $theme->exists() ) {
				$this->attempt( 'theme', (string) $hook_extra['theme'], (string) $theme->get( 'Version' ) );
			}
		}

		return $response;
	}

	/**
	 * Makes a backup and remembers why when it could not be made, so the run
	 * of this update can say so. The update goes ahead either way.
	 *
	 * @param string $type    plugin or theme.
	 * @param string $item    Plugin file or theme folder.
	 * @param string $version Its version now.
	 */
	private function attempt( string $type, string $item, string $version ): void {
		$made = $this->create( $type, $item, $version );
		if ( ! is_wp_error( $made ) ) {
			return;
		}
		self::$failures[ $type . ':' . $item ] = $made->get_error_message();

		/**
		 * Fires when no backup was made before an update. The update still goes ahead.
		 *
		 * @param string    $type    plugin or theme.
		 * @param string    $item    Plugin file or theme folder.
		 * @param \WP_Error $error   Why.
		 */
		do_action( 'axle_smoke_test_backup_failed', $type, $item, $made );
	}

	/**
	 * Forgets the failures remembered in this request.
	 */
	public static function reset_failures(): void {
		self::$failures = array();
	}

	/**
	 * Adds the reason no backup was made, when that is so, to a run item.
	 *
	 * @param array $item Run item with type and id.
	 * @return array
	 */
	public static function with_failure( array $item ): array {
		$key = (string) ( $item['type'] ?? '' ) . ':' . (string) ( $item['id'] ?? '' );
		if ( isset( self::$failures[ $key ] ) ) {
			$item['backup_error'] = self::$failures[ $key ];
		}

		return $item;
	}

	/**
	 * The folder (or single file) a plugin or theme lives in.
	 *
	 * @param string $type plugin or theme.
	 * @param string $item Plugin file or theme folder.
	 * @return string
	 */
	public static function source_path( string $type, string $item ): string {
		if ( 'theme' === $type ) {
			$theme = wp_get_theme( $item );
			return $theme->exists() ? $theme->get_stylesheet_directory() : '';
		}
		$dir = dirname( $item );

		return '.' === $dir ? WP_PLUGIN_DIR . '/' . $item : WP_PLUGIN_DIR . '/' . $dir;
	}

	/**
	 * Zips a plugin or theme.
	 *
	 * @param string $type    plugin or theme.
	 * @param string $item    Plugin file or theme folder.
	 * @param string $version Its version now.
	 * @param bool   $track   Add it to the index, prune and count it. False for a temporary copy the caller deletes.
	 * @return array|\WP_Error The backup entry.
	 */
	public function create( string $type, string $item, string $version, bool $track = true ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'axle_smoke_test_no_zip', __( 'PHP has no ZipArchive, so no backup was made.', 'axle-smoke-test' ) );
		}

		$source = self::source_path( $type, $item );
		if ( '' === $source || ! file_exists( $source ) ) {
			return new \WP_Error( 'axle_smoke_test_no_source', __( 'The files to back up were not found.', 'axle-smoke-test' ) );
		}

		$started = microtime( true );
		$files   = self::files( $source );
		/**
		 * Filters the most files a plugin or theme may have to be backed up before an update.
		 * Zipping more than this inside the update request risks running out of time.
		 *
		 * @param int    $count Default 5000.
		 * @param string $type  plugin or theme.
		 * @param string $item  Plugin file or theme folder.
		 */
		$max_files = Settings::filtered_int( 'backup_max_files', 5000, 1, PHP_INT_MAX, $type, $item );
		if ( count( $files ) > $max_files ) {
			return new \WP_Error( 'axle_smoke_test_too_many_files', __( 'Too many files to back up during the update.', 'axle-smoke-test' ) );
		}
		$size = 0;
		foreach ( $files as $file ) {
			$size += (int) filesize( $file );
		}
		/**
		 * Filters the largest plugin or theme that is backed up before an update, in bytes.
		 *
		 * @param int    $bytes Default 100 MB.
		 * @param string $type  plugin or theme.
		 * @param string $item  Plugin file or theme folder.
		 */
		$max = Settings::filtered_int( 'backup_max_bytes', 100 * MB_IN_BYTES, 0, PHP_INT_MAX, $type, $item );
		if ( $size > $max ) {
			return new \WP_Error( 'axle_smoke_test_too_big', __( 'Too big to back up.', 'axle-smoke-test' ) );
		}

		if ( ! self::prepare_dir() ) {
			return new \WP_Error( 'axle_smoke_test_not_writable', __( 'The backups folder is not writable.', 'axle-smoke-test' ) );
		}

		// A zip is about as large as the folder. Without room for it, the zip would fill the disk and break the update that follows.
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( self::dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may block the function.
		if ( false !== $free && $free < $size * 2 + 50 * MB_IN_BYTES ) {
			return new \WP_Error( 'axle_smoke_test_no_space', __( 'There is not enough free disk space for a backup.', 'axle-smoke-test' ) );
		}

		$slug = sanitize_file_name( 'plugin' === $type ? (string) strtok( $item, '/' ) : $item );
		$slug = (string) preg_replace( '/\.php$/', '', $slug );
		$name = $slug . '-' . sanitize_file_name( '' !== $version ? $version : 'unknown' ) . '-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 8, false ) . '.zip';
		$path = self::dir() . '/' . $name;

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return new \WP_Error( 'axle_smoke_test_zip_failed', __( 'The backup zip could not be created.', 'axle-smoke-test' ) );
		}
		$base = is_dir( $source ) ? dirname( $source ) : dirname( $source );
		/**
		 * Filters the seconds a backup may take before it is given up, so a slow disk never
		 * pushes the update past the PHP time limit.
		 *
		 * @param int    $seconds Default 20.
		 * @param string $type    plugin or theme.
		 * @param string $item    Plugin file or theme folder.
		 */
		$budget = Settings::filtered_int( 'backup_time_budget', 20, 1, 600, $type, $item );
		foreach ( $files as $file ) {
			if ( microtime( true ) - $started > $budget ) {
				$zip->close();
				wp_delete_file( $path );
				return new \WP_Error( 'axle_smoke_test_backup_timeout', __( 'The backup took too long, so it was skipped.', 'axle-smoke-test' ) );
			}
			$zip->addFile( $file, ltrim( substr( $file, strlen( $base ) ), '/' ) );
		}
		$zip->close();
		if ( ! file_exists( $path ) ) {
			return new \WP_Error( 'axle_smoke_test_zip_failed', __( 'The backup zip could not be created.', 'axle-smoke-test' ) );
		}

		$entry = array(
			'id'      => substr( md5( $name ), 0, 12 ),
			'type'    => $type,
			'item'    => $item,
			'version' => $version,
			'file'    => $name,
			'size'    => (int) filesize( $path ),
			'created' => time(),
		);

		if ( ! $track ) {
			return $entry;
		}

		$index   = self::all();
		$index[] = $entry;
		self::save( $index );
		$this->prune( $type, $item );
		self::enforce_total( (string) $entry['id'] );

		/**
		 * Fires after a plugin or theme was zipped before an update.
		 *
		 * @param array $entry id, type, item, version, file, size, created.
		 */
		do_action( 'axle_smoke_test_backup_created', $entry );

		return $entry;
	}

	/**
	 * Every backup, oldest first.
	 *
	 * @return array[]
	 */
	public static function all(): array {
		$index = get_option( self::OPTION, array() );
		return is_array( $index ) ? array_values( array_filter( $index, 'is_array' ) ) : array();
	}

	/**
	 * Saves the index.
	 *
	 * @param array[] $index Entries.
	 */
	private static function save( array $index ): void {
		update_option( self::OPTION, array_values( $index ), false );
	}

	/**
	 * The newest backup of an item, optionally of one version.
	 *
	 * @param string $type    plugin or theme.
	 * @param string $item    Plugin file or theme folder.
	 * @param string $version Version, or empty for any.
	 * @return array|null
	 */
	public static function find( string $type, string $item, string $version = '' ): ?array {
		$found = null;
		foreach ( self::all() as $entry ) {
			if ( $entry['type'] === $type && $entry['item'] === $item && ( '' === $version || (string) $entry['version'] === $version ) && file_exists( self::path( $entry ) ) ) {
				$found = $entry;
			}
		}

		return $found;
	}

	/**
	 * The full path of a backup.
	 *
	 * @param array $entry Backup entry.
	 * @return string
	 */
	public static function path( array $entry ): string {
		$name = basename( (string) $entry['file'] );
		$path = self::dir() . '/' . $name;
		if ( file_exists( $path ) ) {
			return $path;
		}
		foreach ( self::legacy_dirs() as $legacy ) {
			if ( file_exists( $legacy . '/' . $name ) ) {
				return $legacy . '/' . $name;
			}
		}

		return $path;
	}

	/**
	 * Keeps the newest backups of an item.
	 *
	 * @param string $type plugin or theme.
	 * @param string $item Plugin file or theme folder.
	 */
	private function prune( string $type, string $item ): void {
		/**
		 * Filters how many backups are kept per plugin or theme.
		 *
		 * @param int $keep Default 2.
		 */
		$keep  = Settings::filtered_int( 'backups_to_keep', 2, 1, 50 );
		$index = self::all();
		$mine  = array_keys(
			array_filter(
				$index,
				static function ( $entry ) use ( $type, $item ) {
					return $entry['type'] === $type && $entry['item'] === $item;
				}
			)
		);
		$drop  = array_slice( $mine, 0, max( 0, count( $mine ) - $keep ) );
		foreach ( $drop as $position ) {
			wp_delete_file( self::path( $index[ $position ] ) );
			unset( $index[ $position ] );
		}
		self::save( $index );
	}

	/**
	 * The most disk space all backups may use together.
	 *
	 * @return int Bytes.
	 */
	public static function total_max(): int {
		/**
		 * Filters the most disk space all backups may use together, in bytes. The oldest go first.
		 *
		 * @param int $bytes Default 500 MB. 0 keeps no backups at all.
		 */
		return Settings::filtered_int( 'backups_total_max_bytes', 500 * MB_IN_BYTES, 0, PHP_INT_MAX );
	}

	/**
	 * Deletes the oldest backups until the rest fit the total limit. The newest one stays.
	 *
	 * @param string $keep_id ID of the backup just made.
	 * @return int Backups deleted.
	 */
	public static function enforce_total( string $keep_id = '' ): int {
		$max     = self::total_max();
		$index   = self::all();
		$total   = 0;
		$deleted = 0;
		foreach ( $index as $entry ) {
			$total += (int) $entry['size'];
		}
		foreach ( $index as $position => $entry ) {
			if ( $total <= $max ) {
				break;
			}
			if ( (string) $entry['id'] === $keep_id ) {
				continue;
			}
			wp_delete_file( self::path( $entry ) );
			$total -= (int) $entry['size'];
			unset( $index[ $position ] );
			++$deleted;
		}
		if ( $deleted ) {
			self::save( $index );
		}

		return $deleted;
	}

	/**
	 * Deletes backups older than the age limit, or all of them.
	 *
	 * @param bool $all Delete every backup.
	 * @return int Backups deleted.
	 */
	public static function purge( bool $all = false ): int {
		$cutoff  = time() - 14 * DAY_IN_SECONDS;
		$kept    = array();
		$deleted = 0;
		foreach ( self::all() as $entry ) {
			if ( $all || (int) $entry['created'] < $cutoff || ! file_exists( self::path( $entry ) ) ) {
				wp_delete_file( self::path( $entry ) );
				++$deleted;
				continue;
			}
			$kept[] = $entry;
		}
		self::save( $kept );

		return $deleted;
	}

	/**
	 * Creates the folder with its deny rules.
	 *
	 * @return bool Whether it is writable.
	 */
	public static function prepare_dir(): bool {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		Storage::protect( dirname( $dir ) );
		Storage::protect( $dir );

		return wp_is_writable( $dir );
	}

	/**
	 * Every file under a folder (or the file itself).
	 *
	 * @param string $source Folder or file.
	 * @return string[]
	 */
	private static function files( string $source ): array {
		if ( is_file( $source ) ) {
			return array( $source );
		}

		$files    = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file instanceof \SplFileInfo && $file->isFile() ) {
				$files[] = $file->getPathname();
			}
		}

		return $files;
	}
}

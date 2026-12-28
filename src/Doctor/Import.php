<?php
/**
 * Copies the data of Axle Runtime Doctor.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

defined( 'ABSPATH' ) || exit;

/**
 * The server checks were a plugin of their own before. This copies what that
 * plugin stored under the new names. It only fills what is empty here, so
 * running it again never replaces newer data, and it changes nothing of the
 * old plugin's.
 *
 * Not copied: probe tokens, the timing lock and the "Undo" of a removed report,
 * which live for minutes, and one-page notices. "Confirm it" comes in switched
 * off, because it writes a must-use file and is a choice to make again.
 */
final class Import {

	private const OLD = 'axle_runtime_doctor_';
	private const NOW = 'axle_smoke_test_doctor_';

	/** Kept for the whole network. */
	private const OPTIONS = array( 'snapshots', 'report', 'samples', 'php_releases', 'notice', 'imports', 'updates', 'timings', 'confirmations', 'markers', 'cron_lag' );

	/** How many people one copy takes over. */
	private const PEOPLE = 500;

	/** What each person hid or dismissed. */
	private const USER_META = array( 'cache_state', 'compare_state', 'notice_dismissed' );

	/**
	 * Copies what is there.
	 *
	 * @param bool $overwrite Whether to replace what this plugin has already.
	 * @return string[] Names of what was copied, without a prefix.
	 */
	public static function run( bool $overwrite = false ): array {
		$copied = array();

		$old = Store::get( self::OLD . 'settings', null );
		if ( is_array( $old ) && ( $overwrite || ! Store::get( Settings::OPTION, array() ) ) ) {
			$old['confirm'] = false;
			( new Settings() )->save( $old );
			$copied[] = 'settings';
		}

		foreach ( self::OPTIONS as $name ) {
			$value = Store::get( self::OLD . $name, null );
			if ( null !== $value && ( $overwrite || null === Store::get( self::NOW . $name, null ) ) ) {
				Store::set( self::NOW . $name, $value );
				$copied[] = $name;
			}
		}

		if ( self::copy_page_cache( $overwrite ) ) {
			$copied[] = 'page_cache';
		}
		if ( self::copy_user_meta( $overwrite ) ) {
			$copied[] = 'user_meta';
		}

		if ( $copied ) {
			/**
			 * Fires after data of the Axle Runtime Doctor plugin was copied.
			 *
			 * @param string[] $copied What was copied: settings, snapshots, report, and so on.
			 */
			do_action( 'axle_smoke_test_doctor_imported', $copied );
		}

		return $copied;
	}

	/**
	 * What the copy could not take over, for the message after it.
	 *
	 * - confirm: "Confirm it" was on in the old plugin, also when its deactivation switched it off first, and comes in off.
	 * - queued: the old plugin had a page timing run queued. It is lost, the daily run times the pages anyway.
	 * - people: more people than one batch had hidden something on the old screen.
	 *
	 * @return string[] Names of what was left behind.
	 */
	public static function left_behind(): array {
		$left = array();

		// The old plugin switches it off as it is deactivated, so the module noted it just before.
		if ( self::old_confirm_on() || Module::confirm_was_on() ) {
			$left[] = 'confirm';
		}

		$switch = is_multisite() && ! is_main_site();
		if ( $switch ) {
			switch_to_blog( get_main_site_id() );
		}
		$cron = _get_cron_array();
		if ( $switch ) {
			restore_current_blog();
		}
		foreach ( (array) $cron as $events ) {
			if ( isset( ( (array) $events )[ self::OLD . 'timing_run' ] ) ) {
				$left[] = 'queued';
				break;
			}
		}

		foreach ( self::USER_META as $name ) {
			$more = get_users(
				array(
					'blog_id'  => 0,
					'meta_key' => self::OLD . $name, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once, to see whether the batch was enough.
					'fields'   => 'ID',
					'number'   => 1,
					'offset'   => self::PEOPLE,
				)
			);
			if ( $more ) {
				$left[] = 'people';
				break;
			}
		}

		return $left;
	}

	/**
	 * Whether "Confirm it" is on in the old plugin's settings right now.
	 *
	 * @return bool
	 */
	public static function old_confirm_on(): bool {
		$old = Store::get( self::OLD . 'settings', null );

		return is_array( $old ) && ! empty( $old['confirm'] );
	}

	/**
	 * The last page cache test, which the main site keeps.
	 *
	 * @param bool $overwrite Whether to replace what is here.
	 * @return bool Whether it was copied.
	 */
	private static function copy_page_cache( bool $overwrite ): bool {
		$switch = is_multisite() && ! is_main_site();
		if ( $switch ) {
			switch_to_blog( get_main_site_id() );
		}
		$value = get_option( self::OLD . 'page_cache', null );
		$copy  = null !== $value && ( $overwrite || null === get_option( self::NOW . 'page_cache', null ) );
		if ( $copy ) {
			update_option( self::NOW . 'page_cache', $value, false );
		}
		if ( $switch ) {
			restore_current_blog();
		}

		return $copy;
	}

	/**
	 * What each person hid or dismissed.
	 *
	 * @param bool $overwrite Whether to replace what is here.
	 * @return bool Whether something was copied.
	 */
	private static function copy_user_meta( bool $overwrite ): bool {
		$copied = false;
		foreach ( self::USER_META as $name ) {
			$users = get_users(
				array(
					'blog_id'  => 0,
					'meta_key' => self::OLD . $name, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once, for the few people who opened the old screen.
					'fields'   => 'ID',
					'number'   => self::PEOPLE,
				)
			);
			foreach ( $users as $user ) {
				$user = (int) $user;
				if ( $overwrite || '' === get_user_meta( $user, self::NOW . $name, true ) ) {
					update_user_meta( $user, self::NOW . $name, get_user_meta( $user, self::OLD . $name, true ) );
					$copied = true;
				}
			}
		}

		return $copied;
	}
}

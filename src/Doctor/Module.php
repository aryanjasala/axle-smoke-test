<?php
/**
 * The switch of the server checks, and what happens next to the old plugin.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

use AryanX\Axle\SmokeTest\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the server checks when they are on. When they are off nothing of
 * them loads: one option is read and that is all.
 *
 * The checks used to be a plugin of their own, Axle Runtime Doctor. While that
 * plugin is still active it does the job and this copy does not start. Once it
 * is deactivated, by hand or from the Plugins screen, its data is copied by
 * itself, one time, before the checks start here.
 *
 * On multisite the server is shared, so the switch is one network option.
 */
final class Module implements Service {

	/** On or off, when the old plugin's data was copied, and while that is not done, how often it was tried. */
	public const OPTION = 'axle_smoke_test_doctor';

	/** The old plugin's version constant, set as its main file loads. */
	private const OLD_CONSTANT = 'AryanX\Axle\RuntimeDoctor\VERSION';

	/** The old plugin's main file. */
	private const OLD_FILE = 'AryanX\Axle\RuntimeDoctor\PLUGIN_FILE';

	/**
	 * Starts the checks, unless they are off or the old plugin runs them.
	 */
	public function register(): void {
		add_action( 'admin_post_axle_smoke_test_doctor_switch', array( self::class, 'handle_switch' ) );

		$imported = isset( self::saved()['imported'] );
		if ( ! $imported ) {
			// "wp plugin uninstall --deactivate" deletes the old data in the same request.
			add_action( 'pre_uninstall_plugin', array( self::class, 'before_uninstall' ) );
		}
		if ( self::old_plugin_active() ) {
			// Its own deactivation hook, at priority 10, switches "Confirm it" off first.
			add_action( 'deactivate_' . self::old_file(), array( self::class, 'remember_confirm' ), 5 );

			return;
		}
		if ( ! $imported && ( self::old_plugin_listed() || ! self::import_once() ) ) {
			return;
		}
		if ( self::enabled() ) {
			Plugin::boot();
		}
	}

	/**
	 * Copies the old plugin's data the first time. A copy that was cut off is
	 * tried again after a minute, three times at most, so a fault in it cannot
	 * stop the site on every request. Until it is done the checks do not start:
	 * what they store would keep the old data out.
	 *
	 * @return bool Whether the checks may start.
	 */
	private static function import_once(): bool {
		$saved = self::saved();
		$tries = (int) ( $saved['tries'] ?? 0 );
		if ( $tries && time() - (int) ( $saved['started'] ?? 0 ) < MINUTE_IN_SECONDS ) {
			return false;
		}
		$result = array();
		if ( $tries < 3 ) {
			self::save(
				array(
					'tries'   => $tries + 1,
					'started' => time(),
				)
			);
			$result = self::result( Import::run() );
		}
		self::save( array_merge( array( 'imported' => time() ), $result ) );

		return true;
	}

	/**
	 * Notes that "Confirm it" is on in the old plugin, just before its
	 * deactivation hook switches it off, so the message after the copy can say so.
	 */
	public static function remember_confirm(): void {
		if ( Import::old_confirm_on() ) {
			self::save( array( 'confirm' => true ) );
		}
	}

	/**
	 * Whether "Confirm it" was on in the old plugin when it was deactivated.
	 *
	 * @return bool
	 */
	public static function confirm_was_on(): bool {
		return ! empty( self::saved()['confirm'] );
	}

	/**
	 * Copies the old plugin's data right before its uninstall deletes it.
	 *
	 * @param mixed $file The plugin that is being uninstalled, folder/file.php.
	 */
	public static function before_uninstall( $file ): void {
		if ( self::old_file() === $file ) {
			self::save( array_merge( array( 'imported' => time() ), self::result( Import::run() ) ) );
		}
	}

	/**
	 * What to tell the person about a copy that just ran, saved until it is
	 * shown once. Nothing to say when there was nothing to copy.
	 *
	 * @param string[] $copied What Import::run() copied.
	 * @return array Empty, or moved: the names that were copied and what was left behind.
	 */
	private static function result( array $copied ): array {
		$left = Import::left_behind();
		if ( ! $copied && ! $left ) {
			return array();
		}

		return array(
			'moved' => array(
				'copied' => array_values( $copied ),
				'left'   => $left,
			),
		);
	}

	/**
	 * What is saved.
	 *
	 * @return array on (bool), imported (time), tries and started, confirm (was "Confirm it" on in the old plugin when it was deactivated), and moved until it was shown, each once it is set.
	 */
	private static function saved(): array {
		$saved = is_multisite() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Saves a part of it. Loaded with the other options on a single site, so a
	 * page view costs no extra query.
	 *
	 * @param array $values on, imported, moved, or tries and started.
	 */
	private static function save( array $values ): void {
		$values = array_merge( self::saved(), $values );
		if ( isset( $values['imported'] ) ) {
			unset( $values['tries'], $values['started'], $values['confirm'] );
		}
		is_multisite() ? update_site_option( self::OPTION, $values ) : update_option( self::OPTION, $values, true );
	}

	/**
	 * Whether the server checks are on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$saved = self::saved();

		/**
		 * Filters whether the server checks are on.
		 *
		 * @param bool $on The switch in the settings. On by default.
		 */
		return (bool) apply_filters( 'axle_smoke_test_doctor_enabled', ! isset( $saved['on'] ) || $saved['on'] );
	}

	/**
	 * Whether Axle Runtime Doctor is active on this site.
	 *
	 * @return bool
	 */
	public static function old_plugin_active(): bool {
		return defined( self::OLD_CONSTANT );
	}

	/**
	 * Whether the old plugin is still on a list of active plugins: of this site,
	 * of the network or of the main site, which runs the schedule. It can be
	 * listed and not loaded while its files are being replaced by an update.
	 *
	 * @return bool
	 */
	private static function old_plugin_listed(): bool {
		$listed = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$listed = array_merge( $listed, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ), (array) get_blog_option( get_main_site_id(), 'active_plugins', array() ) );
		}

		return in_array( self::old_file(), $listed, true );
	}

	/**
	 * Whether this screen shows the shared server, not only one site of a network.
	 *
	 * @return bool
	 */
	public static function full(): bool {
		return ! is_multisite() || is_network_admin();
	}

	/**
	 * Whether the current user gets the Server tab.
	 *
	 * @return bool
	 */
	public static function visible(): bool {
		return self::enabled() && Settings::may_manage_server();
	}

	/**
	 * Turns the checks on or off. Off also stops the schedule and removes the
	 * "Confirm it" file. The reports stay, for when it is turned on again.
	 *
	 * @param bool $on Whether the checks are on.
	 */
	public static function set( bool $on ): void {
		if ( ! $on ) {
			self::stop();
		}
		self::save( array( 'on' => $on ) );

		/**
		 * Fires after the server checks were turned on or off.
		 *
		 * @param bool $on Whether they are on now.
		 */
		do_action( 'axle_smoke_test_doctor_switched', $on );
	}

	/**
	 * Stops the schedule and removes old probe tokens and the must-use file, when the checks are
	 * turned off or the plugin is deactivated.
	 */
	public static function stop(): void {
		$switch = is_multisite() && ! is_main_site();
		if ( $switch ) {
			switch_to_blog( get_main_site_id() );
		}
		Scheduler::unschedule();
		Probe::purge();
		if ( $switch ) {
			restore_current_blog();
		}
		Timing\Loader::on_deactivate();
	}

	/**
	 * The settings form's On or Off button.
	 */
	public static function handle_switch(): void {
		check_admin_referer( 'axle_smoke_test_doctor_switch' );
		if ( ! Settings::may_manage_server() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-smoke-test' ), '', array( 'response' => 403 ) );
		}
		$on = ! empty( $_POST['on'] );
		self::set( $on );

		wp_safe_redirect( Admin\Page::url( 'settings', array( 'ard-message' => $on ? 'on' : 'off' ) ) );
		exit;
	}

	/**
	 * The old plugin's file as WordPress names it, folder/file.php.
	 *
	 * @return string
	 */
	private static function old_file(): string {
		return defined( self::OLD_FILE ) ? plugin_basename( (string) constant( self::OLD_FILE ) ) : 'axle-runtime-doctor/axle-runtime-doctor.php';
	}

	/**
	 * The address of WordPress's own Deactivate action for the old plugin, for
	 * someone who may use it. Empty for everyone else.
	 *
	 * @return string
	 */
	private static function deactivate_url(): string {
		$file = self::old_file();
		if ( ! current_user_can( 'deactivate_plugin', $file ) ) {
			return '';
		}
		$network = false;
		if ( is_multisite() ) {
			$network = isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $file ] );
			if ( $network && ! current_user_can( 'manage_network_plugins' ) ) {
				return '';
			}
		}
		$path = 'plugins.php?action=deactivate&plugin=' . rawurlencode( $file );
		$url  = $network ? network_admin_url( $path ) : admin_url( $path );

		return wp_nonce_url( $url, 'deactivate-plugin_' . $file );
	}

	/**
	 * The Server tab: the checks, or why they are not here.
	 */
	public static function render(): void {
		if ( self::old_plugin_active() ) {
			self::render_conflict();
		} elseif ( Plugin::instance() ) {
			Plugin::instance()->page()->render();
		} else {
			echo '<div class="axle-empty"><p>' . esc_html__( 'The server checks have not started yet. Either the data of Axle Runtime Doctor is being copied, which takes a minute at most, or that plugin is still on the list of active plugins. On a network, deactivate it on the main site too.', 'axle-smoke-test' ) . '</p></div>';
		}
	}

	/**
	 * The server checks part of the Settings tab.
	 */
	public static function render_settings(): void {
		if ( self::enabled() && self::old_plugin_active() ) {
			self::render_conflict();
		}
		self::render_switch();
		if ( self::enabled() && Plugin::instance() ) {
			Plugin::instance()->page()->render_settings();
		}
	}

	/**
	 * The notice after a form of this class, and once, the result of the copy
	 * of the old plugin's data.
	 */
	public static function message(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$message  = isset( $_GET['ard-message'] ) ? sanitize_key( wp_unslash( $_GET['ard-message'] ) ) : '';
		$messages = array(
			'on'  => __( 'Server checks are on.', 'axle-smoke-test' ),
			'off' => __( 'Server checks are off. Earlier reports are kept.', 'axle-smoke-test' ),
		);
		if ( isset( $messages[ $message ] ) ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html( $messages[ $message ] ) . '</p></div>';
		}

		$moved = self::saved()['moved'] ?? null;
		if ( is_array( $moved ) && Settings::may_manage_server() ) {
			$text = __( 'Runtime Doctor is no longer active and its data is here. Its settings are under Settings > Server checks.', 'axle-smoke-test' );
			$left = self::left_text( (array) ( $moved['left'] ?? array() ) );
			echo '<div class="notice notice-' . ( '' === $left ? 'success' : 'warning' ) . ' ard-moved is-dismissible" role="status"><p>' . esc_html( $text ) . '</p>';
			if ( '' !== $left ) {
				echo '<p>' . esc_html( $left ) . '</p>';
			}
			echo '</div>';
			$saved = self::saved();
			unset( $saved['moved'] );
			is_multisite() ? update_site_option( self::OPTION, $saved ) : update_option( self::OPTION, $saved, true );
		}
	}

	/**
	 * Says what the copy left behind.
	 *
	 * @param array $left Names from Import::left_behind().
	 * @return string Empty when nothing was left.
	 */
	private static function left_text( array $left ): string {
		$parts = array();
		if ( in_array( 'confirm', $left, true ) ) {
			$parts[] = __( '"Confirm it" is off. Turn it on again if you use it.', 'axle-smoke-test' );
		}
		if ( in_array( 'queued', $left, true ) ) {
			$parts[] = __( 'A page timing run that was queued could not be moved. The daily run times the pages anyway.', 'axle-smoke-test' );
		}
		if ( in_array( 'people', $left, true ) ) {
			$parts[] = __( 'The hidden panels of some people could not be moved.', 'axle-smoke-test' );
		}

		return $parts ? __( 'Left behind:', 'axle-smoke-test' ) . ' ' . implode( ' ', $parts ) : '';
	}

	/**
	 * The card shown on the Server tab while the old plugin is active.
	 */
	public static function render_conflict(): void {
		echo '<section class="axle-card ard-conflict" aria-labelledby="ard-conflict-title">';
		echo '<h2 class="axle-card__title" id="ard-conflict-title">' . esc_html__( 'Axle Runtime Doctor runs these checks now', 'axle-smoke-test' ) . '</h2>';
		echo '<p>' . esc_html__( 'The server checks are part of Smoke Test now. Axle Runtime Doctor does the same checks and is still active, so Smoke Test leaves them to it.', 'axle-smoke-test' ) . '</p>';
		echo '<p>' . esc_html__( 'To move over, deactivate Runtime Doctor. Smoke Test then copies its settings, daily snapshots, page timings and saved reports by itself, on the next page you open. The old plugin keeps its own copy until you delete it.', 'axle-smoke-test' ) . '</p>';
		$url = self::deactivate_url();
		if ( '' !== $url ) {
			echo '<p class="axle-actions"><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Deactivate Runtime Doctor', 'axle-smoke-test' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'Ask someone who can manage plugins to do this.', 'axle-smoke-test' ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * The On or Off card at the top of the server checks settings.
	 */
	public static function render_switch(): void {
		$on = self::enabled();
		echo '<section class="axle-card ard-switch"><h2 class="axle-card__title">' . esc_html__( 'Server checks', 'axle-smoke-test' ) . '</h2>';
		echo '<p>' . esc_html__( 'Once a day, Smoke Test checks the PHP, cache, database and cron settings of the server, and times your key pages. After an update it times them again and says which update made a page slower.', 'axle-smoke-test' ) . '</p>';
		if ( ! $on ) {
			echo '<p>' . esc_html__( 'The checks are off: nothing is scheduled, measured or loaded for them. Earlier reports are kept.', 'axle-smoke-test' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-actions">';
		wp_nonce_field( 'axle_smoke_test_doctor_switch' );
		echo '<input type="hidden" name="action" value="axle_smoke_test_doctor_switch">';
		echo '<input type="hidden" name="on" value="' . ( $on ? '0' : '1' ) . '">';
		echo '<button type="submit" class="button' . ( $on ? '' : ' button-primary' ) . '">' . ( $on ? esc_html__( 'Turn server checks off', 'axle-smoke-test' ) : esc_html__( 'Turn server checks on', 'axle-smoke-test' ) ) . '</button>';
		echo '</form></section>';
	}
}

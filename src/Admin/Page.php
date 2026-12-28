<?php
/**
 * Tools > Smoke Test.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Admin;

use AryanX\Axle\SmokeTest\Backups;
use AryanX\Axle\SmokeTest\Capabilities;
use AryanX\Axle\SmokeTest\Coverage;
use AryanX\Axle\SmokeTest\Culprit;
use AryanX\Axle\SmokeTest\Doctor;
use AryanX\Axle\SmokeTest\Doctor\Module;
use AryanX\Axle\SmokeTest\Family;
use AryanX\Axle\SmokeTest\Presets;
use AryanX\Axle\SmokeTest\RoleUser;
use AryanX\Axle\SmokeTest\Rules;
use AryanX\Axle\SmokeTest\MuPlugin;
use AryanX\Axle\SmokeTest\Rollback;
use AryanX\Axle\SmokeTest\Runner;
use AryanX\Axle\SmokeTest\Service;
use AryanX\Axle\SmokeTest\Settings;
use AryanX\Axle\SmokeTest\Urls;
use AryanX\Axle\SmokeTest\Verdict;
use const AryanX\Axle\SmokeTest\PLUGIN_FILE;
use const AryanX\Axle\SmokeTest\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The screen: the latest run, every run, one run's results with rollback and
 * baseline buttons, and the settings. Every form posts to admin-post.php with
 * a nonce and a capability check.
 */
final class Page implements Service {

	public const SLUG = 'axle-smoke-test';

	private const ACTIONS = array( 'save_settings', 'add_url', 'remove_url', 'baseline', 'rollback', 'run', 'mu_plugin', 'dismiss', 'save_rules', 'accept_finding', 'add_suggestions', 'dismiss_steps', 'undo', 'coverage_scan', 'find_culprit', 'stop_culprit', 'accept_capabilities' );

	/** The user meta that hides the Get started card. */
	public const STEPS_META = 'axle_smoke_test_steps_dismissed';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The runner.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Rollbacks.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * The screen's hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * The search for the plugin that broke the site.
	 *
	 * @var Culprit
	 */
	private Culprit $culprit;

	/**
	 * Sets up the screen.
	 *
	 * @param Settings $settings Settings.
	 * @param Runner   $runner   The runner.
	 * @param Rollback $rollback Rollbacks.
	 * @param Culprit  $culprit  The search for the plugin that broke the site.
	 */
	public function __construct( Settings $settings, Runner $runner, Rollback $rollback, ?Culprit $culprit = null ) {
		$this->settings = $settings;
		$this->runner   = $runner;
		$this->rollback = $rollback;
		$this->culprit  = $culprit ?? new Culprit( $runner, $rollback );
	}

	/**
	 * Hooks the menu, assets and form handlers.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_axle_smoke_test_' . $action, array( $this, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * The screen URL.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'tools.php?page=' . self::SLUG ) );
	}

	/**
	 * Adds Tools > Smoke Test.
	 */
	public function menu(): void {
		$this->hook = (string) add_management_page(
			__( 'Smoke Test', 'axle-smoke-test' ),
			__( 'Smoke Test', 'axle-smoke-test' ),
			self::menu_capability(),
			self::SLUG,
			array( $this, 'render' )
		);
		if ( '' !== $this->hook ) {
			add_action( 'load-' . $this->hook, array( $this, 'help' ) );
		}
	}

	/**
	 * What opens the menu entry: the same rule that gives someone a tab.
	 * A person who may only manage the server checks keeps the page when the
	 * checks are off, because the Settings tab is where they turn them on.
	 *
	 * @return string
	 */
	private static function menu_capability(): string {
		if ( current_user_can( Settings::capability() ) ) {
			return Settings::capability();
		}

		return Module::visible() || ( Module::full() && Doctor\Settings::may_manage_server() ) ? Doctor\Settings::capability() : Settings::capability();
	}

	/**
	 * The Help tab: what the screen is for, and one short tab for each job it does.
	 */
	public function help(): void {
		$doctor = $this->doctor_shown() ? Doctor\Plugin::instance() : null;
		if ( $doctor ) {
			$doctor->page()->help( 'settings' === self::tab() );

			return;
		}
		AxleUi::help_tabs(
			array(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Smoke Test checks your key pages after every update, theme switch or deploy. It compares each page with how it looked when it last passed, and tells you what broke and which plugin or theme probably did it.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'Red means something is broken. Amber means a page changed in a way worth a look. Green means the page looks as it did.', 'axle-smoke-test' ) . '</p>',
				),
				array(
					'id'      => 'structure',
					'title'   => __( 'Missing parts', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'A page can answer "200 OK" and still be empty. Smoke Test learns what each page is made of: its header, menu, footer, forms and Add to cart buttons. When one of them goes missing, the page turns red and says what is gone.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'If the change was meant, press Accept next to that finding. Later runs stop reporting it.', 'axle-smoke-test' ) . '</p>',
				),
				array(
					'id'      => 'rules',
					'title'   => __( 'Page rules', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Under Settings, each key URL can have rules. "Must contain" and "must not contain" take plain text, or a simple CSS selector such as .buy-button or form#contact. Put one rule on each line.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'A page that breaks a rule turns red, even on the first run.', 'axle-smoke-test' ) . '</p>',
				),
				array(
					'id'      => 'rollback',
					'title'   => __( 'Rolling back', 'axle-smoke-test' ),
					'content' => '<p>' . esc_html__( 'Before a plugin or theme is updated, its folder is zipped. When a run turns red after an update, you can put the old files back from that zip and the smoke test runs again.', 'axle-smoke-test' ) . '</p><p>' . esc_html__( 'Database changes made by the update stay. The run lists the version options that changed so you know.', 'axle-smoke-test' ) . '</p>',
				),
			)
		);
	}

	/**
	 * A Smoke Test link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		$own   = array();
		foreach ( self::tabs() as $id => $label ) {
			$own[] = '<a href="' . esc_url( self::url( 'runs' === $id ? array() : array( 'tab' => $id ) ) ) . '">' . esc_html( $label ) . '</a>';
		}

		return array_merge( $own, $links );
	}

	/**
	 * Styles and scripts for the screen.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function assets( $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-smoke-test-admin' );
		wp_enqueue_script( 'axle-smoke-test-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array( 'wp-a11y' ), VERSION, true );
		if ( $this->doctor_shown() && Doctor\Plugin::instance() ) {
			Doctor\Plugin::instance()->page()->enqueue();
		}
	}

	/**
	 * The tabs the current user may open.
	 *
	 * @return array<string, string> Label by tab.
	 */
	private static function tabs(): array {
		$runs   = current_user_can( Settings::capability() );
		$server = Doctor\Settings::may_manage_server();
		$tabs   = array();
		if ( $runs ) {
			$tabs['runs'] = __( 'Runs', 'axle-smoke-test' );
		}
		if ( Module::visible() ) {
			$tabs['server'] = __( 'Server', 'axle-smoke-test' );
		}
		if ( $runs || ( $server && Module::full() ) ) {
			$tabs['settings'] = __( 'Settings', 'axle-smoke-test' );
		}

		return $tabs;
	}

	/**
	 * The tab to show.
	 *
	 * @return string
	 */
	private static function tab(): string {
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return isset( $tabs[ $tab ] ) ? $tab : (string) array_key_first( $tabs );
	}

	/**
	 * The parts of the Settings tab the current user may open.
	 *
	 * @return array<string, array{0: string, 1: string}> Label and URL by section.
	 */
	private static function settings_sections(): array {
		$sections = array();
		if ( current_user_can( Settings::capability() ) ) {
			$sections['pages'] = array( __( 'Pages and alerts', 'axle-smoke-test' ), self::url( array( 'tab' => 'settings' ) ) );
		}
		// The server is shared on a network, so its settings are in Network Admin.
		if ( Module::full() && Doctor\Settings::may_manage_server() ) {
			$sections['server'] = array( __( 'Server checks', 'axle-smoke-test' ), Doctor\Admin\Page::url( 'settings' ) );
		}

		return $sections;
	}

	/**
	 * The part of the Settings tab to show.
	 *
	 * @return string
	 */
	private static function settings_section(): string {
		$sections = self::settings_sections();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		return isset( $sections[ $section ] ) ? $section : (string) array_key_first( $sections );
	}

	/**
	 * Whether the server checks fill the screen: their tab or their settings.
	 *
	 * @return bool
	 */
	private function doctor_shown(): bool {
		$tab = self::tab();

		return 'server' === $tab || ( 'settings' === $tab && 'server' === self::settings_section() );
	}

	/**
	 * A row of links between the parts of a tab.
	 *
	 * @param array<string, array{0: string, 1: string}> $links   Label and URL by section.
	 * @param string                                     $current The section shown.
	 * @param string                                     $label   What the links are, for screen readers.
	 */
	public static function section_links( array $links, string $current, string $label ): void {
		$last = array_key_last( $links );
		echo '<ul class="subsubsub" aria-label="' . esc_attr( $label ) . '">';
		foreach ( $links as $id => $link ) {
			echo '<li><a href="' . esc_url( $link[1] ) . '"' . ( $id === $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $link[0] ) . '</a>' . ( $id === $last ? '' : ' |' ) . '</li>';
		}
		echo '</ul><br class="clear">';
	}

	/**
	 * Draws the screen.
	 */
	public function render(): void {
		$tabs = self::tabs();
		if ( ! $tabs ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to use the smoke test.', 'axle-smoke-test' ), '', array( 'response' => 403 ) );
		}

		$tab = self::tab();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$run_id = isset( $_GET['run'] ) ? absint( $_GET['run'] ) : 0;
		$latest = $this->doctor_shown() ? null : $this->runner->runs()->latest();
		$doctor = $this->doctor_shown() && Doctor\Plugin::instance() ? Doctor\Plugin::instance()->page() : null;

		echo '<div class="wrap axle-ui ast-wrap' . ( $this->doctor_shown() ? ' ard-wrap' : '' ) . '">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Smoke Test', 'axle-smoke-test' ) . '</h1>';
		if ( $latest ) {
			echo '<span class="axle-status">' . wp_kses( Display::badge( (string) $latest['verdict'], (string) $latest['status'] ), Display::allowed_html() ) . '</span>';
		}
		if ( $doctor ) {
			$doctor->status();
		}
		echo '<hr class="wp-header-end">';
		$this->messages();
		Module::message();
		if ( $doctor ) {
			$doctor->message();
		}

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Smoke Test sections', 'axle-smoke-test' ) . '">';
		foreach ( $tabs as $id => $label ) {
			printf( '<a href="%s" class="nav-tab%s"%s>%s</a>', esc_url( self::url( 'runs' === $id ? array() : array( 'tab' => $id ) ) ), $id === $tab ? ' nav-tab-active' : '', $id === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';

		if ( 'settings' === $tab && count( self::settings_sections() ) > 1 ) {
			self::section_links( self::settings_sections(), self::settings_section(), __( 'Settings sections', 'axle-smoke-test' ) );
		}

		if ( 'server' === $tab ) {
			Module::render();
		} elseif ( $this->doctor_shown() ) {
			Module::render_settings();
		} elseif ( 'settings' === $tab ) {
			echo '<p class="axle-intro">' . esc_html__( 'Choose which pages to check, how sensitive the check is and who hears about problems.', 'axle-smoke-test' ) . '</p>';
			( new SettingsView( $this->settings, $this->runner->urls() ) )->render();
		} elseif ( $run_id ) {
			echo '<p class="axle-intro">' . esc_html__( 'What the smoke test found on each page in this run.', 'axle-smoke-test' ) . '</p>';
			$this->render_run( $run_id );
		} else {
			echo '<p class="axle-intro">' . esc_html__( 'Checks your key pages after every update, theme switch or deploy, and tells you what broke.', 'axle-smoke-test' ) . '</p>';
			$this->render_runs();
		}

		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * Notices after a form was handled.
	 */
	private function messages(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only values set by our own redirect.
		$done  = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( rawurldecode( (string) wp_unslash( $_GET['error'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised after decoding.
		// phpcs:enable
		$messages = array(
			'saved'             => __( 'Settings saved.', 'axle-smoke-test' ),
			'url_added'         => __( 'URL added.', 'axle-smoke-test' ),
			'url_removed'       => __( 'URL removed.', 'axle-smoke-test' ),
			'culprit_started'   => __( 'Searching for the culprit. This takes a few minutes: reload this page to see the steps.', 'axle-smoke-test' ),
			'culprit_stopped'   => __( 'Stopped. The new versions are back.', 'axle-smoke-test' ),
			'capabilities'      => __( 'Accepted. The next run compares with this list.', 'axle-smoke-test' ),
			'baseline'          => __( 'Accepted as the new baseline. The next run compares against it.', 'axle-smoke-test' ),
			'rolled_back'       => __( 'Rolled back. The smoke test ran again: see the new run below.', 'axle-smoke-test' ),
			'ran'               => __( 'Smoke test finished.', 'axle-smoke-test' ),
			'mu_installed'      => __( 'Early collector installed in wp-content/mu-plugins.', 'axle-smoke-test' ),
			'mu_removed'        => __( 'Early collector removed.', 'axle-smoke-test' ),
			'rules_saved'       => __( 'Rules saved. They apply from the next run.', 'axle-smoke-test' ),
			'finding_accepted'  => __( 'Accepted. Later runs stop reporting this finding for this page.', 'axle-smoke-test' ),
			'finding_restored'  => __( 'Taken back. Later runs report this finding again.', 'axle-smoke-test' ),
			'baseline_restored' => __( 'Taken back. The old baseline is in force again.', 'axle-smoke-test' ),
			'url_restored'      => __( 'URL restored.', 'axle-smoke-test' ),
			'suggestions'       => __( 'Pages added. Run now to set their baseline.', 'axle-smoke-test' ),
			'coverage_scan'     => __( 'Scan started. It runs in the background, and the numbers update when it finishes.', 'axle-smoke-test' ),
			'steps_dismissed'   => __( 'The Get started steps are hidden.', 'axle-smoke-test' ),
		);
		if ( isset( $messages[ $done ] ) ) {
			$undo = '';
			if ( in_array( $done, array( 'url_removed', 'finding_accepted', 'baseline' ), true ) && self::undo_pending() ) {
				ob_start();
				self::post_button( 'undo', __( 'Undo', 'axle-smoke-test' ), array(), 'button-link ast-undo' );
				$undo = ' ' . ob_get_clean();
			}
			echo '<div class="notice notice-success is-dismissible ast-notice" data-speak="' . esc_attr( $messages[ $done ] ) . '"><p>' . esc_html( $messages[ $done ] ) . wp_kses( $undo, self::form_html() ) . '</p></div>';
		}
		if ( '' !== $error ) {
			echo '<div class="notice notice-error ast-notice" data-speak="' . esc_attr( $error ) . '"><p>' . esc_html( $error ) . '</p></div>';
		}
	}

	/**
	 * The tags a post_button() needs, for wp_kses().
	 *
	 * @return array
	 */
	private static function form_html(): array {
		return array(
			'form'   => array(
				'method' => true,
				'action' => true,
				'class'  => true,
			),
			'input'  => array(
				'type'  => true,
				'name'  => true,
				'value' => true,
				'id'    => true,
			),
			'button' => array(
				'type'       => true,
				'class'      => true,
				'aria-label' => true,
			),
		);
	}

	/**
	 * Remembers what the Undo link would bring back, for ten minutes.
	 *
	 * @param array $undo type (url or finding) and what is needed to restore it.
	 */
	private static function remember_undo( array $undo ): void {
		set_transient( 'axle_smoke_test_undo_' . get_current_user_id(), $undo, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Whether the current user has something to undo.
	 *
	 * @return bool
	 */
	private static function undo_pending(): bool {
		return is_array( get_transient( 'axle_smoke_test_undo_' . get_current_user_id() ) );
	}

	/**
	 * The latest run card and the runs table.
	 */
	private function render_runs(): void {
		$runs   = $this->runner->runs();
		$latest = $runs->latest();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only filters the list.
		$filter = isset( $_GET['verdict'] ) && in_array( $_GET['verdict'], array( 'red', 'amber', 'green' ), true ) ? sanitize_key( wp_unslash( $_GET['verdict'] ) ) : '';

		$this->steps();

		echo '<div class="axle-toolbar ast-toolbar">';
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '" class="ast-filter">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label for="ast-verdict" class="screen-reader-text">' . esc_html__( 'Show runs with this verdict', 'axle-smoke-test' ) . '</label>';
		echo '<select id="ast-verdict" name="verdict">';
		foreach ( array(
			''      => __( 'All verdicts', 'axle-smoke-test' ),
			'red'   => __( 'Red', 'axle-smoke-test' ),
			'amber' => __( 'Amber', 'axle-smoke-test' ),
			'green' => __( 'Green', 'axle-smoke-test' ),
		) as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $filter, $value, false ), esc_html( $label ) );
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Filter runs', 'axle-smoke-test' ) . '</button>';
		echo '</form>';
		echo '<span class="axle-toolbar__end">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'axle_smoke_test_run' );
		echo '<input type="hidden" name="action" value="axle_smoke_test_run">';
		echo '<button type="submit" id="ast-run-now" class="button button-primary ast-run-now">' . esc_html__( 'Run now', 'axle-smoke-test' ) . '</button>';
		echo '</form>';
		echo '</span>';
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Run now checks every key URL from the server, then in this browser.', 'axle-smoke-test' ) . '</p>';
		echo '<div class="notice notice-info inline ast-run-box ast-panel-inline" role="status" aria-live="polite" aria-busy="false" hidden><p><span class="spinner"></span><span class="ast-panel-status"></span></p></div>';

		$this->coverage_card();

		if ( ! $latest ) {
			echo '<div class="axle-empty"><p>' . esc_html__( 'No runs yet. Each run shows here with its verdict: red, amber or green. A run starts by itself after every plugin, theme or core update, theme switch, plugin activation or deploy. To set the first baseline now, press Run now.', 'axle-smoke-test' ) . '</p><p><a class="button" href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Choose the pages to check', 'axle-smoke-test' ) . '</a></p></div>';
			return;
		}

		$this->latest_card( $latest );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$query = '' !== $filter ? array( 'verdict' => $filter ) : array();
		$list  = $runs->list(
			$query + array(
				'per_page' => 20,
				'page'     => $paged,
			)
		);
		$total = $runs->count( $query );

		echo '<h2 class="axle-card__title">' . esc_html__( 'All runs', 'axle-smoke-test' ) . '</h2>';
		if ( ! $list ) {
			echo '<div class="axle-empty"><p>' . esc_html__( 'No run has this verdict. Pick another verdict to see the rest.', 'axle-smoke-test' ) . '</p></div>';
			return;
		}
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'All runs', 'axle-smoke-test' ) . '">';
		echo '<table class="widefat striped ast-runs"><thead><tr>';
		foreach ( array( __( 'Run', 'axle-smoke-test' ), __( 'Started', 'axle-smoke-test' ), __( 'Trigger', 'axle-smoke-test' ), __( 'Change', 'axle-smoke-test' ), __( 'Verdict', 'axle-smoke-test' ), __( 'Red / amber / green', 'axle-smoke-test' ), __( 'Duration', 'axle-smoke-test' ) ) as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $list as $run ) {
			$counts = (array) ( $run['summary']['counts'] ?? array() );
			echo '<tr>';
			/* translators: %d: run ID. */
			echo '<td><a class="row-title" href="' . esc_url( self::url( array( 'run' => $run['id'] ) ) ) . '">' . esc_html( sprintf( __( 'Run #%d', 'axle-smoke-test' ), $run['id'] ) ) . '</a></td>';
			echo '<td>' . wp_kses( Display::time( (string) $run['created_gmt'] ), Display::allowed_html() ) . '</td>';
			echo '<td>' . esc_html( Display::trigger( (string) $run['trigger_type'] ) ) . '</td>';
			echo '<td>' . esc_html( Display::change( $run ) ) . '</td>';
			echo '<td>' . wp_kses( Display::badge( (string) $run['verdict'], (string) $run['status'] ), Display::allowed_html() ) . '</td>';
			echo '<td>' . ( $counts ? esc_html( (int) ( $counts['red'] ?? 0 ) . ' / ' . (int) ( $counts['amber'] ?? 0 ) . ' / ' . (int) ( $counts['green'] ?? 0 ) ) : '' ) . '</td>';
			echo '<td>' . esc_html( Display::duration( (int) ( $run['context']['duration_ms'] ?? 0 ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		$pages = (int) ceil( $total / 20 );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( $query ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * The "Get started" card, until every step is done or the user hides it.
	 */
	private function steps(): void {
		if ( get_user_meta( get_current_user_id(), self::STEPS_META, true ) ) {
			return;
		}

		$suggestions = Presets::suggestions( $this->runner->urls() );
		$steps       = array(
			array(
				'title' => __( 'Run the first check', 'axle-smoke-test' ),
				'text'  => __( 'It visits your key pages and saves how they look. Later runs are compared with that.', 'axle-smoke-test' ),
				'done'  => null !== $this->runner->runs()->latest_finished(),
				'link'  => '#ast-run-now',
				'label' => __( 'Go to Run now', 'axle-smoke-test' ),
			),
		);
		if ( $suggestions ) {
			$steps[] = array(
				'title' => __( 'Add the pages your site depends on', 'axle-smoke-test' ),
				'text'  => __( 'Shop, cart and checkout pages, or the home page of each language, are not checked yet.', 'axle-smoke-test' ),
				'done'  => false,
				'link'  => self::url( array( 'tab' => 'settings' ) ) . '#ast-suggestions',
				'label' => __( 'See the pages', 'axle-smoke-test' ),
			);
		}
		$steps[] = array(
			'title' => __( 'Choose who hears about problems', 'axle-smoke-test' ),
			'text'  => __( 'By default a red run emails the site admin. Add addresses or a webhook, or switch alerts off.', 'axle-smoke-test' ),
			'done'  => false !== get_option( Settings::OPTION, false ),
			'link'  => self::url( array( 'tab' => 'settings' ) ) . '#ast-alerts',
			'label' => __( 'Open the alert settings', 'axle-smoke-test' ),
		);

		/**
		 * Filters the steps of the Get started card.
		 *
		 * @param array[] $steps Each: title, text, done (bool), link, label.
		 */
		$steps = (array) apply_filters( 'axle_smoke_test_get_started_steps', $steps );
		if ( ! array_filter( $steps, static fn( $step ) => empty( $step['done'] ) ) ) {
			return;
		}

		echo '<section class="axle-card ast-steps" aria-labelledby="ast-steps-title">';
		echo '<div class="axle-card__head"><h2 class="axle-card__title" id="ast-steps-title">' . esc_html__( 'Get started', 'axle-smoke-test' ) . '</h2>';
		self::post_button( 'dismiss_steps', __( 'Hide these steps', 'axle-smoke-test' ), array(), 'button-link' );
		echo '</div><ol class="axle-steps">';
		foreach ( $steps as $step ) {
			echo '<li class="axle-step"><div class="axle-step__body"><strong class="axle-step__title">' . esc_html( (string) ( $step['title'] ?? '' ) ) . '</strong><p>' . esc_html( (string) ( $step['text'] ?? '' ) ) . '</p></div>';
			if ( ! empty( $step['done'] ) ) {
				echo '<span class="axle-badge axle-badge--good">' . esc_html__( 'Done', 'axle-smoke-test' ) . '</span>';
			} else {
				echo '<a class="button" href="' . esc_url( (string) ( $step['link'] ?? '#' ) ) . '">' . esc_html( (string) ( $step['label'] ?? '' ) ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ol></section>';
	}

	/**
	 * The latest run, as a card.
	 *
	 * @param array $run The run.
	 */
	private function latest_card( array $run ): void {
		$counts = (array) ( $run['summary']['counts'] ?? array() );
		$tiers  = (array) ( $run['summary']['tiers'] ?? array() );

		$this->stats( $counts );

		echo '<section class="axle-card ast-latest" aria-labelledby="ast-latest-title">';
		echo '<div class="axle-card__head"><h2 class="axle-card__title" id="ast-latest-title">' . esc_html__( 'Latest run', 'axle-smoke-test' ) . '</h2>' . wp_kses( Display::badge( (string) $run['verdict'], (string) $run['status'] ), Display::allowed_html() ) . '</div>';
		echo '<dl class="axle-facts">';
		echo '<dt>' . esc_html__( 'When', 'axle-smoke-test' ) . '</dt><dd>' . wp_kses( Display::time( (string) $run['created_gmt'] ), Display::allowed_html() ) . '</dd>';
		echo '<dt>' . esc_html__( 'Trigger', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( Display::trigger( (string) $run['trigger_type'] ) ) . '</dd>';
		$change = Display::change( $run );
		if ( '' !== $change ) {
			echo '<dt>' . esc_html__( 'Change', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( $change ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'Checked by', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( self::tiers( $tiers, (string) $run['status'] ) ) . '</dd>';
		echo '</dl>';
		echo '<p class="axle-actions"><a class="button" href="' . esc_url( self::url( array( 'run' => $run['id'] ) ) ) . '">' . esc_html__( 'See the results', 'axle-smoke-test' ) . '</a></p>';
		echo '</section>';
	}

	/**
	 * The coverage card: what the check covers and when the content was last scanned.
	 */
	private function coverage_card(): void {
		$coverage = $this->runner->coverage();
		if ( ! $coverage ) {
			return;
		}
		$summary = $coverage->summary();

		echo '<section class="axle-card ast-coverage" aria-labelledby="ast-coverage-title">';
		echo '<h2 class="axle-card__title" id="ast-coverage-title">' . esc_html__( 'Coverage', 'axle-smoke-test' ) . '</h2>';
		if ( ! $coverage->enabled() ) {
			echo '<p>' . esc_html__( 'The coverage check is off, so only the key URLs are checked.', 'axle-smoke-test' ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Turn it on in Settings', 'axle-smoke-test' ) . '</a></p></section>';
			return;
		}
		echo '<p class="ast-coverage-text">' . esc_html( Display::coverage( $summary ) ) . '</p>';
		echo '<p class="description">';
		if ( $summary['scanning'] ) {
			echo esc_html__( 'Scanning your content in the background. The numbers update when it finishes.', 'axle-smoke-test' );
		} elseif ( $summary['scanned'] > 0 ) {
			/* translators: %s: time of the last scan, such as "5 minutes ago". */
			echo esc_html__( 'The newest published page for each one, after the key URLs.', 'axle-smoke-test' ) . ' ' . esc_html__( 'Last scanned', 'axle-smoke-test' ) . ' ' . wp_kses( AxleUi::relative_time( (int) $summary['scanned'] ), Display::allowed_html() ) . '.';
		} else {
			echo esc_html__( 'The first scan starts in the background.', 'axle-smoke-test' );
		}
		echo '</p><div class="axle-actions">';
		if ( ! $summary['scanning'] ) {
			self::post_button( 'coverage_scan', __( 'Scan the content again', 'axle-smoke-test' ), array(), 'button' );
		}
		echo '</div></section>';
	}

	/**
	 * Starts a new coverage scan.
	 */
	public function handle_coverage_scan(): void {
		$this->verify( 'coverage_scan' );
		$coverage = $this->runner->coverage();
		if ( $coverage && $coverage->enabled() && ! Coverage::state()['scan'] ) {
			$coverage->start();
		}
		$this->back( array( 'done' => 'coverage_scan' ) );
	}

	/**
	 * The page counts of a run, as stats.
	 *
	 * @param array $counts Counts by verdict.
	 */
	private function stats( array $counts ): void {
		if ( ! $counts ) {
			return;
		}
		$stats = array(
			'red'   => array( 'error', __( 'red pages', 'axle-smoke-test' ) ),
			'amber' => array( 'warning', __( 'amber pages', 'axle-smoke-test' ) ),
			'green' => array( 'good', __( 'green pages', 'axle-smoke-test' ) ),
		);
		echo '<div class="axle-stats">';
		foreach ( $stats as $verdict => $stat ) {
			echo '<div class="axle-stat axle-stat--' . esc_attr( $stat[0] ) . '"><span class="axle-stat__value">' . (int) ( $counts[ $verdict ] ?? 0 ) . '</span><span class="axle-stat__label">' . esc_html( $stat[1] ) . '</span></div>';
		}
		echo '</div>';
	}

	/**
	 * Which tiers produced results, in words.
	 *
	 * @param string[] $tiers  Tiers.
	 * @param string   $status Run status.
	 * @return string
	 */
	private static function tiers( array $tiers, string $status ): string {
		$labels = array(
			'server'  => __( 'the server', 'axle-smoke-test' ),
			'browser' => __( 'a browser', 'axle-smoke-test' ),
			'worker'  => __( 'an external worker', 'axle-smoke-test' ),
		);
		$names  = array();
		foreach ( $tiers as $tier ) {
			if ( isset( $labels[ $tier ] ) ) {
				$names[] = $labels[ $tier ];
			}
		}
		$text = $names ? implode( ', ', $names ) : __( 'nothing yet', 'axle-smoke-test' );
		if ( 'waiting_browser' === $status ) {
			$text .= ' ' . __( '(the browser check runs on the next admin page view)', 'axle-smoke-test' );
		}

		return $text;
	}

	/**
	 * One run: its results and actions.
	 *
	 * @param int $run_id Run ID.
	 */
	private function render_run( int $run_id ): void {
		$run = $this->runner->runs()->get( $run_id );
		if ( ! $run ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'No such run.', 'axle-smoke-test' ) . '</p></div>';
			return;
		}

		$results = $this->runner->runs()->results( $run_id );
		$summary = $run['summary'];

		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'All runs', 'axle-smoke-test' ) . '</a></p>';
		$this->stats( (array) ( $summary['counts'] ?? array() ) );

		echo '<section class="axle-card" aria-labelledby="ast-run-title">';
		/* translators: %d: run ID. */
		echo '<div class="axle-card__head"><h2 class="axle-card__title ast-run-title" id="ast-run-title">' . esc_html( sprintf( __( 'Run #%d', 'axle-smoke-test' ), $run_id ) ) . ' ' . wp_kses( Display::badge( (string) $run['verdict'], (string) $run['status'] ), Display::allowed_html() ) . '</h2></div>';

		echo '<dl class="axle-facts">';
		echo '<dt>' . esc_html__( 'Started', 'axle-smoke-test' ) . '</dt><dd>' . wp_kses( Display::time( (string) $run['created_gmt'] ), Display::allowed_html() ) . '</dd>';
		echo '<dt>' . esc_html__( 'Trigger', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( Display::trigger( (string) $run['trigger_type'] ) ) . '</dd>';
		$change = Display::change( $run );
		if ( '' !== $change ) {
			echo '<dt>' . esc_html__( 'Change', 'axle-smoke-test' ) . '</dt><dd class="ast-change">' . esc_html( $change ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'Status', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( Display::status( (string) $run['status'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Checked by', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( self::tiers( (array) ( $summary['tiers'] ?? array() ), (string) $run['status'] ) ) . '</dd>';
		$cover = (array) ( $run['context']['coverage'] ?? array() );
		if ( $cover ) {
			echo '<dt>' . esc_html__( 'Coverage', 'axle-smoke-test' ) . '</dt><dd class="ast-coverage-run">' . esc_html( Display::coverage( $cover ) );
			if ( ! empty( $cover['skipped'] ) ) {
				/* translators: 1: pages left out, 2: pages planned. */
				echo ' ' . esc_html( sprintf( _n( '%1$d of %2$d page was skipped to stay inside the time budget.', '%1$d of %2$d pages were skipped to stay inside the time budget.', (int) $cover['skipped'], 'axle-smoke-test' ), (int) $cover['skipped'], (int) $cover['planned'] ) );
			}
			echo '</dd>';
		}
		$duration = Display::duration( (int) ( $run['context']['duration_ms'] ?? 0 ) );
		if ( '' !== $duration ) {
			echo '<dt>' . esc_html__( 'Server tier took', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( $duration ) . '</dd>';
		}
		echo '</dl>';

		echo '<div class="axle-actions">';
		if ( $results ) {
			self::confirm_button(
				'baseline',
				__( 'Accept as baseline', 'axle-smoke-test' ),
				array( 'run' => $run_id ),
				__( 'Every page in this run becomes the baseline that later runs are compared with, in place of the old one. Use it when the changes were meant. Pages that failed on status or a fatal error are left out. You can undo it right after.', 'axle-smoke-test' ),
				__( 'Replace the baseline', 'axle-smoke-test' )
			);
		}
		$report = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'axle-smoke-test/v1/runs/' . $run_id . '/report' ) );
		echo '<a class="button" href="' . esc_url( $report ) . '" download="smoke-test-' . (int) $run_id . '.json">' . esc_html__( 'Download report (JSON)', 'axle-smoke-test' ) . '</a>';
		echo '</div>';
		echo '</section>';

		if ( 'failed' === $run['status'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) ( $summary['error'] ?? '' ) ) . '</p>';
			if ( ! empty( $summary['loopback'] ) ) {
				/* translators: %s: core's loopback test result. */
				echo '<p>' . esc_html( sprintf( __( 'Site Health loopback test: %s', 'axle-smoke-test' ), (string) $summary['loopback'] ) ) . '</p>';
			}
			echo '</div>';
		}

		if ( 'waiting_browser' === $run['status'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Waiting for a browser: the browser check runs in the background on this screen or the next admin page you open.', 'axle-smoke-test' ) . '</p></div>';
		}

		if ( in_array( $run['verdict'], array( Verdict::RED, Verdict::AMBER ), true ) ) {
			$this->problems( $run );
		}

		if ( ! empty( $summary['rolled_back'] ) ) {
			foreach ( (array) $summary['rolled_back'] as $done ) {
				/* translators: 1: plugin or theme name, 2: broken version, 3: restored version. */
				echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( '%1$s was rolled back from %2$s to %3$s.', 'axle-smoke-test' ), (string) $done['name'], (string) $done['from'], (string) $done['to'] ) ) . '</p></div>';
			}
		}

		$this->capabilities_card( $run );
		$this->shop_card( $run );
		$this->findings( $results );
		$this->results_table( $run, $results );
	}

	/**
	 * The shop walk: each step of the cart and checkout, and the one that broke.
	 *
	 * @param array $run The run.
	 */
	private function shop_card( array $run ): void {
		$shop = (array) ( $run['context']['shop'] ?? array() );
		if ( 'failed' !== ( $shop['status'] ?? '' ) ) {
			return;
		}

		echo '<section class="axle-card ast-shop" aria-labelledby="ast-shop-title">';
		echo '<h2 class="axle-card__title" id="ast-shop-title">' . esc_html__( 'The shop walk broke', 'axle-smoke-test' ) . '</h2>';
		if ( ! empty( $shop['product'] ) ) {
			/* translators: %s: product name. */
			echo '<p>' . esc_html( sprintf( __( 'A visitor buying %s, up to the payment step:', 'axle-smoke-test' ), (string) $shop['product'] ) ) . '</p>';
		}
		echo '<ul class="ul-disc">';
		foreach ( (array) $shop['steps'] as $step ) {
			$text = (string) $step['label'] . ': ' . ( ! empty( $step['ok'] ) ? __( 'worked', 'axle-smoke-test' ) : __( 'failed', 'axle-smoke-test' ) );
			if ( '' !== (string) $step['message'] ) {
				$text .= '. ' . (string) $step['message'];
			}
			echo '<li>' . esc_html( $text ) . '</li>';
		}
		echo '</ul>';
		echo '<p class="description">' . esc_html__( 'No order was made and the test cart was deleted.', 'axle-smoke-test' ) . '</p>';
		echo '</section>';
	}

	/**
	 * The search for the plugin that broke the site: the button, the steps so far, the answer.
	 *
	 * @param array $run        The run.
	 * @param int   $candidates How many updated items have a backup.
	 */
	private function culprit_section( array $run, int $candidates ): void {
		$state = Culprit::state();
		$mine  = (int) ( $state['run'] ?? 0 ) === (int) $run['id'];

		if ( $mine && 'working' === ( $state['status'] ?? '' ) ) {
			echo '<h3>' . esc_html__( 'Finding the culprit', 'axle-smoke-test' ) . '</h3>';
			/* translators: %d: number of checks done so far. */
			echo '<p role="status">' . esc_html( sprintf( _n( 'Working: %d check done. Reload this page to see the next one.', 'Working: %d checks done. Reload this page to see the next one.', count( (array) $state['steps'] ), 'axle-smoke-test' ), count( (array) $state['steps'] ) ) ) . '</p>';
			self::confirm_button(
				'stop_culprit',
				__( 'Stop and put the new versions back', 'axle-smoke-test' ),
				array( 'run' => (int) $run['id'] ),
				__( 'The search stops and every plugin and theme that was rolled back for it gets its new version again.', 'axle-smoke-test' ),
				__( 'Stop the search', 'axle-smoke-test' )
			);
			return;
		}

		if ( $mine && 'working' !== ( $state['status'] ?? '' ) ) {
			$names = array();
			foreach ( (array) $state['steps'] as $number => $step ) {
				$labels = array();
				foreach ( (array) $step['rolled_back'] as $id ) {
					$labels[] = (string) ( $state['items'][ $id ]['name'] ?? $id );
				}
				/* translators: 1: step number, 2: plugin and theme names, 3: verdict. */
				$names[] = sprintf( __( 'Step %1$d: with %2$s rolled back, the check was %3$s.', 'axle-smoke-test' ), $number + 1, implode( ', ', $labels ), (string) $step['verdict'] );
			}
			echo '<h3>' . esc_html__( 'Finding the culprit', 'axle-smoke-test' ) . '</h3>';
			if ( 'found' === $state['result'] ) {
				/* translators: %s: plugin or theme name. */
				echo '<p><strong>' . esc_html( sprintf( __( 'The culprit is %s.', 'axle-smoke-test' ), (string) $state['items'][ $state['culprit'] ]['name'] ) ) . '</strong> ' . esc_html__( 'All the new versions are back. Roll the culprit back with the button above.', 'axle-smoke-test' ) . '</p>';
			} elseif ( 'not_in_batch' === $state['result'] ) {
				echo '<p>' . esc_html__( 'Rolling back every update did not fix it, so these updates are not the cause. All the new versions are back.', 'axle-smoke-test' ) . '</p>';
			} elseif ( 'failed' === $state['result'] ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $state['error'] ) . '</p></div>';
			} else {
				echo '<p>' . esc_html__( 'The search was stopped. All the new versions are back.', 'axle-smoke-test' ) . '</p>';
			}
			if ( $names ) {
				echo '<ul class="ul-disc">';
				foreach ( $names as $name ) {
					echo '<li>' . esc_html( $name ) . '</li>';
				}
				echo '</ul>';
			}
			if ( 'failed' === $state['result'] ) {
				return;
			}
		}

		if ( $candidates >= 2 && 'rollback' !== $run['trigger_type'] && ! Culprit::busy() && ! Family::frozen() ) {
			self::confirm_button(
				'find_culprit',
				__( 'Find the culprit', 'axle-smoke-test' ),
				array( 'run' => (int) $run['id'] ),
				__( 'This rolls back half of the updated plugins and themes, checks the site, and narrows it down until one is left. It takes a few minutes and the site runs old code for parts of that time. At the end every new version is back. It assumes one plugin or theme is to blame.', 'axle-smoke-test' ),
				__( 'Start the search', 'axle-smoke-test' ),
				'button'
			);
		}
	}

	/**
	 * What the site could do before this run and no longer can.
	 *
	 * @param array $run The run.
	 */
	private function capabilities_card( array $run ): void {
		$caps = (array) ( $run['context']['capabilities'] ?? array() );
		if ( empty( $caps['lost'] ) ) {
			if ( ! empty( $caps['unavailable'] ) ) {
				/* translators: %s: why the list could not be read. */
				echo '<p class="description">' . esc_html( sprintf( __( 'What the site can do was not compared: %s', 'axle-smoke-test' ), (string) $caps['unavailable'] ) ) . '</p>';
			}
			return;
		}

		$labels = array(
			'post_types'  => __( 'Post types', 'axle-smoke-test' ),
			'taxonomies'  => __( 'Taxonomies', 'axle-smoke-test' ),
			'blocks'      => __( 'Blocks', 'axle-smoke-test' ),
			'shortcodes'  => __( 'Shortcodes', 'axle-smoke-test' ),
			'rest_routes' => __( 'REST routes', 'axle-smoke-test' ),
			'cron_hooks'  => __( 'Recurring cron events', 'axle-smoke-test' ),
		);
		echo '<section class="axle-card ast-capabilities" aria-labelledby="ast-capabilities-title">';
		echo '<h2 class="axle-card__title" id="ast-capabilities-title">' . esc_html__( 'What the site lost', 'axle-smoke-test' ) . '</h2>';
		/* translators: %d: number of registrations. */
		echo '<p>' . esc_html( sprintf( _n( 'The pages load, but %d thing the site could do before is gone.', 'The pages load, but %d things the site could do before are gone.', (int) $caps['lost_total'], 'axle-smoke-test' ), (int) $caps['lost_total'] ) ) . '</p>';
		foreach ( (array) $caps['lost'] as $type => $info ) {
			$by = array();
			foreach ( (array) ( $info['sources'] ?? array() ) as $source => $count ) {
				/* translators: 1: plugin or theme name, 2: number of items. */
				$by[] = sprintf( __( '%1$s (%2$d)', 'axle-smoke-test' ), Display::source( (string) $source ), (int) $count );
			}
			echo '<details class="ast-finding"><summary><strong>' . esc_html( ( $labels[ $type ] ?? (string) $type ) . ': ' . (int) $info['count'] ) . '</strong>';
			if ( $by ) {
				/* translators: %s: plugin or theme names. */
				echo ' ' . esc_html( sprintf( __( 'from %s', 'axle-smoke-test' ), implode( ', ', $by ) ) );
			}
			echo '</summary><ul class="ul-disc">';
			foreach ( (array) $info['names'] as $name ) {
				echo '<li><code>' . esc_html( (string) $name ) . '</code></li>';
			}
			if ( (int) $info['count'] > count( (array) $info['names'] ) ) {
				/* translators: %d: number of names not shown. */
				echo '<li>' . esc_html( sprintf( __( 'and %d more', 'axle-smoke-test' ), (int) $info['count'] - count( (array) $info['names'] ) ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		if ( empty( $caps['accepted'] ) ) {
			self::confirm_button(
				'accept_capabilities',
				__( 'This was meant', 'axle-smoke-test' ),
				array( 'run' => (int) $run['id'] ),
				__( 'The list of what the site can do is replaced with the one from this run. Later runs compare with it.', 'axle-smoke-test' ),
				__( 'Accept the new list', 'axle-smoke-test' )
			);
		} else {
			echo '<p>' . esc_html__( 'Accepted as meant.', 'axle-smoke-test' ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * What went wrong, grouped by error, with the pages folded under each.
	 *
	 * @param array[] $results Results.
	 */
	private function findings( array $results ): void {
		$groups = Verdict::group_findings( $results );
		if ( ! $groups ) {
			return;
		}

		echo '<section class="axle-card ast-findings" aria-labelledby="ast-findings-title">';
		echo '<h2 class="axle-card__title" id="ast-findings-title">' . esc_html__( 'Findings', 'axle-smoke-test' ) . '</h2>';
		foreach ( $groups as $group ) {
			$count  = count( $group['pages'] );
			$source = '' !== $group['source'] && 'unknown' !== $group['source'] ? ' (' . Display::source( $group['source'] ) . ')' : '';
			echo '<details class="ast-finding ast-finding-' . esc_attr( $group['level'] ) . '"><summary>';
			echo wp_kses( Display::badge( $group['level'] ), Display::allowed_html() ) . ' <strong class="ast-finding-count">' . esc_html( self::finding_headline( $group['code'], $count ) ) . '</strong>';
			echo '</summary>';
			echo '<p class="ast-finding-message">' . esc_html( $group['message'] . $source ) . '</p>';
			echo '<ul class="ul-disc">';
			foreach ( $group['pages'] as $page ) {
				echo '<li>' . esc_html( $page['label'] );
				if ( '' !== $page['url'] ) {
					echo ' <a class="ast-url" href="' . esc_url( $page['url'] ) . '">' . esc_html( (string) wp_parse_url( $page['url'], PHP_URL_PATH ) ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul></details>';
		}
		echo '</section>';
	}

	/**
	 * "1 fatal error on 6 pages".
	 *
	 * @param string $code  Finding code.
	 * @param int    $pages Pages it was found on.
	 * @return string
	 */
	private static function finding_headline( string $code, int $pages ): string {
		$kinds = array(
			'fatal'          => __( 'fatal error', 'axle-smoke-test' ),
			'critical_error' => __( 'critical error screen', 'axle-smoke-test' ),
			'status'         => __( 'wrong HTTP status', 'axle-smoke-test' ),
			'no_response'    => __( 'page with no response', 'axle-smoke-test' ),
			'blank'          => __( 'blank page', 'axle-smoke-test' ),
			'php_error'      => __( 'new PHP error', 'axle-smoke-test' ),
		);
		$kind  = $kinds[ $code ] ?? __( 'finding', 'axle-smoke-test' );

		/* translators: 1: the kind of problem, such as "fatal error", 2: number of pages. */
		return sprintf( _n( '1 %1$s on %2$d page', '1 %1$s on %2$d pages', $pages, 'axle-smoke-test' ), $kind, $pages );
	}

	/**
	 * Rollback offers, errors by source and database warnings for a red or amber run.
	 *
	 * @param array $run The run.
	 */
	private function problems( array $run ): void {
		$summary = $run['summary'];
		$sources = (array) ( $summary['sources'] ?? array() );

		echo '<section class="axle-card ast-problems" aria-labelledby="ast-problems-title">';
		echo '<h2 class="axle-card__title" id="ast-problems-title">' . esc_html__( 'What to do', 'axle-smoke-test' ) . '</h2>';

		if ( $sources ) {
			echo '<p>' . esc_html__( 'Problems by source:', 'axle-smoke-test' ) . '</p><ul class="ul-disc">';
			foreach ( $sources as $source => $count ) {
				/* translators: 1: plugin or theme name, 2: number of problems. */
				echo '<li>' . esc_html( sprintf( _n( '%1$s: %2$d problem', '%1$s: %2$d problems', (int) $count, 'axle-smoke-test' ), Display::source( (string) $source ), (int) $count ) ) . '</li>';
			}
			echo '</ul>';
		}

		foreach ( (array) ( $run['context']['items'] ?? array() ) as $changed ) {
			if ( ! empty( $changed['backup_error'] ) ) {
				/* translators: 1: plugin or theme name, 2: reason. */
				echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'No backup was made of %1$s before the update, so it cannot be rolled back here. %2$s', 'axle-smoke-test' ), (string) ( $changed['name'] ?? '' ), (string) $changed['backup_error'] ) ) . '</p></div>';
			}
		}

		$candidates = 'rollback' === $run['trigger_type'] ? array() : $this->rollback->candidates( $run );
		$rolled     = wp_list_pluck( (array) ( $summary['rolled_back'] ?? array() ), 'id' );
		$first      = true;
		foreach ( $candidates as $candidate ) {
			if ( in_array( $candidate['id'], $rolled, true ) ) {
				continue;
			}
			if ( ! Rollback::may_roll_back( $candidate, get_current_user_id() ) ) {
				echo '<p class="description">' . esc_html__( 'You are not allowed to change this plugin or theme, so you cannot roll it back.', 'axle-smoke-test' ) . '</p>';
				continue;
			}
			self::confirm_button(
				'rollback',
				/* translators: 1: plugin or theme name, 2: version. */
				sprintf( __( 'Roll back %1$s to %2$s', 'axle-smoke-test' ), $candidate['name'], $candidate['version'] ),
				array(
					'run'  => (int) $run['id'],
					'item' => $candidate['id'],
				),
				/* translators: 1: plugin or theme name, 2: version now, 3: version it goes back to. */
				sprintf( __( 'This replaces the files of %1$s (version %2$s) with the saved copy of version %3$s, then runs the smoke test again. Changes the update made to the database stay. You cannot undo it here, but you can update again later.', 'axle-smoke-test' ), $candidate['name'], $candidate['current'], $candidate['version'] ),
				/* translators: %s: plugin or theme name. */
				sprintf( __( 'Roll back %s', 'axle-smoke-test' ), $candidate['name'] ),
				$first ? 'button button-primary ast-rollback' : 'button ast-rollback'
			);
			$first    = false;
			$rehearse = Family::rehearsal_url();
			if ( '' !== $rehearse ) {
				/* translators: %s: plugin or theme name. */
				echo '<p>' . wp_kses_post( sprintf( __( 'Next time, rehearse the update of %s first:', 'axle-smoke-test' ), esc_html( $candidate['name'] ) ) ) . ' <a href="' . esc_url( $rehearse ) . '">' . esc_html__( 'Update Rehearsal', 'axle-smoke-test' ) . '</a></p>';
			}
		}
		$this->culprit_section( $run, count( $candidates ) );
		if ( ! $candidates && 'rollback' !== $run['trigger_type'] ) {
			echo '<p>' . esc_html__( 'No rollback is offered: this run has no plugin or theme update with a backup. Core updates are never rolled back.', 'axle-smoke-test' ) . '</p>';
		}

		$versions = (array) ( $summary['db_versions'] ?? array() );
		if ( $versions ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'These version options changed during the update. A rollback puts the files back, not the database changes the new version made:', 'axle-smoke-test' ) . '</p><ul>';
			foreach ( $versions as $version ) {
				echo '<li><code>' . esc_html( (string) $version['option'] ) . '</code>: ' . esc_html( (string) $version['before'] . ' > ' . (string) $version['after'] ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( Family::frozen() ) {
			echo '<p>' . esc_html__( 'The site is in read-only mode, so rollback is blocked until it is unfrozen.', 'axle-smoke-test' ) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * The results table: one row per URL and tier.
	 *
	 * @param array   $run     The run.
	 * @param array[] $results Results.
	 */
	private function results_table( array $run, array $results ): void {
		if ( ! $results ) {
			echo '<div class="axle-empty"><p>' . esc_html__( 'No results yet. They show up here when the checks finish.', 'axle-smoke-test' ) . '</p></div>';
			return;
		}

		$shared = array();
		foreach ( Verdict::group_findings( $results ) as $group ) {
			if ( count( $group['pages'] ) > 1 ) {
				$shared[ $group['code'] . '|' . $group['message'] ] = count( $group['pages'] );
			}
		}

		$tiers = array(
			'server'  => __( 'Server', 'axle-smoke-test' ),
			'browser' => __( 'Browser', 'axle-smoke-test' ),
			'worker'  => __( 'Worker', 'axle-smoke-test' ),
		);

		echo '<h2 class="axle-card__title">' . esc_html__( 'Results', 'axle-smoke-test' ) . '</h2>';
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Results', 'axle-smoke-test' ) . '">';
		echo '<table class="widefat striped ast-results"><thead><tr>';
		foreach ( array( __( 'Page', 'axle-smoke-test' ), __( 'Tier', 'axle-smoke-test' ), __( 'Verdict', 'axle-smoke-test' ), __( 'Status before and after', 'axle-smoke-test' ), __( 'Time', 'axle-smoke-test' ), __( 'What changed', 'axle-smoke-test' ), __( 'Baseline', 'axle-smoke-test' ) ) as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $results as $result ) {
			$meta    = $result['meta'];
			$reasons = (array) ( $meta['reasons'] ?? array() );
			$label   = (string) ( $meta['label'] ?? $result['url_key'] );

			echo '<tr class="ast-result ast-result-' . esc_attr( (string) $result['verdict'] ) . '" data-url-key="' . esc_attr( (string) $result['url_key'] ) . '" data-tier="' . esc_attr( (string) $result['tier'] ) . '">';
			echo '<th scope="row"><strong>' . esc_html( $label ) . '</strong><br><a class="ast-url" href="' . esc_url( (string) $result['url'] ) . '">' . esc_html( (string) wp_parse_url( (string) $result['url'], PHP_URL_PATH ) ) . '</a></th>';
			echo '<td>' . esc_html( $tiers[ $result['tier'] ] ?? $result['tier'] ) . '</td>';
			echo '<td>' . wp_kses( Display::badge( (string) $result['verdict'] ), Display::allowed_html() ) . '</td>';
			if ( 'server' === $result['tier'] ) {
				$before = isset( $meta['baseline_status'] ) ? (string) (int) $meta['baseline_status'] : '-';
				$after  = $result['http_status'] ? (string) $result['http_status'] : '-';
				if ( $before === $after ) {
					echo '<td>' . esc_html( $after ) . '</td>';
				} else {
					echo '<td><div class="axle-diff"><del><span class="screen-reader-text">' . esc_html__( 'Before:', 'axle-smoke-test' ) . '</span> ' . esc_html( $before ) . '</del><ins><span class="screen-reader-text">' . esc_html__( 'After:', 'axle-smoke-test' ) . '</span> ' . esc_html( $after ) . '</ins></div></td>';
				}
				echo '<td>' . esc_html( Display::duration( (int) $result['ttfb_ms'] ) ) . '</td>';
			} else {
				echo '<td>-</td><td>' . esc_html( Display::duration( (int) ( $meta['load_ms'] ?? 0 ) ) ) . '</td>';
			}

			echo '<td>';
			if ( $reasons ) {
				echo '<ul class="ast-reasons">';
				foreach ( $reasons as $reason ) {
					$source    = ! empty( $reason['source'] ) && 'unknown' !== $reason['source'] ? ' (' . Display::source( (string) $reason['source'] ) . ')' : '';
					$shared_on = $shared[ (string) ( $reason['code'] ?? '' ) . '|' . (string) $reason['message'] ] ?? 0;
					/* translators: 1: kind of problem, such as "fatal error", 2: number of pages. */
					$text = $shared_on ? sprintf( __( 'Same as the finding above: %s', 'axle-smoke-test' ), self::finding_headline( (string) ( $reason['code'] ?? '' ), $shared_on ) ) : (string) $reason['message'] . $source;
					echo '<li class="ast-reason">' . wp_kses( Display::badge( (string) $reason['level'] ), Display::allowed_html() ) . ' ' . esc_html( $text );
					if ( ! empty( $reason['acceptable'] ) && ! empty( $reason['sig'] ) ) {
						self::confirm_button(
							'accept_finding',
							__( 'Accept this change', 'axle-smoke-test' ),
							array(
								'run'     => (int) $run['id'],
								'url_key' => (string) $result['url_key'],
								'sig'     => (string) $reason['sig'],
							),
							__( 'Later runs stop reporting this finding for this page, because the change was meant. Other findings still count. You can undo it right after.', 'axle-smoke-test' ),
							__( 'Accept this change', 'axle-smoke-test' ),
							'button-link ast-accept',
							/* translators: %s: page label. */
							sprintf( __( 'Accept this change on %s', 'axle-smoke-test' ), $label )
						);
					}
					echo '</li>';
				}
				echo '</ul>';
			} elseif ( ! empty( $meta['compared_with'] ) ) {
				echo esc_html__( 'Same as the baseline.', 'axle-smoke-test' );
			} else {
				echo esc_html__( 'No problems. This is now the baseline.', 'axle-smoke-test' );
			}
			if ( '' !== $result['thumb_path'] ) {
				$thumb = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'axle-smoke-test/v1/results/' . (int) $result['id'] . '/thumbnail' ) );
				/* translators: %s: page label. */
				echo '<p><img class="ast-thumb" src="' . esc_url( $thumb ) . '" alt="' . esc_attr( sprintf( __( 'Screenshot of %s from the worker', 'axle-smoke-test' ), $label ) ) . '" loading="lazy" width="240"></p>';
			}
			echo '</td>';

			echo '<td>';
			if ( $result['is_baseline'] ) {
				echo esc_html__( 'Baseline', 'axle-smoke-test' );
			} elseif ( Verdict::blocks_baseline( $result ) ) {
				echo '<span class="axle-muted">' . esc_html__( 'Failed, so it cannot be the baseline', 'axle-smoke-test' ) . '</span>';
			} else {
				self::confirm_button(
					'baseline',
					__( 'Accept', 'axle-smoke-test' ),
					array(
						'run'     => (int) $run['id'],
						'url_key' => (string) $result['url_key'],
					),
					__( 'This page, as it is in this run, becomes its baseline in place of the old one. You can undo it right after.', 'axle-smoke-test' ),
					__( 'Replace the baseline', 'axle-smoke-test' ),
					'button button-small',
					/* translators: %s: page label. */
					sprintf( __( 'Accept %s as baseline', 'axle-smoke-test' ), $label )
				);
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	/**
	 * A button that first asks, in place, what will change and whether it can be undone.
	 * It is a details element, so it works without JavaScript; admin.js moves focus into
	 * the question and back.
	 *
	 * @param string $action        Action name without the prefix.
	 * @param string $label         Text of the first button.
	 * @param array  $fields        Hidden fields.
	 * @param string $message       What will change, and whether it can be undone.
	 * @param string $confirm_label Text of the button that does it.
	 * @param string $classes       Classes of the first button.
	 * @param string $aria_label    Accessible name of the first button.
	 */
	public static function confirm_button( string $action, string $label, array $fields, string $message, string $confirm_label, string $classes = 'button', string $aria_label = '' ): void {
		static $count = 0;
		++$count;
		$id = 'ast-confirm-' . $count;

		echo '<details class="ast-confirm"><summary class="' . esc_attr( $classes ) . '"' . ( '' !== $aria_label ? ' aria-label="' . esc_attr( $aria_label ) . '"' : '' ) . '>' . esc_html( $label ) . '</summary>';
		echo '<div class="axle-confirm axle-confirm--danger" role="group" aria-labelledby="' . esc_attr( $id ) . '"><p id="' . esc_attr( $id ) . '">' . esc_html( $message ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'axle_smoke_test_' . $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( 'axle_smoke_test_' . $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		echo '<div class="axle-actions"><button type="submit" class="button axle-button--danger">' . esc_html( $confirm_label ) . '</button> <button type="button" class="button ast-cancel">' . esc_html__( 'Cancel', 'axle-smoke-test' ) . '</button></div>';
		echo '</form></div></details>';
	}

	/**
	 * A small form with one button that posts to admin-post.php.
	 *
	 * @param string $action     Action name without the prefix.
	 * @param string $label      Button text.
	 * @param array  $fields     Hidden fields.
	 * @param string $classes    Button classes.
	 * @param string $aria_label Accessible name, when the text is short.
	 */
	public static function post_button( string $action, string $label, array $fields, string $classes, string $aria_label = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ast-inline-form">';
		wp_nonce_field( 'axle_smoke_test_' . $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( 'axle_smoke_test_' . $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		echo '<button type="submit" class="' . esc_attr( $classes ) . '"' . ( '' !== $aria_label ? ' aria-label="' . esc_attr( $aria_label ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Checks the nonce, then the capability, of a form.
	 *
	 * @param string $action Action name without the prefix.
	 */
	private function verify( string $action ): void {
		check_admin_referer( 'axle_smoke_test_' . $action );
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to use the smoke test.', 'axle-smoke-test' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Back to the screen with a message.
	 *
	 * @param array          $args   Query arguments.
	 * @param \WP_Error|null $error  An error to show.
	 */
	private function back( array $args, ?\WP_Error $error = null ): void {
		if ( $error ) {
			$args['error'] = rawurlencode( $error->get_error_message() );
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Saves the settings form.
	 */
	public function handle_save_settings(): void {
		$this->verify( 'save_settings' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Checked in verify(); every field is sanitised in Settings::sanitize().
		$posted = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array();
		$posted = SettingsView::from_form( (array) $posted );
		$role   = array(
			'on'    => ! empty( $posted['role_checks'] ),
			'role'  => (string) ( $posted['role_check_role'] ?? '' ),
			'pages' => (array) $posted['role_check_pages'],
		);
		// The test user and its settings are handled apart, with their own capability checks.
		unset( $posted['role_checks'], $posted['role_check_role'], $posted['role_check_pages'] );
		$this->settings->update( $posted );
		$result = RoleUser::configure( $this->settings, $role['on'], $role['role'], $role['pages'] );
		$this->back(
			array(
				'tab'  => 'settings',
				'done' => is_wp_error( $result ) ? '' : 'saved',
			),
			is_wp_error( $result ) ? $result : null
		);
	}

	/**
	 * Adds a key URL.
	 */
	public function handle_add_url(): void {
		$this->verify( 'add_url' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$url      = isset( $_POST['url'] ) ? sanitize_text_field( wp_unslash( $_POST['url'] ) ) : '';
		$expected = isset( $_POST['expected'] ) ? Urls::statuses( sanitize_text_field( wp_unslash( $_POST['expected'] ) ) ) : array( 200 );
		$browser  = ! empty( $_POST['browser'] );
		$label    = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		// phpcs:enable
		$added = $this->runner->urls()->add( $url, $expected, $browser, $label );
		$this->back(
			array(
				'tab'  => 'settings',
				'done' => is_wp_error( $added ) ? '' : 'url_added',
			),
			is_wp_error( $added ) ? $added : null
		);
	}

	/**
	 * Removes a key URL.
	 */
	public function handle_remove_url(): void {
		$this->verify( 'remove_url' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$key   = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$entry = $this->runner->urls()->find( $key );
		if ( $entry && 'custom' === $entry['source'] && $this->runner->urls()->remove( $key ) ) {
			self::remember_undo(
				array(
					'type'  => 'url',
					'entry' => $entry,
				)
			);
		}
		$this->back(
			array(
				'tab'  => 'settings',
				'done' => 'url_removed',
			)
		);
	}

	/**
	 * Saves the rules of one key URL.
	 */
	public function handle_save_rules(): void {
		$this->verify( 'save_rules' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in verify(); each line is cleaned in Rules::clean().
		$key   = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$rules = array(
			'must'     => isset( $_POST['must'] ) ? (string) wp_unslash( $_POST['must'] ) : '',
			'must_not' => isset( $_POST['must_not'] ) ? (string) wp_unslash( $_POST['must_not'] ) : '',
		);
		// phpcs:enable
		$saved = $this->runner->urls()->set_rules( $key, $rules );
		$this->back(
			array(
				'tab'  => 'settings',
				'done' => is_wp_error( $saved ) ? '' : 'rules_saved',
			),
			is_wp_error( $saved ) ? $saved : null
		);
	}

	/**
	 * Accepts one finding of the structure check.
	 */
	public function handle_accept_finding(): void {
		$this->verify( 'accept_finding' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$run = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0;
		$key = isset( $_POST['url_key'] ) ? sanitize_key( wp_unslash( $_POST['url_key'] ) ) : '';
		$sig = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : '';
		// phpcs:enable
		$done = $this->runner->accept_finding( $run, $key, $sig );
		if ( ! is_wp_error( $done ) ) {
			self::remember_undo(
				array(
					'type' => 'finding',
					'run'  => $run,
					'key'  => $key,
					'sig'  => $sig,
				)
			);
		}
		$this->back(
			array(
				'run'  => $run,
				'done' => is_wp_error( $done ) ? '' : 'finding_accepted',
			),
			is_wp_error( $done ) ? $done : null
		);
	}

	/**
	 * Adds every suggested page.
	 */
	public function handle_add_suggestions(): void {
		$this->verify( 'add_suggestions' );
		$added = Presets::add( $this->runner->urls() );
		$this->back(
			array(
				'tab'  => 'settings',
				'done' => is_wp_error( $added ) ? '' : 'suggestions',
			),
			is_wp_error( $added ) ? $added : null
		);
	}

	/**
	 * Hides the Get started card for this user.
	 */
	public function handle_dismiss_steps(): void {
		$this->verify( 'dismiss_steps' );
		update_user_meta( get_current_user_id(), self::STEPS_META, 1 );
		$this->back( array( 'done' => 'steps_dismissed' ) );
	}

	/**
	 * Undoes the last removal of a URL or acceptance of a finding.
	 */
	public function handle_undo(): void {
		$this->verify( 'undo' );
		$key  = 'axle_smoke_test_undo_' . get_current_user_id();
		$undo = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $undo ) ) {
			$this->back( array(), new \WP_Error( 'axle_smoke_test_no_undo', __( 'There is nothing to undo any more.', 'axle-smoke-test' ) ) );
		}

		if ( 'url' === ( $undo['type'] ?? '' ) ) {
			$entry = (array) ( $undo['entry'] ?? array() );
			$added = $this->runner->urls()->add( (string) ( $entry['url'] ?? '' ), (array) ( $entry['expected'] ?? array( 200 ) ), ! empty( $entry['browser'] ), (string) ( $entry['label'] ?? '' ), (array) ( $entry['own_rules'] ?? array() ) );
			$this->back(
				array(
					'tab'  => 'settings',
					'done' => is_wp_error( $added ) ? '' : 'url_restored',
				),
				is_wp_error( $added ) ? $added : null
			);
		}

		if ( 'baseline' === ( $undo['type'] ?? '' ) ) {
			$run = (int) ( $undo['run'] ?? 0 );
			$this->runner->undo_baseline( (array) ( $undo['changes'] ?? array() ) );
			$this->back(
				array(
					'run'  => $run,
					'done' => 'baseline_restored',
				)
			);
		}

		$run  = (int) ( $undo['run'] ?? 0 );
		$done = $this->runner->restore_finding( $run, (string) ( $undo['key'] ?? '' ), (string) ( $undo['sig'] ?? '' ) );
		$this->back(
			array(
				'run'  => $run,
				'done' => is_wp_error( $done ) ? '' : 'finding_restored',
			),
			is_wp_error( $done ) ? $done : null
		);
	}

	/**
	 * Accepts a run, or one URL of it, as the baseline.
	 */
	public function handle_baseline(): void {
		$this->verify( 'baseline' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$run = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0;
		$key = isset( $_POST['url_key'] ) ? sanitize_key( wp_unslash( $_POST['url_key'] ) ) : '';
		// phpcs:enable
		$accepted = $this->runner->accept_baseline( $run, $key );
		if ( ! is_wp_error( $accepted ) ) {
			self::remember_undo(
				array(
					'type'    => 'baseline',
					'run'     => $run,
					'changes' => $this->runner->last_baseline_changes(),
				)
			);
		}
		$this->back(
			array(
				'run'  => $run,
				'done' => is_wp_error( $accepted ) ? '' : 'baseline',
			),
			is_wp_error( $accepted ) ? $accepted : null
		);
	}

	/**
	 * Starts the search for the plugin that broke the site.
	 */
	public function handle_find_culprit(): void {
		$this->verify( 'find_culprit' );
		$run     = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$started = $this->culprit->start( $run, get_current_user_id() );
		$this->back(
			array(
				'run'  => $run,
				'done' => is_wp_error( $started ) ? '' : 'culprit_started',
			),
			is_wp_error( $started ) ? $started : null
		);
	}

	/**
	 * Stops the search and puts the new versions back.
	 */
	public function handle_stop_culprit(): void {
		$this->verify( 'stop_culprit' );
		$run     = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$stopped = $this->culprit->abort();
		$this->back(
			array(
				'run'  => $run,
				'done' => is_wp_error( $stopped ) ? '' : 'culprit_stopped',
			),
			is_wp_error( $stopped ) ? $stopped : null
		);
	}

	/**
	 * Accepts that a run lost registrations, as meant.
	 */
	public function handle_accept_capabilities(): void {
		$this->verify( 'accept_capabilities' );
		$run = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$out = Capabilities::accept( $this->runner, $run );
		$this->back(
			array(
				'run'  => $run,
				'done' => is_wp_error( $out ) ? '' : 'capabilities',
			),
			is_wp_error( $out ) ? $out : null
		);
	}

	/**
	 * Rolls back an item.
	 */
	public function handle_rollback(): void {
		$this->verify( 'rollback' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$run  = isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0;
		$item = isset( $_POST['item'] ) ? sanitize_text_field( wp_unslash( $_POST['item'] ) ) : '';
		// phpcs:enable
		$result = $this->rollback->rollback( $run, $item, get_current_user_id(), true );
		if ( is_wp_error( $result ) ) {
			$this->back( array( 'run' => $run ), $result );
		}
		$new = is_array( $result['run'] ?? null ) ? (int) $result['run']['id'] : $run;
		$this->back(
			array(
				'run'  => $new,
				'done' => 'rolled_back',
			)
		);
	}

	/**
	 * Run now, without JavaScript: the server tier only.
	 */
	public function handle_run(): void {
		$this->verify( 'run' );
		$run = $this->runner->start( 'manual', array( 'browser' => false ), get_current_user_id() );
		if ( is_wp_error( $run ) ) {
			$this->back( array(), $run );
		}
		$this->back(
			array(
				'run'  => (int) $run['id'],
				'done' => 'ran',
			)
		);
	}

	/**
	 * Installs or removes the early must-use plugin.
	 */
	public function handle_mu_plugin(): void {
		$this->verify( 'mu_plugin' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		$install = isset( $_POST['do'] ) && 'install' === sanitize_key( wp_unslash( $_POST['do'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in verify().
		if ( $install ) {
			$done = MuPlugin::install();
			$this->back(
				array(
					'tab'  => 'settings',
					'done' => is_wp_error( $done ) ? '' : 'mu_installed',
				),
				is_wp_error( $done ) ? $done : null
			);
		}
		MuPlugin::remove();
		$this->back(
			array(
				'tab'  => 'settings',
				'done' => 'mu_removed',
			)
		);
	}

	/**
	 * Dismisses the failed-run notice.
	 */
	public function handle_dismiss(): void {
		$this->verify( 'dismiss' );
		delete_option( \AryanX\Axle\SmokeTest\Alerts::NOTICE_OPTION );
		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}

	/**
	 * Registers the stylesheet, for this screen and the panel.
	 */
	public static function register_style(): void {
		wp_register_style( 'axle-smoke-test-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
	}

	/**
	 * The size of the backups folder, for the settings screen.
	 *
	 * @return int Bytes.
	 */
	public static function backups_size(): int {
		$size = 0;
		foreach ( Backups::all() as $entry ) {
			$size += (int) $entry['size'];
		}

		return $size;
	}
}

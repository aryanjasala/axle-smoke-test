<?php
/**
 * Network Admin: the latest verdict of every site.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Admin;

use AryanX\Axle\SmokeTest\Doctor;
use AryanX\Axle\SmokeTest\Doctor\Module;
use AryanX\Axle\SmokeTest\Runs;
use AryanX\Axle\SmokeTest\Schema;
use AryanX\Axle\SmokeTest\Service;
use const AryanX\Axle\SmokeTest\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * On multisite, Network Admin > Settings > Smoke Test lists each site's
 * latest run. Each site keeps its own runs, URLs and settings.
 */
final class Network implements Service {

	public const SLUG = 'axle-smoke-test-network';

	/**
	 * The screen's hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Hooks the network menu.
	 */
	public function register(): void {
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( $this, 'menu' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
			add_filter( 'network_admin_plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
		}
	}

	/**
	 * Loads the shared stylesheet on this screen only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function assets( $hook ): void {
		if ( '' !== $this->hook && $hook === $this->hook ) {
			AxleUi::enqueue();
			if ( 'sites' !== self::tab() && Doctor\Plugin::instance() ) {
				Doctor\Plugin::instance()->page()->enqueue();
			}
		}
	}

	/**
	 * A Smoke Test link on the network's Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( 'manage_network_options' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Sites', 'axle-smoke-test' ) . '</a>' );
		}

		return $links;
	}

	/**
	 * The screen URL.
	 *
	 * @param string $tab sites, server or settings.
	 * @return string
	 */
	private static function url( string $tab = 'sites' ): string {
		$url = network_admin_url( 'settings.php?page=' . self::SLUG );

		return 'sites' === $tab ? $url : add_query_arg( 'tab', $tab, $url );
	}

	/**
	 * The tabs: the sites, and the server all of them share.
	 *
	 * @return array<string, string> Label by tab.
	 */
	private static function tabs(): array {
		$tabs = array( 'sites' => __( 'Sites', 'axle-smoke-test' ) );
		if ( Module::visible() ) {
			$tabs['server'] = __( 'Server', 'axle-smoke-test' );
		}
		if ( Doctor\Settings::may_manage_server() ) {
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return isset( self::tabs()[ $tab ] ) ? $tab : 'sites';
	}

	/**
	 * The Help tab, for the server checks.
	 */
	public function help(): void {
		$tab    = self::tab();
		$doctor = Doctor\Plugin::instance();
		if ( 'sites' !== $tab && $doctor ) {
			$doctor->page()->help( 'settings' === $tab );
		}
	}

	/**
	 * Adds the page.
	 */
	public function menu(): void {
		$this->hook = (string) add_submenu_page(
			'settings.php',
			__( 'Smoke Test', 'axle-smoke-test' ),
			__( 'Smoke Test', 'axle-smoke-test' ),
			'manage_network_options',
			self::SLUG,
			array( $this, 'render' )
		);
		if ( '' !== $this->hook ) {
			add_action( 'load-' . $this->hook, array( $this, 'help' ) );
		}
	}

	/**
	 * The latest run of each site.
	 *
	 * @return array[] Each: site ID, name, url, run (or null).
	 */
	public static function latest_per_site(): array {
		$rows  = array();
		$sites = get_sites(
			array(
				'number' => 100,
				'fields' => 'ids',
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			$runs   = new Runs();
			$run    = get_option( Schema::DB_VERSION_OPTION ) ? $runs->latest_finished() : null;
			$rows[] = array(
				'site' => (int) $site_id,
				'name' => (string) get_option( 'blogname' ),
				'url'  => admin_url( 'tools.php?page=' . Page::SLUG ),
				'run'  => $run,
			);
			restore_current_blog();
		}

		return $rows;
	}

	/**
	 * Draws the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see this page.', 'axle-smoke-test' ), '', array( 'response' => 403 ) );
		}

		$tab    = self::tab();
		$doctor = 'sites' !== $tab && Doctor\Plugin::instance() ? Doctor\Plugin::instance()->page() : null;
		echo '<div class="wrap axle-ui ast-wrap' . ( 'sites' !== $tab ? ' ard-wrap' : '' ) . '"><h1 class="wp-heading-inline">' . esc_html__( 'Smoke Test', 'axle-smoke-test' ) . '</h1>';
		if ( $doctor ) {
			$doctor->status();
		}
		echo '<hr class="wp-header-end">';
		Module::message();
		if ( $doctor ) {
			$doctor->message();
		}
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Smoke Test sections', 'axle-smoke-test' ) . '">';
		foreach ( self::tabs() as $id => $label ) {
			printf( '<a href="%s" class="nav-tab%s"%s>%s</a>', esc_url( self::url( $id ) ), $id === $tab ? ' nav-tab-active' : '', $id === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';

		if ( 'server' === $tab ) {
			Module::render();
		} elseif ( 'settings' === $tab ) {
			Module::render_settings();
		} else {
			$this->render_sites();
		}
		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The latest run of each site, as a table.
	 */
	private function render_sites(): void {
		echo '<p class="axle-intro">' . esc_html__( 'The latest smoke test of each site. Open a site\'s Tools > Smoke Test for its runs and settings.', 'axle-smoke-test' ) . '</p>';
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Latest smoke test of each site', 'axle-smoke-test' ) . '"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Site', 'axle-smoke-test' ) . '</th><th scope="col">' . esc_html__( 'Verdict', 'axle-smoke-test' ) . '</th><th scope="col">' . esc_html__( 'When', 'axle-smoke-test' ) . '</th><th scope="col">' . esc_html__( 'Change', 'axle-smoke-test' ) . '</th></tr></thead><tbody>';
		foreach ( self::latest_per_site() as $row ) {
			$run = $row['run'];
			echo '<tr><th scope="row"><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['name'] ) . '</a></th>';
			echo '<td>' . ( $run ? wp_kses( Display::badge( (string) $run['verdict'], (string) $run['status'] ), Display::allowed_html() ) : '<span class="axle-badge axle-badge--neutral">' . esc_html__( 'No runs yet', 'axle-smoke-test' ) . '</span>' ) . '</td>';
			echo '<td>' . ( $run ? wp_kses( Display::time( (string) $run['created_gmt'] ), Display::allowed_html() ) : '' ) . '</td>';
			echo '<td>' . esc_html( $run ? Display::change( $run ) : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}

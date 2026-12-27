<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Admin\ComparePanel;
use AryanX\Axle\SmokeTest\Doctor\Admin\Notice;
use AryanX\Axle\SmokeTest\Doctor\Admin\Page;
use AryanX\Axle\SmokeTest\Doctor\Admin\PageCachePanel;
use AryanX\Axle\SmokeTest\Doctor\Admin\TimelinePanel;
use AryanX\Axle\SmokeTest\Doctor\Checks\Registry;
use AryanX\Axle\SmokeTest\Doctor\Cli\Command;
use AryanX\Axle\SmokeTest\Doctor\Compare\Direct;
use AryanX\Axle\SmokeTest\Doctor\Compare\Library;
use AryanX\Axle\SmokeTest\Doctor\Health\SiteHealth;
use AryanX\Axle\SmokeTest\Doctor\Timing\Confirm;
use AryanX\Axle\SmokeTest\Doctor\Timing\Loader;
use AryanX\Axle\SmokeTest\Doctor\Timing\Markers;
use AryanX\Axle\SmokeTest\Doctor\Timing\TimingAbilities;
use AryanX\Axle\SmokeTest\Doctor\Timing\Timings;
use AryanX\Axle\SmokeTest\Doctor\Timing\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the shared objects once and registers the services.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The checks.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Host detection.
	 *
	 * @var Hosts
	 */
	private Hosts $hosts;

	/**
	 * Fix data.
	 *
	 * @var Fixes
	 */
	private Fixes $fixes;

	/**
	 * Front-end samples.
	 *
	 * @var Sampler
	 */
	private Sampler $sampler;

	/**
	 * Autoloaded options.
	 *
	 * @var Autoload
	 */
	private Autoload $autoload;

	/**
	 * Alerts.
	 *
	 * @var Alerts
	 */
	private Alerts $alerts;

	/**
	 * Snapshots.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * Runs the checks.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Times the key pages.
	 *
	 * @var Timings
	 */
	private Timings $timings;

	/**
	 * Reports kept for comparing.
	 *
	 * @var Library
	 */
	private Library $library;

	/**
	 * The Server tab.
	 *
	 * @var Page
	 */
	private Page $page;

	/**
	 * Starts the server checks. Module calls it on `plugins_loaded`, when they are on.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			Probe::$booted  = microtime( true );
			self::$instance = new self();
			self::$instance->register();
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->settings = new Settings();
		$this->registry = new Registry();
		$this->hosts    = new Hosts( $this->settings );
		$this->fixes    = new Fixes();
		$this->sampler  = new Sampler( $this->settings );
		$this->autoload = new Autoload();
		$this->alerts   = new Alerts( $this->settings );
		$this->history  = new History( $this->alerts );
		$this->library  = new Library();
		$this->timings  = new Timings( $this->settings, $this->alerts );
		$this->runner   = new Runner( $this->settings, $this->registry, $this->hosts, $this->sampler, $this->autoload, new PhpReleases(), $this->history );
	}

	/**
	 * Runs the checks, for other plugins and tests.
	 *
	 * @return Runner
	 */
	public function runner(): Runner {
		return $this->runner;
	}

	/**
	 * Times the key pages, for other plugins and tests.
	 *
	 * @return Timings
	 */
	public function timings(): Timings {
		return $this->timings;
	}

	/**
	 * Reports kept for comparing, for other plugins and tests.
	 *
	 * @return Library
	 */
	public function library(): Library {
		return $this->library;
	}

	/**
	 * Snapshots, for other plugins and tests.
	 *
	 * @return History
	 */
	public function history(): History {
		return $this->history;
	}

	/**
	 * Settings, for other plugins and tests.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * The Server tab, for the screens that show it.
	 *
	 * @return Page
	 */
	public function page(): Page {
		return $this->page;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		Probe::maybe_capture();
		PageCache\Tracer::maybe_start();

		$compare  = new ComparePanel( $this->history, $this->library );
		$cache    = new PageCachePanel( $this->fixes, $this->hosts );
		$confirm  = new Confirm( $this->settings );
		$timeline = new TimelinePanel( $this->timings, $confirm, $this->settings );
		$updates  = new Updates( $this->timings );

		$this->page = new Page( $this->settings, $this->runner, $this->history, $this->fixes, $this->hosts, $this->autoload, $this->alerts, $this->registry, $compare, $cache, $timeline );

		$services = array(
			new Probe(),
			new CronLag(),
			$this->sampler,
			new Rest( $this->runner, $this->history ),
			new Scheduler( $this->runner, $this->timings ),
			$this->page,
			$compare,
			$cache,
			$timeline,
			$this->timings,
			$updates,
			new Markers( $updates ),
			new Loader( $this->settings ),
			new TimingAbilities(),
			new Direct( $this->runner, $this->history ),
			new Notice( $this->alerts ),
			new SiteHealth( $this->runner, $this->history, $this->registry ),
			new Privacy( $this->settings ),
			new Abilities( $this->runner, $this->history, $this->fixes, $this->hosts, $this->registry, $this->library ),
		);

		foreach ( $services as $service ) {
			$service->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-smoke-test doctor', new Command( $this->settings, $this->runner, $this->history, $this->fixes, $this->hosts, $this->autoload, $this->registry, $this->library, $this->timings, $confirm ) );
		}
	}
}

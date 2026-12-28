<?php
/**
 * Site Health tests and debug information.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Health;

use AryanX\Axle\SmokeTest\Doctor\Admin\Page;
use AryanX\Axle\SmokeTest\Doctor\Checks\PageCache;
use AryanX\Axle\SmokeTest\Doctor\Checks\Registry;
use AryanX\Axle\SmokeTest\Doctor\PageCache\Scanner;
use AryanX\Axle\SmokeTest\Doctor\History;
use AryanX\Axle\SmokeTest\Doctor\Result;
use AryanX\Axle\SmokeTest\Doctor\Runner;
use AryanX\Axle\SmokeTest\Service;
use AryanX\Axle\SmokeTest\Doctor\Timing\Timings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the checks that matter most to Tools > Site Health > Status, as
 * axle_smoke_test_doctor_<check> tests, and every value from the latest report
 * to the Info tab. None of them repeats a core test.
 */
final class SiteHealth implements Service {

	/**
	 * Runs the checks.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Snapshots.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * The checks.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Sets up Site Health.
	 *
	 * @param Runner   $runner   Runs the checks.
	 * @param History  $history  Snapshots.
	 * @param Registry $registry The checks.
	 */
	public function __construct( Runner $runner, History $history, Registry $registry ) {
		$this->runner   = $runner;
		$this->history  = $history;
		$this->registry = $registry;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'debug_information' ) );
	}

	/**
	 * Which checks become Site Health tests.
	 *
	 * @return string[]
	 */
	public static function tests(): array {
		$tests = array( 'opcache_coverage', 'opcache_memory', 'opcache_restarts', 'object_cache_roundtrip', 'php_branch', 'php_input_vars', 'cron_mode', 'fs_uploads_php', 'db_version', 'page_cache' );
		if ( version_compare( (string) get_bloginfo( 'version' ), '7.0-alpha', '<' ) ) {
			array_unshift( $tests, 'opcache_enabled' );
		}

		/**
		 * Filters which checks are added to Site Health as tests.
		 *
		 * @param string[] $tests Check IDs.
		 */
		$filtered = (array) apply_filters( 'axle_smoke_test_doctor_site_health_tests', $tests );

		return array_values( array_unique( array_map( 'strval', array_filter( $filtered, 'is_scalar' ) ) ) );
	}

	/**
	 * Adds the checks listed in tests() to Site Health.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_tests( $tests ): array {
		$tests = (array) $tests;
		foreach ( self::tests() as $id ) {
			$check = $this->registry->get( $id );
			if ( ! $check ) {
				continue;
			}
			$tests['direct'][ 'axle_smoke_test_doctor_' . $id ] = array(
				'label' => $check->label(),
				'test'  => function () use ( $id ) {
					return $this->run( $id );
				},
			);
		}

		$tests['direct']['axle_smoke_test_doctor_timing'] = array(
			'label' => __( 'Pages got slower after an update', 'axle-smoke-test' ),
			'test'  => array( $this, 'timing_test' ),
		);

		return $tests;
	}

	/**
	 * Whether the latest timing found a page that got slower, with the updates behind it.
	 * Reads what is stored: it loads no page.
	 *
	 * @return array Site Health result.
	 */
	public function timing_test(): array {
		$run  = Timings::latest();
		$rows = Timings::latest_slowdowns();
		$base = array(
			'badge'   => array(
				'label' => __( 'Performance', 'axle-smoke-test' ),
				'color' => 'orange',
			),
			'actions' => sprintf( '<p><a href="%s">%s</a></p>', esc_url( Page::url( 'compare' ) . '#ard-timeline' ), esc_html__( 'See the timeline in Smoke Test', 'axle-smoke-test' ) ),
			'test'    => 'axle_smoke_test_doctor_timing',
		);

		if ( ! $run ) {
			return array(
				'label'       => __( 'The key pages have not been timed yet', 'axle-smoke-test' ),
				'status'      => 'good',
				'description' => '<p>' . esc_html__( 'Smoke Test times your key pages once a day and after each update, and says which update made one slower.', 'axle-smoke-test' ) . '</p>',
			) + $base;
		}
		if ( ! $rows ) {
			return array(
				'label'       => __( 'No page got slower in the latest timing', 'axle-smoke-test' ),
				'status'      => 'good',
				'description' => '<p>' . esc_html__( 'The server time of the key pages is steady.', 'axle-smoke-test' ) . '</p>',
			) + $base;
		}

		$description = '';
		foreach ( $rows as $row ) {
			$description .= '<p>' . esc_html( (string) $row['summary'] ) . '</p>';
		}

		return array(
			'label'       => (string) $rows[0]['summary'],
			'status'      => 'recommended',
			'description' => $description,
		) + $base;
	}

	/**
	 * Runs one test.
	 *
	 * @param string $id Check ID.
	 * @return array Site Health result.
	 */
	public function run( string $id ): array {
		$check = $this->registry->get( $id );
		if ( 'page_cache' === $id ) {
			// The page cache test sends up to nine requests. Site Health reads the last test, from the daily run or the screen.
			$scan   = Scanner::latest();
			$stored = $scan ? PageCache::from_scan( $scan ) : null;
			$report = array(
				'results' => array(
					$id => $stored ? $stored->to_array() : array(
						'status'  => Result::GOOD,
						'summary' => __( 'The page cache has not been tested yet', 'axle-smoke-test' ),
						'value'   => '',
						'why'     => __( 'The test asks your key pages twice as a visitor and shows whether a cache answers. It runs once a day, and you can run it now from Tools > Smoke Test > Server.', 'axle-smoke-test' ),
					),
				),
			);
		} else {
			$report = $this->runner->run_local(
				array(
					'checks' => array( $id ),
					'save'   => false,
					'source' => 'site-health',
				)
			);
		}
		$result = $report['results'][ $id ] ?? null;
		if ( ! is_array( $result ) ) {
			$result = array(
				'status'  => Result::GOOD,
				/* translators: %s: check name. */
				'summary' => sprintf( __( '%s: does not apply here', 'axle-smoke-test' ), $check ? $check->label() : $id ),
				'value'   => '',
				'why'     => '',
			);
		}

		$status      = in_array( $result['status'], array( Result::CRITICAL, Result::RECOMMENDED ), true ) ? $result['status'] : Result::GOOD;
		$security    = in_array( $id, array( 'php_branch', 'fs_uploads_php', 'db_version', 'php_patch', 'fs_config' ), true );
		$description = '<p>' . esc_html( (string) $result['why'] ) . '</p>';
		if ( '' !== (string) $result['value'] ) {
			/* translators: %s: measured value. */
			$description .= '<p>' . esc_html( sprintf( __( 'Measured: %s', 'axle-smoke-test' ), (string) $result['value'] ) ) . '</p>';
		}

		return array(
			'label'       => (string) $result['summary'],
			'status'      => $status,
			'badge'       => array(
				'label' => $security ? __( 'Security', 'axle-smoke-test' ) : __( 'Performance', 'axle-smoke-test' ),
				'color' => Result::CRITICAL === $status ? 'red' : ( $security ? 'blue' : 'orange' ),
			),
			'description' => $description,
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( Page::url( 'checks' ) . '#ard-check-' . $id ), esc_html__( 'Details and how to fix it in Smoke Test', 'axle-smoke-test' ) ),
			'test'        => 'axle_smoke_test_doctor_' . $id,
		);
	}

	/**
	 * Adds the latest values to Site Health > Info.
	 *
	 * @param array $info Debug information.
	 * @return array
	 */
	public function debug_information( $info ): array {
		$info   = (array) $info;
		$report = $this->history->latest();
		$fields = array();
		if ( $report ) {
			$fields['host'] = array(
				'label' => __( 'Host', 'axle-smoke-test' ),
				'value' => (string) ( $report['host']['label'] ?? '' ),
			);
			$fields['time'] = array(
				'label' => __( 'Last run', 'axle-smoke-test' ),
				'value' => gmdate( 'Y-m-d H:i:s', (int) $report['time'] ) . ' UTC',
				'debug' => (int) $report['time'],
			);
			foreach ( (array) $report['results'] as $id => $result ) {
				$fields[ $id ] = array(
					'label' => (string) $result['label'],
					'value' => Result::status_label( (string) $result['status'] ) . ': ' . ( '' !== (string) $result['value'] ? (string) $result['value'] : (string) $result['summary'] ),
					'debug' => (string) $result['status'] . ': ' . (string) $result['value'],
				);
			}
		} else {
			$fields['none'] = array(
				'label' => __( 'Last run', 'axle-smoke-test' ),
				'value' => __( 'The checks have not run yet.', 'axle-smoke-test' ),
			);
		}

		$info['axle-smoke-test-doctor'] = array(
			'label'  => __( 'Axle Smoke Test: server checks', 'axle-smoke-test' ),
			'fields' => $fields,
		);

		return $info;
	}
}

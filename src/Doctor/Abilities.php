<?php
/**
 * Abilities: run the checks and read the report from AI agents and the REST API.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor;

use AryanX\Axle\SmokeTest\Doctor\Checks\PageCache;
use AryanX\Axle\SmokeTest\Doctor\Checks\Registry;
use AryanX\Axle\SmokeTest\Doctor\PageCache\Scanner;
use AryanX\Axle\SmokeTest\Doctor\Compare\Comparer;
use AryanX\Axle\SmokeTest\Doctor\Compare\Exporter;
use AryanX\Axle\SmokeTest\Doctor\Compare\Importer;
use AryanX\Axle\SmokeTest\Doctor\Compare\Library;
use WP_Error;
use AryanX\Axle\SmokeTest\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Smoke Test's abilities on WordPress 6.9 and later. On older
 * WordPress nothing here runs.
 *
 * All of them are read-only: run-checks only stores the snapshot of a full run.
 * Nothing here changes site settings; turning autoload off is the screen's and
 * WP-CLI's job.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-smoke-test';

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
	 * Fix data.
	 *
	 * @var Fixes
	 */
	private Fixes $fixes;

	/**
	 * Host detection.
	 *
	 * @var Hosts
	 */
	private Hosts $hosts;

	/**
	 * The checks.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Kept reports from other sites.
	 *
	 * @var Library
	 */
	private Library $library;

	/**
	 * Sets up the abilities.
	 *
	 * @param Runner   $runner   Runs the checks.
	 * @param History  $history  Snapshots.
	 * @param Fixes    $fixes    Fix data.
	 * @param Hosts    $hosts    Host detection.
	 * @param Registry $registry The checks.
	 * @param Library  $library  Kept reports from other sites.
	 */
	public function __construct( Runner $runner, History $history, Fixes $fixes, Hosts $hosts, Registry $registry, Library $library ) {
		$this->runner   = $runner;
		$this->history  = $history;
		$this->fixes    = $fixes;
		$this->hosts    = $hosts;
		$this->registry = $registry;
		$this->library  = $library;
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the Axle Smoke Test category the abilities belong to.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Axle Smoke Test', 'axle-smoke-test' ),
				'description' => __( 'Check the server the site runs on (OPcache, object cache, PHP, database, cron, files) and get the fix for each problem.', 'axle-smoke-test' ),
			)
		);
	}

	/**
	 * Whether the current user may use the abilities.
	 *
	 * @return bool
	 */
	public static function can(): bool {
		return current_user_can( Settings::capability() );
	}

	/**
	 * Registers the 8 abilities, from run-checks to compare-reports.
	 */
	public function register_abilities(): void {
		$report   = $this->report_schema();
		$readonly = array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);

		$this->ability(
			'run-checks',
			__( 'Run runtime checks', 'axle-smoke-test' ),
			__( 'Runs the runtime checks inside a web request and returns each result: status (good, recommended, critical, info), the measured value, what it should be and details. A full run is stored as a snapshot; nothing else changes.', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'checks' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Only these check IDs, such as opcache_coverage. Empty for every check.', 'axle-smoke-test' ),
					),
					'group'  => array(
						'type'        => 'string',
						'enum'        => array_merge( array( '' ), array_keys( Registry::groups() ) ),
						'description' => __( 'Only this group.', 'axle-smoke-test' ),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			$report,
			array( $this, 'run_checks' ),
			$readonly
		);

		$this->ability(
			'get-report',
			__( 'Get the latest runtime report', 'axle-smoke-test' ),
			__( 'The latest stored report: when it ran, the host, counts per status and every result. Empty results when the checks have not run yet.', 'axle-smoke-test' ),
			array(),
			$report,
			array( $this, 'get_report' ),
			$readonly
		);

		$this->ability(
			'list-slow-queries',
			__( 'List slow queries', 'axle-smoke-test' ),
			__( 'Queries measured on the key pages in the latest run, grouped by shape with values taken out, slowest total first, with the component that sent them.', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 50,
						'default' => 10,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'threshold_ms' => array( 'type' => 'number' ),
					'pages'        => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'queries'      => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'sql'       => array( 'type' => 'string' ),
								'component' => array( 'type' => 'string' ),
								'calls'     => array( 'type' => 'integer' ),
								'total_ms'  => array( 'type' => 'number' ),
								'max_ms'    => array( 'type' => 'number' ),
							),
						),
					),
				),
			),
			array( $this, 'list_slow_queries' ),
			$readonly
		);

		$this->ability(
			'get-page-cache',
			__( 'Find what keeps the page cache from working', 'axle-smoke-test' ),
			__( 'Asks the home page, the latest post and a page twice as a visitor and reports whether a cache answered, and what stops one: cookies, no-store, Vary: Cookie, a PHP session or a nocache call. Names a plugin or theme only when the trace could. Without refresh it returns the last test.', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'refresh' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Run the test now. It sends up to nine requests to this site.', 'axle-smoke-test' ),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'tested' => array( 'type' => 'boolean' ),
					'time'   => array( 'type' => 'integer' ),
					'status' => array( 'type' => 'string' ),
					'result' => array( 'type' => 'string' ),
					'value'  => array( 'type' => 'string' ),
					'found'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'pages'  => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'url'       => array( 'type' => 'string' ),
								'status'    => array( 'type' => 'integer' ),
								'answered'  => array( 'type' => 'string' ),
								'by'        => array( 'type' => 'string' ),
								'first_ms'  => array( 'type' => 'integer' ),
								'second_ms' => array( 'type' => 'integer' ),
								'stops'     => array( 'type' => 'string' ),
								'via'       => array( 'type' => 'string' ),
								'error'     => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			array( $this, 'get_page_cache' ),
			$readonly
		);

		$this->ability(
			'get-fix',
			__( 'Get the fix for a check', 'axle-smoke-test' ),
			__( 'How to fix a check on a host: the setting, where to change it, the steps, and a support ticket filled in with the latest measured values.', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'check' => array(
						'type'        => 'string',
						'description' => __( 'Check ID, such as opcache_coverage.', 'axle-smoke-test' ),
					),
					'host'  => array(
						'type'        => 'string',
						'description' => __( 'Host ID, such as pressable. Default: the detected host.', 'axle-smoke-test' ),
					),
				),
				'required'             => array( 'check' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'check'   => array( 'type' => 'string' ),
					'host'    => array( 'type' => 'string' ),
					'setting' => array( 'type' => 'string' ),
					'where'   => array( 'type' => 'string' ),
					'steps'   => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'ticket'  => array( 'type' => 'string' ),
				),
			),
			array( $this, 'get_fix' ),
			$readonly
		);

		$this->ability(
			'export-report',
			__( 'Export the runtime report', 'axle-smoke-test' ),
			__( 'The latest report as a portable document for comparing with another site: every check, and the PHP, OPcache and WordPress settings. Paths, hostnames, email addresses and IP addresses are replaced. Empty results when the checks have not run yet.', 'axle-smoke-test' ),
			array(),
			$this->document_schema(),
			array( $this, 'export_report' ),
			$readonly
		);

		$this->ability(
			'list-imported-reports',
			__( 'List imported reports', 'axle-smoke-test' ),
			__( 'The reports from other sites kept on this site for comparing: ID, name, when they were added and how.', 'axle-smoke-test' ),
			array(),
			array(
				'type'       => 'object',
				'properties' => array(
					'reports' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'     => array( 'type' => 'string' ),
								'name'   => array( 'type' => 'string' ),
								'added'  => array( 'type' => 'integer' ),
								'source' => array( 'type' => 'string' ),
								'host'   => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			array( $this, 'list_imported_reports' ),
			$readonly
		);

		$this->ability(
			'compare-reports',
			__( 'Compare this site with another report', 'axle-smoke-test' ),
			__( 'Puts the latest report of this site next to a report from another site and lists what differs, worst first, with what each difference means. Give the ID of an imported report, or the report itself. Nothing is stored.', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'import_id' => array(
						'type'        => 'string',
						'description' => __( 'ID of an imported report, from list-imported-reports.', 'axle-smoke-test' ),
					),
					'report'    => array(
						'type'        => 'object',
						'description' => __( 'A report exported by another site, as data.', 'axle-smoke-test' ),
					),
					'all'       => array(
						'type'        => 'boolean',
						'description' => __( 'Also list the rows that are identical.', 'axle-smoke-test' ),
					),
				),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'other'  => array( 'type' => 'string' ),
					'counts' => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'integer' ),
					),
					'rows'   => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'type'    => array( 'type' => 'string' ),
								'key'     => array( 'type' => 'string' ),
								'label'   => array( 'type' => 'string' ),
								'state'   => array( 'type' => 'string' ),
								'here'    => array( 'type' => 'string' ),
								'there'   => array( 'type' => 'string' ),
								'meaning' => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			array( $this, 'compare_reports' ),
			$readonly
		);
	}

	/**
	 * Runs the checks the run-checks ability asks for and returns the report.
	 *
	 * @param array|null $input checks, group.
	 * @return array
	 */
	public function run_checks( $input = null ): array {
		$input = (array) $input;

		return self::shape(
			$this->runner->run(
				array(
					'checks' => array_map( 'strval', (array) ( $input['checks'] ?? array() ) ),
					'group'  => (string) ( $input['group'] ?? '' ),
					'source' => 'ability',
				)
			)
		);
	}

	/**
	 * The latest report.
	 *
	 * @return array
	 */
	public function get_report(): array {
		$report = $this->history->latest();

		return $report ? self::shape( $report ) : array(
			'time'    => 0,
			'host'    => (string) $this->hosts->current()['label'],
			'sapi'    => '',
			'counts'  => Runner::counts( array() ),
			'results' => array(),
		);
	}

	/**
	 * Slow queries from the latest report.
	 *
	 * @param array|null $input limit.
	 * @return array
	 */
	public function list_slow_queries( $input = null ): array {
		$input  = (array) $input;
		$limit  = max( 1, min( 50, (int) ( $input['limit'] ?? 10 ) ) );
		$report = $this->history->latest();
		$slow   = is_array( $report ) ? (array) ( $report['slow_queries'] ?? array() ) : array();
		$rows   = array();
		foreach ( array_slice( (array) ( $slow['digests'] ?? array() ), 0, $limit ) as $digest ) {
			$rows[] = array(
				'sql'       => (string) $digest['sql'],
				'component' => (string) $digest['component'],
				'calls'     => (int) $digest['calls'],
				'total_ms'  => (float) $digest['total_ms'],
				'max_ms'    => (float) $digest['max_ms'],
			);
		}

		return array(
			'threshold_ms' => (float) ( $slow['threshold_ms'] ?? Settings::slow_query_ms() ),
			'pages'        => array_map( 'strval', (array) ( $slow['probed'] ?? array() ) ),
			'queries'      => $rows,
		);
	}

	/**
	 * The page cache test: the last one, or a new one.
	 *
	 * @param array|null $input refresh.
	 * @return array
	 */
	public function get_page_cache( $input = null ): array {
		$input = (array) $input;
		$scan  = ! empty( $input['refresh'] ) ? Scanner::scan() : Scanner::latest();
		if ( ! $scan ) {
			return array(
				'tested' => false,
				'time'   => 0,
				'status' => Result::INFO,
				'result' => __( 'The page cache has not been tested yet.', 'axle-smoke-test' ),
				'value'  => '',
				'found'  => array(),
				'pages'  => array(),
			);
		}

		$result = PageCache::from_scan( $scan );

		return array(
			'tested' => true,
			'time'   => (int) $scan['time'],
			'status' => $result ? $result->status : Result::INFO,
			'result' => $result ? $result->summary : '',
			'value'  => $result ? $result->value : '',
			'found'  => $result ? $result->details : array(),
			'pages'  => Scanner::rows( $scan ),
		);
	}

	/**
	 * The fix for a check.
	 *
	 * @param array|null $input check, host.
	 * @return array|WP_Error
	 */
	public function get_fix( $input = null ) {
		$input = (array) $input;
		$check = sanitize_key( (string) ( $input['check'] ?? '' ) );
		$host  = self::host( $this->hosts->current(), (string) ( $input['host'] ?? '' ) );
		$fix   = $this->fixes->get( $check, $host );
		if ( ! $fix ) {
			/* translators: %s: check ID. */
			return new WP_Error( 'axle_smoke_test_doctor_no_fix', sprintf( __( 'There is no fix for "%s".', 'axle-smoke-test' ), $check ), array( 'status' => 404 ) );
		}

		$report = $this->history->latest();
		$result = $report['results'][ $check ] ?? null;
		if ( ! is_array( $result ) ) {
			$known  = $this->registry->get( $check );
			$result = array(
				'id'    => $check,
				'label' => $known ? $known->label() : $check,
			);
		}

		return array(
			'check'   => $check,
			'host'    => (string) $host['label'],
			'setting' => $fix['setting'],
			'where'   => $fix['where'],
			'steps'   => array_map(
				static function ( $step ) {
					return str_replace( '{site}', home_url( '/' ), $step );
				},
				$fix['steps']
			),
			'ticket'  => $this->fixes->ticket( $result, $host ),
		);
	}

	/**
	 * This site's report as a portable document.
	 *
	 * @return array
	 */
	public function export_report(): array {
		$report = $this->history->latest();
		if ( ! $report ) {
			return array(
				'format'   => Exporter::FORMAT,
				'version'  => Exporter::VERSION,
				'time'     => 0,
				'results'  => (object) array(),
				'settings' => (object) array(),
			);
		}

		return Exporter::publish( $report, 'ability' );
	}

	/**
	 * The kept reports.
	 *
	 * @return array
	 */
	public function list_imported_reports(): array {
		$rows = array();
		foreach ( $this->library->all() as $item ) {
			$rows[] = array(
				'id'     => (string) $item['id'],
				'name'   => (string) $item['name'],
				'added'  => (int) $item['added'],
				'source' => (string) $item['source'],
				'host'   => (string) ( $item['report']['host']['label'] ?? '' ),
			);
		}

		return array( 'reports' => $rows );
	}

	/**
	 * Compares this site with another report.
	 *
	 * @param array|null $input import_id or report, and all.
	 * @return array|WP_Error
	 */
	public function compare_reports( $input = null ) {
		$input  = (array) $input;
		$latest = $this->history->latest();
		if ( ! $latest ) {
			return new WP_Error( 'axle_smoke_test_doctor_no_report', __( 'Run the checks on this site first.', 'axle-smoke-test' ), array( 'status' => 409 ) );
		}

		$name = __( 'Other site', 'axle-smoke-test' );
		if ( ! empty( $input['import_id'] ) ) {
			$item = $this->library->get( sanitize_key( (string) $input['import_id'] ) );
			if ( ! $item ) {
				return new WP_Error( 'axle_smoke_test_doctor_no_import', __( 'There is no imported report with that ID.', 'axle-smoke-test' ), array( 'status' => 404 ) );
			}
			$other = (array) $item['report'];
			$name  = (string) $item['name'];
		} elseif ( isset( $input['report'] ) && is_array( $input['report'] ) ) {
			$other = Importer::parse( (string) wp_json_encode( $input['report'] ) );
			if ( is_wp_error( $other ) ) {
				return new WP_Error( $other->get_error_code(), $other->get_error_message(), array( 'status' => 400 ) );
			}
		} else {
			return new WP_Error( 'axle_smoke_test_doctor_nothing_to_compare', __( 'Give an import_id or a report.', 'axle-smoke-test' ), array( 'status' => 400 ) );
		}

		$here   = __( 'This site', 'axle-smoke-test' );
		$result = Comparer::compare( Exporter::build( $latest ), $other, $here, $name );
		$all    = ! empty( $input['all'] );
		$rows   = array();
		foreach ( $result['rows'] as $row ) {
			if ( ! $all && Comparer::SAME === $row['state'] ) {
				continue;
			}
			$rows[] = array(
				'type'    => (string) $row['type'],
				'key'     => (string) $row['key'],
				'label'   => (string) $row['label'],
				'state'   => (string) $row['state'],
				'here'    => self::side( $row['a'] ),
				'there'   => self::side( $row['b'] ),
				'meaning' => (string) $row['meaning'],
			);
		}

		return array(
			'other'  => $name,
			'counts' => $result['counts'],
			'rows'   => $rows,
		);
	}

	/**
	 * One side of a compared row, as text.
	 *
	 * @param array|null $side Result or setting.
	 * @return string
	 */
	private static function side( ?array $side ): string {
		if ( null === $side ) {
			return '';
		}
		$value = (string) ( $side['value'] ?? '' );

		return isset( $side['status'] ) ? trim( (string) $side['status'] . ': ' . $value, ': ' ) : $value;
	}

	/**
	 * Output schema of a portable report.
	 *
	 * @return array
	 */
	private function document_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'format'         => array( 'type' => 'string' ),
				'version'        => array( 'type' => 'integer' ),
				'plugin_version' => array( 'type' => 'string' ),
				'exported'       => array( 'type' => 'integer' ),
				'time'           => array( 'type' => 'integer' ),
				'sapi'           => array( 'type' => 'string' ),
				'host'           => array( 'type' => 'object' ),
				'counts'         => array( 'type' => 'object' ),
				'results'        => array( 'type' => 'object' ),
				'settings'       => array( 'type' => 'object' ),
			),
		);
	}

	/**
	 * The detected host, or another one by ID.
	 *
	 * @param array  $detected The detected host.
	 * @param string $id       Host ID. Empty for the detected one.
	 * @return array
	 */
	public static function host( array $detected, string $id ): array {
		$id     = sanitize_key( $id );
		$labels = Hosts::labels();
		if ( '' === $id || ! isset( $labels[ $id ] ) ) {
			return $detected;
		}
		$detectors = Hosts::detectors();

		return array(
			'id'     => $id,
			'label'  => $labels[ $id ],
			'type'   => (string) ( $detectors[ $id ]['type'] ?? 'server' ),
			'server' => in_array( $id, array( 'apache', 'nginx', 'litespeed' ), true ) ? $id : (string) ( $detected['server'] ?? '' ),
		);
	}

	/**
	 * A report shaped for the output schema.
	 *
	 * @param array $report The report.
	 * @return array
	 */
	public static function shape( array $report ): array {
		$results = array();
		foreach ( (array) ( $report['results'] ?? array() ) as $result ) {
			$results[] = array(
				'id'       => (string) $result['id'],
				'group'    => (string) $result['group'],
				'label'    => (string) $result['label'],
				'status'   => (string) $result['status'],
				'summary'  => (string) $result['summary'],
				'value'    => (string) $result['value'],
				'expected' => (string) $result['expected'],
				'details'  => array_map( 'strval', (array) $result['details'] ),
				'inferred' => ! empty( $result['inferred'] ),
			);
		}

		$shaped = array(
			'time'    => (int) ( $report['time'] ?? 0 ),
			'host'    => (string) ( $report['host']['label'] ?? '' ),
			'sapi'    => (string) ( $report['sapi'] ?? '' ),
			'counts'  => (array) ( $report['counts'] ?? Runner::counts( array() ) ),
			'results' => $results,
		);
		if ( ! empty( $report['probe_error'] ) ) {
			$shaped['probe_error'] = (string) $report['probe_error'];
		}

		return $shaped;
	}

	/**
	 * Output schema of a report.
	 *
	 * @return array
	 */
	private function report_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'time'        => array(
					'type'        => 'integer',
					'description' => 'Unix time of the run. 0 when the checks have not run yet.',
				),
				'host'        => array( 'type' => 'string' ),
				'sapi'        => array(
					'type'        => 'string',
					'description' => 'web when the checks ran in the web server, cli when the probe failed and they ran in WP-CLI.',
				),
				'probe_error' => array( 'type' => 'string' ),
				'counts'      => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'integer' ),
				),
				'results'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'       => array( 'type' => 'string' ),
							'group'    => array( 'type' => 'string' ),
							'label'    => array( 'type' => 'string' ),
							'status'   => array(
								'type' => 'string',
								'enum' => Result::statuses(),
							),
							'summary'  => array( 'type' => 'string' ),
							'value'    => array( 'type' => 'string' ),
							'expected' => array( 'type' => 'string' ),
							'details'  => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'inferred' => array( 'type' => 'boolean' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Registers one ability in the category, public for MCP.
	 *
	 * @param string   $name        Name after the slash.
	 * @param string   $label       Label.
	 * @param string   $description What it does.
	 * @param array    $input       Input schema. Empty for none.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, array $annotations ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'output_schema'       => $output,
			'execute_callback'    => $execute,
			'permission_callback' => array( self::class, 'can' ),
			'meta'                => array(
				'annotations'  => $annotations,
				'show_in_rest' => true,
				// Clients such as the MCP adapter only list abilities marked public:
				// `public` from WordPress 7.1, `mcp.public` for the adapter on 6.9 and 7.0.
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			),
		);
		if ( $input ) {
			$args['input_schema'] = $input;
		}

		wp_register_ability( self::CATEGORY . '/doctor-' . $name, $args );
	}
}

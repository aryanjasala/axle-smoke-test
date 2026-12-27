<?php
/**
 * Ability for page timings: read what is stored.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Timing;

use AryanX\Axle\SmokeTest\Doctor\Abilities;
use AryanX\Axle\SmokeTest\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Registers get-timings (read only) on WordPress 6.9 and later, in the
 * category Abilities registers. Timing the pages and confirming an update load
 * pages from the server and store the result, so they stay on the screen and
 * in WP-CLI.
 */
final class TimingAbilities implements Service {

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( function_exists( 'wp_register_ability' ) ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		}
	}

	/**
	 * Registers the get-timings ability.
	 */
	public function register_abilities(): void {
		$timing = array(
			'type'       => 'object',
			'properties' => array(
				'runs'      => array(
					'type'        => 'array',
					'description' => __( 'Timing runs, newest first: id, time, source, pages (path to label, median, status, cached), updates, regressions.', 'axle-smoke-test' ),
				),
				'slowdowns' => array(
					'type'        => 'array',
					'description' => __( 'Pages that got slower in the latest run: label, before, after, delta, percent, updates and a sentence naming the updates.', 'axle-smoke-test' ),
				),
				'updates'   => array(
					'type'        => 'array',
					'description' => __( 'Updates logged, newest first: id, time, type, name, from, to.', 'axle-smoke-test' ),
				),
			),
		);

		$this->ability(
			'get-timings',
			__( 'Get page timings and updates', 'axle-smoke-test' ),
			__( 'The server time of the key pages from each timing run, the pages that got slower in the latest run, and the updates logged. Reads what is stored; loads nothing.', 'axle-smoke-test' ),
			array(),
			$timing,
			array( $this, 'get_timings' ),
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			array( Abilities::class, 'can' )
		);
	}

	/**
	 * Reads what is stored.
	 *
	 * @return array
	 */
	public function get_timings(): array {
		return array(
			'runs'      => array_reverse( Timings::all() ),
			'slowdowns' => Timings::latest_slowdowns(),
			'updates'   => array_reverse( Updates::all() ),
		);
	}

	/**
	 * Registers one ability, public for MCP.
	 *
	 * @param string   $name        Name after the slash.
	 * @param string   $label       Label.
	 * @param string   $description What it does.
	 * @param array    $input       Input schema. Empty for none.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 * @param callable $permission  Permission callback.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, array $annotations, callable $permission ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => Abilities::CATEGORY,
			'output_schema'       => $output,
			'execute_callback'    => $execute,
			'permission_callback' => $permission,
			'meta'                => array(
				'annotations'  => $annotations,
				'show_in_rest' => true,
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			),
		);
		if ( $input ) {
			$args['input_schema'] = $input;
		}

		wp_register_ability( Abilities::CATEGORY . '/doctor-' . $name, $args );
	}
}

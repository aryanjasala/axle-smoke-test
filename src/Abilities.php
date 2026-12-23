<?php
/**
 * Abilities for agents and other tools (WordPress 6.9+).
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Axle Smoke Test's abilities. All are read-only: list and read runs,
 * list the key URLs and suggestions, and read the coverage and the checks as a
 * role. Running a check, accepting a baseline and rolling back stay on the
 * screen, WP-CLI and the REST API. Each ability needs the same capability as
 * the screen.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-smoke-test';

	/**
	 * The runner.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Sets up the abilities.
	 *
	 * @param Runner $runner The runner.
	 */
	public function __construct( Runner $runner ) {
		$this->runner = $runner;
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
				'description' => __( 'Read the verdicts, key pages, coverage and checks of Smoke Test. Read-only.', 'axle-smoke-test' ),
			)
		);
	}

	/**
	 * Whether the current user may use the abilities.
	 *
	 * @return bool
	 */
	public function can(): bool {
		return current_user_can( Settings::capability() );
	}

	/**
	 * Registers the six read-only abilities, from list-runs to get-role-checks.
	 */
	public function register_abilities(): void {
		$run = self::run_schema();
		$can = array( $this, 'can' );

		$this->ability(
			'list-runs',
			__( 'List smoke test runs', 'axle-smoke-test' ),
			__( 'Runs newest first, with trigger, change, verdict and counts.', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'verdict' => array(
						'type' => 'string',
						'enum' => array( 'red', 'amber', 'green' ),
					),
					'limit'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'  => 'array',
				'items' => $run,
			),
			array( $this, 'list_runs' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-run',
			__( 'Get a smoke test run', 'axle-smoke-test' ),
			__( 'One run with every result: per URL and tier the verdict, status, timing and the reasons (PHP errors, JavaScript errors, missing files, layout and text changes, each with the plugin or theme blamed).', 'axle-smoke-test' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			$run,
			array( $this, 'get_run' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'list-urls',
			__( 'List key URLs', 'axle-smoke-test' ),
			__( 'The URLs each run checks, with their key, expected statuses and whether the browser tier checks them.', 'axle-smoke-test' ),
			array(),
			array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'key'      => array( 'type' => 'string' ),
						'label'    => array( 'type' => 'string' ),
						'url'      => array( 'type' => 'string' ),
						'expected' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'browser'  => array( 'type' => 'boolean' ),
						'source'   => array( 'type' => 'string' ),
						'rules'    => array(
							'type'        => 'object',
							'description' => 'The rules every run checks: must and must_not, lists of text or CSS selectors.',
						),
					),
				),
			),
			array( $this, 'list_urls' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$rule_list = array(
			'type'  => 'array',
			'items' => array(
				'type'      => 'string',
				'maxLength' => 300,
			),
		);
		$this->ability(
			'list-suggestions',
			__( 'List suggested key URLs', 'axle-smoke-test' ),
			__( 'Pages a shop or a multilingual site depends on that are not key URLs yet: shop, product, cart, checkout and account pages, and the home page of each language, with the rules each should meet.', 'axle-smoke-test' ),
			array(),
			array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			array( $this, 'list_suggestions' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-coverage',
			__( 'Get what the coverage check covers', 'axle-smoke-test' ),
			__( 'How many pages the coverage check opens after the key URLs, and how many block types, shortcodes and templates they cover. Nothing changes.', 'axle-smoke-test' ),
			array(),
			array( 'type' => 'object' ),
			array( $this, 'get_coverage' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-role-checks',
			__( 'Get the checks as a role', 'axle-smoke-test' ),
			__( 'Whether pages are checked as a test user with a role, which role and which pages. Nothing changes.', 'axle-smoke-test' ),
			array(),
			array( 'type' => 'object' ),
			array( $this, 'get_role_checks' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/**
	 * Reads the coverage set.
	 *
	 * @return array pages, blocks, shortcodes, templates, scanned, scanning, enabled.
	 */
	public function get_coverage(): array {
		$coverage = $this->runner->coverage();

		return $coverage ? $coverage->summary() + array( 'enabled' => $coverage->enabled() ) : array( 'enabled' => false );
	}

	/**
	 * Reads the checks as a role.
	 *
	 * @return array
	 */
	public function get_role_checks(): array {
		$settings = $this->runner->settings();

		return array(
			'enabled' => (bool) $settings->get( 'role_checks' ),
			'role'    => (string) $settings->get( 'role_check_role' ),
			'pages'   => (array) $settings->get( 'role_check_pages' ),
			'users'   => count( RoleUser::ids() ),
		);
	}

	/**
	 * Suggested key URLs.
	 *
	 * @return array
	 */
	public function list_suggestions(): array {
		return Presets::suggestions( $this->runner->urls() );
	}

	/**
	 * Runs the list-runs ability.
	 *
	 * @param array|null $input verdict, limit.
	 * @return array
	 */
	public function list_runs( $input = null ): array {
		$input = (array) $input;

		return $this->runner->runs()->list(
			array(
				'verdict'  => (string) ( $input['verdict'] ?? '' ),
				'per_page' => (int) ( $input['limit'] ?? 20 ),
			)
		);
	}

	/**
	 * One run with its results.
	 *
	 * @param array|null $input id.
	 * @return array|\WP_Error
	 */
	public function get_run( $input = null ) {
		$id  = (int) ( ( (array) $input )['id'] ?? 0 );
		$run = $this->runner->runs()->get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'axle_smoke_test_not_found', __( 'No such run.', 'axle-smoke-test' ) );
		}
		$run['results'] = $this->runner->runs()->results( $id );

		return $run;
	}

	/**
	 * The key URLs.
	 *
	 * @return array
	 */
	public function list_urls(): array {
		return $this->runner->urls()->all();
	}

	/**
	 * Output schema of a run.
	 *
	 * @return array
	 */
	private static function run_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'           => array( 'type' => 'integer' ),
				'created_gmt'  => array( 'type' => 'string' ),
				'trigger_type' => array( 'type' => 'string' ),
				'status'       => array(
					'type' => 'string',
					'enum' => Runs::STATUSES,
				),
				'verdict'      => array(
					'type'        => 'string',
					'description' => 'red, amber, green, or empty before the first tier finishes.',
				),
				'context'      => array( 'type' => 'object' ),
				'summary'      => array( 'type' => 'object' ),
				'results'      => array( 'type' => 'array' ),
			),
		);
	}

	/**
	 * Registers one ability.
	 *
	 * @param string   $name        Name without the category.
	 * @param string   $label       Label.
	 * @param string   $description Description.
	 * @param array    $input       Input schema, empty for none.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Callback.
	 * @param callable $permission  Permission check.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $annotations ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'output_schema'       => $output,
			'execute_callback'    => $execute,
			'permission_callback' => $permission,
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

		wp_register_ability( self::CATEGORY . '/' . $name, $args );
	}
}

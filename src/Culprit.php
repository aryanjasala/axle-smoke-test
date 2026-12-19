<?php
/**
 * Finds which of several updated plugins broke the site.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * A batch update turns a run red and nothing names the plugin. This puts the
 * old files of half of the updated items back, runs the smoke test, and keeps
 * the half that holds the culprit, until one is left. Every step is a real
 * rollback from the backups made before the update, and the new files are
 * zipped first, so the end state is always the updated site, with the answer
 * written on the run. Assumes one culprit.
 *
 * One step runs per WP-Cron event, or all at once from WP-CLI. The state
 * lives in one option. A person or a stale timer can end it at any time, and
 * both put the new versions back.
 */
class Culprit implements Service {

	public const OPTION = 'axle_smoke_test_culprit';
	public const HOOK   = 'axle_smoke_test_culprit_step';

	/** Seconds without a step after which the search is given up and undone. */
	private const STALE = 1800;

	/**
	 * Runner.
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Rollback.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * Sets up the service.
	 *
	 * @param Runner   $runner   Runner.
	 * @param Rollback $rollback Rollback.
	 */
	public function __construct( Runner $runner, Rollback $rollback ) {
		$this->runner   = $runner;
		$this->rollback = $rollback;
	}

	/**
	 * Hooks the step event.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'step' ) );
	}

	/**
	 * The stored search, or an empty array.
	 *
	 * @return array
	 */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether a search is running now.
	 *
	 * @return bool
	 */
	public static function busy(): bool {
		$state = self::state();
		return 'working' === ( $state['status'] ?? '' ) && (int) ( $state['beat'] ?? 0 ) > time() - self::STALE;
	}

	/**
	 * Saves the state.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Starts a search for a run that updated several plugins or themes.
	 *
	 * @param int $run_id  The red or amber run.
	 * @param int $user_id Who asked, 0 for the command line.
	 * @return array|\WP_Error The state.
	 */
	public function start( int $run_id, int $user_id = 0 ) {
		$stored = self::state();
		if ( 'working' === ( $stored['status'] ?? '' ) ) {
			if ( self::busy() ) {
				return new \WP_Error( 'axle_smoke_test_culprit_busy', __( 'A search for the culprit is already running.', 'axle-smoke-test' ), array( 'status' => 409 ) );
			}
			$this->end( $stored, 'interrupted' );
		}
		if ( Family::frozen() ) {
			return new \WP_Error( 'axle_smoke_test_frozen', __( 'The site is in read-only mode (Axle Read-Only Mode). Unfreeze it first.', 'axle-smoke-test' ), array( 'status' => 423 ) );
		}

		$run = $this->runner->runs()->get( $run_id );
		if ( ! $run || ! in_array( $run['verdict'], array( Verdict::RED, Verdict::AMBER ), true ) || 'rollback' === $run['trigger_type'] ) {
			return new \WP_Error( 'axle_smoke_test_culprit_run', __( 'Only a red or amber run after an update can be searched.', 'axle-smoke-test' ), array( 'status' => 409 ) );
		}

		$items = array();
		foreach ( $this->rollback->candidates( $run ) as $candidate ) {
			if ( $user_id > 0 && ! Rollback::may_roll_back( $candidate, $user_id ) ) {
				return new \WP_Error( 'axle_smoke_test_forbidden', __( 'You are not allowed to change every plugin or theme in this update.', 'axle-smoke-test' ), array( 'status' => 403 ) );
			}
			$items[ $candidate['id'] ] = $candidate;
		}
		if ( count( $items ) < 2 ) {
			return new \WP_Error( 'axle_smoke_test_culprit_few', __( 'The run updated fewer than two plugins or themes with a backup, so there is nothing to narrow down. Use Roll back.', 'axle-smoke-test' ), array( 'status' => 409 ) );
		}

		// The new files go in a zip first, so every step can be undone.
		$backups = new Backups();
		foreach ( $items as $id => $candidate ) {
			$forward = $backups->create( $candidate['type'], $id, $candidate['current'], false );
			if ( is_wp_error( $forward ) ) {
				foreach ( $items as $made ) {
					if ( ! empty( $made['forward'] ) ) {
						wp_delete_file( Backups::path( $made['forward'] ) );
					}
				}
				/* translators: 1: plugin or theme name, 2: reason. */
				return new \WP_Error( 'axle_smoke_test_culprit_backup', sprintf( __( 'Could not save the current files of %1$s, so nothing was changed. %2$s', 'axle-smoke-test' ), $candidate['name'], $forward->get_error_message() ), array( 'status' => 500 ) );
			}
			$items[ $id ]['forward'] = $forward;
		}

		$state = array(
			'status'   => 'working',
			'run'      => $run_id,
			'user'     => $user_id,
			'verdict'  => (string) $run['verdict'],
			'items'    => $items,
			'suspects' => array_keys( $items ),
			'rolled'   => array(),
			'phase'    => 'all',
			'steps'    => array(),
			'started'  => time(),
			'beat'     => time(),
			'result'   => '',
			'culprit'  => '',
			'error'    => '',
		);
		self::save( $state );

		/**
		 * Fires when a search for the culprit starts.
		 *
		 * @param array $state The search: run, items, suspects.
		 */
		do_action( 'axle_smoke_test_culprit_started', $state );

		wp_schedule_single_event( time() + 2, self::HOOK );

		return $state;
	}

	/**
	 * One step: roll back the right items, check, narrow down.
	 */
	public function step(): void {
		$state = self::state();
		if ( 'working' !== ( $state['status'] ?? '' ) ) {
			return;
		}
		if ( (int) $state['beat'] < time() - self::STALE ) {
			$this->end( $state, 'interrupted' );
			return;
		}
		$state['beat'] = time();

		$suspects = (array) $state['suspects'];
		$target   = 'all' === $state['phase'] ? $suspects : array_slice( $suspects, 0, (int) ceil( count( $suspects ) / 2 ) );

		$moved = $this->move( $state, $target );
		if ( is_wp_error( $moved ) ) {
			$this->end( $state, 'failed', '', $moved->get_error_message() );
			return;
		}

		$number = count( (array) $state['steps'] ) + 1;
		$run    = $this->runner->start(
			'rollback',
			array(
				/* translators: %d: step number. */
				'reason'  => sprintf( __( 'Finding the culprit, step %d', 'axle-smoke-test' ), $number ),
				'browser' => false,
				'culprit' => true,
				'after'   => (int) $state['run'],
			),
			(int) $state['user']
		);
		if ( is_wp_error( $run ) ) {
			$this->end( $state, 'failed', '', $run->get_error_message() );
			return;
		}

		$fixed            = ( Verdict::ORDER[ (string) $run['verdict'] ] ?? 2 ) < ( Verdict::ORDER[ (string) $state['verdict'] ] ?? 2 );
		$state['steps'][] = array(
			'rolled_back' => $target,
			'verdict'     => (string) $run['verdict'],
			'run'         => (int) $run['id'],
			'fixed'       => $fixed,
		);
		$state['beat']    = time();

		if ( 'all' === $state['phase'] ) {
			if ( ! $fixed ) {
				$this->end( $state, 'not_in_batch' );
				return;
			}
			$state['phase'] = 'half';
		} else {
			$state['suspects'] = $fixed ? $target : array_values( array_diff( $suspects, $target ) );
			if ( 1 === count( $state['suspects'] ) ) {
				$this->end( $state, 'found', (string) $state['suspects'][0] );
				return;
			}
		}

		self::save( $state );
		wp_schedule_single_event( time() + 2, self::HOOK );
	}

	/**
	 * Runs every step now, for the command line. Always ends in a defined state.
	 *
	 * @return array The final state.
	 */
	public function run_all(): array {
		$guard = 0;
		while ( 'working' === ( self::state()['status'] ?? '' ) && $guard < 40 ) {
			wp_clear_scheduled_hook( self::HOOK );
			$this->step();
			++$guard;
		}
		wp_clear_scheduled_hook( self::HOOK );

		return self::state();
	}

	/**
	 * Ends a search the person asked to stop. The new versions come back.
	 *
	 * @return array|\WP_Error The final state.
	 */
	public function abort() {
		$state = self::state();
		if ( 'working' !== ( $state['status'] ?? '' ) ) {
			return new \WP_Error( 'axle_smoke_test_culprit_none', __( 'No search is running.', 'axle-smoke-test' ), array( 'status' => 409 ) );
		}

		return $this->end( $state, 'aborted' );
	}

	/**
	 * Puts the old files of exactly the target items back and the new files of the rest.
	 *
	 * @param array    $state  State, updated as items move and saved each time.
	 * @param string[] $target Item IDs that should hold the old version.
	 * @return true|\WP_Error
	 */
	private function move( array &$state, array $target ) {
		foreach ( array_diff( (array) $state['rolled'], $target ) as $id ) {
			$item = $state['items'][ $id ];
			$done = $this->rollback->restore( array_merge( $item, array( 'backup' => $item['forward'] ) ) );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$state['rolled'] = array_values( array_diff( (array) $state['rolled'], array( $id ) ) );
			self::save( $state );
		}
		foreach ( array_diff( $target, (array) $state['rolled'] ) as $id ) {
			$done = $this->rollback->restore( $state['items'][ $id ] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$state['rolled'][] = $id;
			self::save( $state );
		}

		return true;
	}

	/**
	 * Puts the new versions back, drops the temporary zips and writes the answer on the run.
	 *
	 * @param array  $state   State.
	 * @param string $result  found, not_in_batch, aborted, interrupted or failed.
	 * @param string $culprit Item ID, for found.
	 * @param string $error   Message, for failed.
	 * @return array The final state.
	 */
	private function end( array $state, string $result, string $culprit = '', string $error = '' ): array {
		$back = $this->move( $state, array() );
		if ( is_wp_error( $back ) ) {
			// Some items still hold old files. Keep the zips: they are the way back.
			$result = 'failed';
			$error  = trim(
				$error . ' ' . sprintf(
				/* translators: %s: reason. */
					__( 'The new versions could not all be put back: %s', 'axle-smoke-test' ),
					$back->get_error_message()
				) 
			);
		} else {
			foreach ( (array) $state['items'] as $item ) {
				wp_delete_file( Backups::path( $item['forward'] ) );
			}
			Fingerprint::save( Fingerprint::parts() );
		}

		$state['status']  = 'failed' === $result ? 'failed' : 'done';
		$state['result']  = $result;
		$state['culprit'] = $culprit;
		$state['error']   = $error;
		$state['beat']    = time();
		self::save( $state );

		$run = $this->runner->runs()->get( (int) $state['run'] );
		if ( $run ) {
			$summary            = (array) $run['summary'];
			$summary['culprit'] = array(
				'result'  => $result,
				'item'    => $culprit,
				'name'    => '' !== $culprit ? (string) $state['items'][ $culprit ]['name'] : '',
				'steps'   => count( (array) $state['steps'] ),
				'error'   => $error,
				'time'    => time(),
				'checked' => array_column( (array) $state['steps'], 'run' ),
			);
			$this->runner->runs()->update( (int) $run['id'], array( 'summary' => $summary ) );
		}

		/**
		 * Fires when a search for the culprit ends. The new versions are back, unless the result is failed.
		 *
		 * @param array $state The search, with result (found, not_in_batch, aborted, interrupted, failed) and culprit (item ID).
		 */
		do_action( 'axle_smoke_test_culprit_finished', $state );

		return $state;
	}
}

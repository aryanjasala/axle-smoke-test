<?php
/**
 * Small display helpers for the screens.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest\Admin;

use AryanX\Axle\SmokeTest\Attribution;

defined( 'ABSPATH' ) || exit;

/**
 * Escaped HTML snippets shared by the screens.
 */
final class Display {

	/**
	 * The tags and attributes badge() and time() produce, for wp_kses() at the point of output.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'span' => array( 'class' => true ),
			'time' => array(
				'class'    => true,
				'datetime' => true,
				'title'    => true,
			),
		);
	}

	/**
	 * A verdict badge.
	 *
	 * @param string $verdict red, amber, green or empty.
	 * @param string $status  Run status, for runs without a verdict.
	 * @return string HTML.
	 */
	public static function badge( string $verdict, string $status = '' ): string {
		$labels = array(
			'red'   => array( 'error', __( 'Red', 'axle-smoke-test' ) ),
			'amber' => array( 'warning', __( 'Amber', 'axle-smoke-test' ) ),
			'green' => array( 'good', __( 'Green', 'axle-smoke-test' ) ),
		);
		if ( isset( $labels[ $verdict ] ) ) {
			return '<span class="axle-badge axle-badge--' . esc_attr( $labels[ $verdict ][0] ) . '">' . esc_html( $labels[ $verdict ][1] ) . '</span>';
		}

		$tones = array(
			'queued'          => 'info',
			'running'         => 'info',
			'waiting_browser' => 'info',
			'failed'          => 'error',
		);

		return '<span class="axle-badge axle-badge--' . esc_attr( $tones[ $status ] ?? 'neutral' ) . '">' . esc_html( self::status( $status ) ) . '</span>';
	}

	/**
	 * A GMT date as relative time, with the exact time on hover.
	 *
	 * @param string $gmt Date.
	 * @return string HTML.
	 */
	public static function time( string $gmt ): string {
		$time = '' === $gmt || '0000-00-00 00:00:00' === $gmt ? 0 : (int) strtotime( $gmt . ' UTC' );

		return $time ? AxleUi::relative_time( $time ) : '';
	}

	/**
	 * A run status in words.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status( string $status ): string {
		$labels = array(
			'queued'          => __( 'Queued', 'axle-smoke-test' ),
			'running'         => __( 'Running', 'axle-smoke-test' ),
			'waiting_browser' => __( 'Waiting for a browser', 'axle-smoke-test' ),
			'done'            => __( 'Done', 'axle-smoke-test' ),
			'failed'          => __( 'Could not run', 'axle-smoke-test' ),
		);

		return $labels[ $status ] ?? $status;
	}

	/**
	 * What the coverage set covers, in one sentence.
	 *
	 * @param array $coverage pages, blocks, shortcodes, templates.
	 * @return string
	 */
	public static function coverage( array $coverage ): string {
		$pages = (int) ( $coverage['pages'] ?? 0 );
		if ( $pages < 1 ) {
			return __( 'No pages yet: the content has not been scanned.', 'axle-smoke-test' );
		}

		return sprintf(
			/* translators: 1: number of pages, 2: number of block types, 3: number of shortcodes, 4: number of templates, each with its noun. */
			__( 'Checks %1$s covering %2$s, %3$s, %4$s.', 'axle-smoke-test' ),
			/* translators: %d: number of pages. */
			sprintf( _n( '%d page', '%d pages', $pages, 'axle-smoke-test' ), $pages ),
			/* translators: %d: number of block types. */
			sprintf( _n( '%d block type', '%d block types', (int) $coverage['blocks'], 'axle-smoke-test' ), (int) $coverage['blocks'] ),
			/* translators: %d: number of shortcodes. */
			sprintf( _n( '%d shortcode', '%d shortcodes', (int) $coverage['shortcodes'], 'axle-smoke-test' ), (int) $coverage['shortcodes'] ),
			/* translators: %d: number of templates. */
			sprintf( _n( '%d template', '%d templates', (int) $coverage['templates'], 'axle-smoke-test' ), (int) $coverage['templates'] )
		);
	}

	/**
	 * A trigger in words.
	 *
	 * @param string $trigger Trigger.
	 * @return string
	 */
	public static function trigger( string $trigger ): string {
		$labels = array(
			'update'   => __( 'Update', 'axle-smoke-test' ),
			'install'  => __( 'Install or activation', 'axle-smoke-test' ),
			'theme'    => __( 'Theme switch', 'axle-smoke-test' ),
			'deploy'   => __( 'Deploy', 'axle-smoke-test' ),
			'manual'   => __( 'Run now', 'axle-smoke-test' ),
			'cli'      => __( 'WP-CLI', 'axle-smoke-test' ),
			'rest'     => __( 'REST API', 'axle-smoke-test' ),
			'schedule' => __( 'Daily check', 'axle-smoke-test' ),
			'rollback' => __( 'After a rollback', 'axle-smoke-test' ),
		);

		return $labels[ $trigger ] ?? $trigger;
	}

	/**
	 * A GMT MySQL date in the site's format and time zone.
	 *
	 * @param string $gmt Date.
	 * @return string
	 */
	public static function date( string $gmt ): string {
		if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
			return '';
		}
		$time = strtotime( $gmt . ' UTC' );

		return $time ? wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $time ) : '';
	}

	/**
	 * A run's change in words, or its reason.
	 *
	 * @param array $run The run.
	 * @return string
	 */
	public static function change( array $run ): string {
		$change = (string) ( $run['summary']['change'] ?? '' );
		if ( '' === $change ) {
			$change = \AryanX\Axle\SmokeTest\Runner::describe_change( (array) ( $run['context']['items'] ?? array() ) );
		}
		$reason = (string) ( $run['context']['reason'] ?? '' );

		return '' !== $change ? $change : $reason;
	}

	/**
	 * A source label: plugin or theme name.
	 *
	 * @param string $source Source.
	 * @return string
	 */
	public static function source( string $source ): string {
		return '' === $source ? '' : Attribution::label( $source );
	}

	/**
	 * Milliseconds in words.
	 *
	 * @param int $ms Milliseconds.
	 * @return string
	 */
	public static function duration( int $ms ): string {
		if ( $ms <= 0 ) {
			return '';
		}
		/* translators: %s: seconds with one decimal. */
		return $ms < 1000 ? sprintf( __( '%d ms', 'axle-smoke-test' ), $ms ) : sprintf( __( '%s s', 'axle-smoke-test' ), number_format_i18n( $ms / 1000, 1 ) );
	}
}

<?php
/**
 * The "How to fix on <host>" block with the support ticket.
 *
 * @package AryanX\Axle\SmokeTest\Doctor
 */

namespace AryanX\Axle\SmokeTest\Doctor\Admin;

use AryanX\Axle\SmokeTest\Doctor\Fixes;
use AryanX\Axle\SmokeTest\Doctor\Snippets;

defined( 'ABSPATH' ) || exit;

/**
 * Printed under a check on the Checks tab and under the page cache result.
 */
final class FixCard {

	/**
	 * Prints the fix for a result on a host, when there is one.
	 *
	 * @param Fixes $fixes  Fix data.
	 * @param array $result The result.
	 * @param array $host   The host.
	 */
	public static function render( Fixes $fixes, array $result, array $host ): void {
		$fix = $fixes->get( (string) $result['id'], $host );
		if ( ! $fix ) {
			return;
		}
		$ticket = $fixes->ticket( $result, $host );
		$id     = 'ard-ticket-' . (string) $result['id'];

		echo '<details class="ard-fix"><summary>';
		/* translators: %s: host name. */
		echo esc_html( sprintf( __( 'How to fix on %s', 'axle-smoke-test' ), (string) ( $host['label'] ?? '' ) ) );
		echo '</summary>';
		echo '<dl class="axle-facts ard-values">';
		echo '<dt>' . esc_html__( 'Setting', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( $fix['setting'] ) . '</dd>';
		echo '<dt>' . esc_html__( 'Where', 'axle-smoke-test' ) . '</dt><dd>' . esc_html( $fix['where'] ) . '</dd>';
		echo '</dl>';
		if ( $fix['steps'] ) {
			echo '<ol class="ard-steps">';
			foreach ( $fix['steps'] as $step ) {
				echo '<li>' . esc_html( str_replace( '{site}', home_url( '/' ), $step ) ) . '</li>';
			}
			echo '</ol>';
		}
		self::snippets( $result, $host );
		if ( '' !== $ticket ) {
			echo '<label for="' . esc_attr( $id ) . '" class="ard-ticket-label">' . esc_html__( 'Support ticket', 'axle-smoke-test' ) . '</label>';
			echo '<textarea id="' . esc_attr( $id ) . '" class="ard-ticket large-text" rows="9" readonly>' . esc_textarea( $ticket ) . '</textarea>';
			echo '<p><button type="button" class="button ard-copy" data-ard-copy="' . esc_attr( $id ) . '" data-check="' . esc_attr( (string) $result['id'] ) . '" data-host="' . esc_attr( (string) ( $host['id'] ?? '' ) ) . '">' . esc_html__( 'Copy support ticket', 'axle-smoke-test' ) . '</button></p>';
		}
		echo '</details>';
	}

	/**
	 * The settings to change: the line for each place that can hold it, the
	 * rollback, what the value is now, and the button to test again.
	 *
	 * @param array $result The result.
	 * @param array $host   The host.
	 */
	private static function snippets( array $result, array $host ): void {
		$plan = Snippets::plan( $result, $host );
		if ( ! $plan ) {
			return;
		}
		$id = (string) $result['id'];

		echo '<h4 class="ard-snippet-title">' . esc_html__( 'The exact settings', 'axle-smoke-test' ) . '</h4>';
		if ( 'support' === $plan['policy'] ) {
			echo '<p>' . esc_html( '' !== $plan['note'] ? $plan['note'] : __( 'This host does not let a site change PHP settings. Send the support ticket below.', 'axle-smoke-test' ) ) . '</p>';
		}

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Settings to change', 'axle-smoke-test' ) . '"><table class="widefat striped ard-snippet-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Setting', 'axle-smoke-test' ) . '</th><th scope="col">' . esc_html__( 'Now', 'axle-smoke-test' ) . '</th><th scope="col">' . esc_html__( 'Change to', 'axle-smoke-test' ) . '</th><th scope="col">' . esc_html__( 'Roll back to', 'axle-smoke-test' ) . '</th></tr></thead><tbody>';
		foreach ( Snippets::verify( $plan ) as $index => $row ) {
			$was = (string) $plan['directives'][ $index ]['was'];
			echo '<tr><td><code>' . esc_html( $row['key'] ) . '</code></td><td><code>' . esc_html( '' !== $row['now'] ? $row['now'] : __( '(empty)', 'axle-smoke-test' ) ) . '</code> ';
			if ( $row['applied'] ) {
				echo '<span class="axle-badge axle-badge--good">' . esc_html__( 'Applied', 'axle-smoke-test' ) . '</span>';
			} else {
				echo '<span class="axle-badge axle-badge--warning">' . esc_html__( 'Not applied yet', 'axle-smoke-test' ) . '</span>';
			}
			echo '</td><td><code>' . esc_html( $row['value'] ) . '</code></td><td><code>' . esc_html( '' !== $was ? $was : __( '(remove the line)', 'axle-smoke-test' ) ) . '</code></td></tr>';
		}
		echo '</tbody></table></div>';

		if ( '' !== $plan['panel'] ) {
			/* translators: %s: where the host panel keeps the setting. */
			echo '<p>' . esc_html( sprintf( __( 'In the host panel: %s', 'axle-smoke-test' ), $plan['panel'] ) ) . '</p>';
		}

		foreach ( $plan['targets'] as $target ) {
			$field = 'ard-snippet-' . $id . '-' . $target['id'];
			echo '<label for="' . esc_attr( $field ) . '" class="ard-ticket-label">' . esc_html( $target['label'] ) . '</label>';
			if ( '' !== $target['file'] ) {
				/* translators: %s: a file or place. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Put it in %s', 'axle-smoke-test' ), $target['file'] ) ) . '</p>';
			}
			echo '<textarea id="' . esc_attr( $field ) . '" class="ard-ticket large-text code" rows="' . esc_attr( (string) max( 2, count( explode( "\n", $target['snippet'] ) ) + 1 ) ) . '" readonly>' . esc_textarea( $target['snippet'] ) . '</textarea>';
			if ( $target['skipped'] ) {
				/* translators: %s: setting names. */
				echo '<p class="description">' . esc_html( sprintf( __( 'This place cannot hold: %s. Use the PHP configuration for those.', 'axle-smoke-test' ), implode( ', ', $target['skipped'] ) ) ) . '</p>';
			}
			echo '<p><button type="button" class="button ard-copy" data-ard-copy="' . esc_attr( $field ) . '">' . esc_html__( 'Copy', 'axle-smoke-test' ) . '</button></p>';
			if ( '' !== $target['rollback'] ) {
				echo '<details><summary>' . esc_html__( 'How to undo it', 'axle-smoke-test' ) . '</summary><pre class="ard-rollback">' . esc_html( $target['rollback'] ) . '</pre></details>';
			}
		}
		if ( '' !== $plan['restart'] ) {
			echo '<p>' . esc_html( $plan['restart'] . '. ' . __( 'A change in a PHP file only applies after that.', 'axle-smoke-test' ) ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ard-recheck">';
		echo '<input type="hidden" name="action" value="axle_smoke_test_doctor_recheck" /><input type="hidden" name="check" value="' . esc_attr( $id ) . '" />';
		wp_nonce_field( 'axle_smoke_test_doctor_recheck' );
		echo '<button type="submit" class="button">' . esc_html__( 'Test again after you applied it', 'axle-smoke-test' ) . '</button></form>';
	}
}

<?php
/**
 * Plugin Name: Axle Runtime Doctor
 * Description: Stand-in for the old plugin in the end-to-end tests: only the constants Smoke Test looks for.
 * Version: 1.2.2
 *
 * @package AryanX\Axle\RuntimeDoctor
 */

namespace AryanX\Axle\RuntimeDoctor;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.2.2';
const PLUGIN_FILE = __FILE__;

// The real plugin switches "Confirm it" off as it is deactivated, before anything copies its data.
register_deactivation_hook(
	__FILE__,
	static function () {
		$saved = get_site_option( 'axle_runtime_doctor_settings', array() );
		if ( is_array( $saved ) && ! empty( $saved['confirm'] ) ) {
			$saved['confirm'] = false;
			update_site_option( 'axle_runtime_doctor_settings', $saved );
		}
	}
);

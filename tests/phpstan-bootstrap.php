<?php
/**
 * Constants PHPStan needs to know about. WordPress defines these while it
 * loads; the stubs do not have them.
 *
 * @package AryanX\Axle\SmokeTest
 */

defined( 'WPINC' ) || define( 'WPINC', 'wp-includes' );
defined( 'AUTH_COOKIE' ) || define( 'AUTH_COOKIE', 'wordpress_' );
defined( 'SECURE_AUTH_COOKIE' ) || define( 'SECURE_AUTH_COOKIE', 'wordpress_sec_' );
defined( 'LOGGED_IN_COOKIE' ) || define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_' );

/*
 * The parts of WooCommerce the shop walk calls. WooCommerce is optional, so
 * PHPStan has no stubs for it.
 */
if ( ! class_exists( 'WooCommerce' ) ) {
	// phpcs:disable
	class WC_Product {
		public function get_id(): int { return 0; }
		public function get_name(): string { return ''; }
		public function is_purchasable(): bool { return true; }
		public function is_in_stock(): bool { return true; }
	}
	class WC_Cart {
		public function empty_cart( bool $clear_persistent = true ): void {}
		public function add_to_cart( int $product_id = 0, int $quantity = 1 ) { return ''; }
		public function calculate_totals(): void {}
		public function is_empty(): bool { return true; }
	}
	class WC_Session {
		public function destroy_session(): void {}
	}
	class WC_Payment_Gateways {
		public function get_available_payment_gateways(): array { return array(); }
	}
	class WC_Checkout {
		public function get_checkout_fields(): array { return array(); }
	}
	class WooCommerce {
		/** @var mixed */
		public $cart;
		/** @var mixed */
		public $session;
		/** @return mixed */
		public function payment_gateways() { return new WC_Payment_Gateways(); }
		/** @return mixed */
		public function checkout() { return new WC_Checkout(); }
	}
	function WC(): WooCommerce { return new WooCommerce(); }
	function wc_get_products( array $args = array() ) { return array(); }
	function wc_get_notices( string $type = '' ): array { return array(); }
	function wc_clear_notices(): void {}
	function wc_load_cart(): void {}
	// phpcs:enable
}

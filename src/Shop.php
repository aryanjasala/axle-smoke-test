<?php
/**
 * Walks the shop the way a visitor does, up to the payment step.
 *
 * @package AryanX\Axle\SmokeTest
 */

namespace AryanX\Axle\SmokeTest;

defined( 'ABSPATH' ) || exit;

/**
 * The product page loads, the cart page loads, and Add to cart is dead. Page
 * checks cannot see that. On a site with WooCommerce, each run asks the
 * site, in a clean front-end request, to add the cheapest product that can
 * be bought to a throwaway cart, work out its totals, list the payment
 * methods and build the checkout fields. It stops there: no order is made,
 * no payment method is called, and the cart and its session are deleted
 * before the request ends.
 *
 * This is the server side of the walk, in the code the shop runs. Clicking
 * through the pages with a browser, and JavaScript cart fragments, are not
 * part of it.
 */
class Shop implements Service {

	public const HEADER = 'X-Axle-Smoke-Shop';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the service.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Answers the walk request, late, when every plugin has loaded.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_serve' ), 9999 );
	}

	/**
	 * Walks the shop when the request carries a valid one-time token.
	 */
	public static function maybe_serve(): void {
		Probe::serve( self::HEADER, array( self::class, 'walk' ) );
	}

	/**
	 * Whether WooCommerce is there to walk.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
	}

	/**
	 * Builds a step of the walk.
	 *
	 * @param string $key     Short name.
	 * @param string $label   What it checked.
	 * @param bool   $ok      Whether it passed.
	 * @param string $message What went wrong, or a note.
	 * @return array{key: string, label: string, ok: bool, message: string}
	 */
	private static function step( string $key, string $label, bool $ok, string $message = '' ): array {
		return array(
			'key'     => $key,
			'label'   => $label,
			'ok'      => $ok,
			'message' => $message,
		);
	}

	/**
	 * The text of the shop's error notices, then cleared.
	 *
	 * @return string
	 */
	private static function notices(): string {
		$text = array();
		foreach ( (array) wc_get_notices( 'error' ) as $notice ) {
			$text[] = wp_strip_all_tags( (string) ( is_array( $notice ) ? ( $notice['notice'] ?? '' ) : $notice ) );
		}
		wc_clear_notices();

		return trim( implode( ' ', array_filter( $text ) ) );
	}

	/**
	 * The walk itself. Runs inside the probe request, as a visitor.
	 *
	 * @return array{status: string, steps: array<int, array>, product: string, reason: string}
	 */
	public static function walk(): array {
		$out = array(
			'status'  => 'ok',
			'steps'   => array(),
			'product' => '',
			'reason'  => '',
		);
		if ( ! self::available() ) {
			$out['status'] = 'skipped';
			$out['reason'] = 'no_shop';
			return $out;
		}

		try {
			if ( function_exists( 'wc_load_cart' ) && ( ! isset( WC()->cart ) || ! WC()->cart ) ) {
				wc_load_cart();
			}
			if ( ! WC()->cart ) {
				$out['status'] = 'skipped';
				$out['reason'] = 'no_cart';
				return $out;
			}

			/**
			 * Filters the arguments that pick the product the walk buys: the cheapest in-stock simple product by default.
			 *
			 * @param array $args wc_get_products() arguments.
			 */
			$args     = (array) apply_filters(
				'axle_smoke_test_shop_product_args',
				array(
					'status'       => 'publish',
					'type'         => 'simple',
					'stock_status' => 'instock',
					'limit'        => 20,
					'orderby'      => 'price',
					'order'        => 'ASC',
					'return'       => 'objects',
				)
			);
			$product  = null;
			$products = wc_get_products( $args );
			foreach ( (array) $products as $candidate ) {
				if ( $candidate instanceof \WC_Product && $candidate->is_purchasable() && $candidate->is_in_stock() ) {
					$product = $candidate;
					break;
				}
			}
			if ( ! $product ) {
				$out['status'] = 'skipped';
				$out['reason'] = 'no_product';
				return $out;
			}
			$out['product'] = (string) $product->get_name();

			WC()->cart->empty_cart( false );
			wc_clear_notices();
			$added          = WC()->cart->add_to_cart( $product->get_id(), 1 );
			$out['steps'][] = self::step( 'add', __( 'Add the cheapest product to the cart', 'axle-smoke-test' ), (bool) $added, $added ? '' : self::notices() );
			if ( $added ) {
				WC()->cart->calculate_totals();
				$out['steps'][] = self::step( 'cart', __( 'Work out the cart totals', 'axle-smoke-test' ), ! WC()->cart->is_empty(), WC()->cart->is_empty() ? __( 'The cart is empty right after adding the product.', 'axle-smoke-test' ) : '' );

				$gateways       = WC()->payment_gateways() ? (array) WC()->payment_gateways()->get_available_payment_gateways() : array();
				$out['steps'][] = self::step( 'payment', __( 'List the payment methods', 'axle-smoke-test' ), (bool) $gateways, $gateways ? '' : __( 'No payment method is available to a visitor.', 'axle-smoke-test' ) );

				$fields         = WC()->checkout() ? (array) WC()->checkout()->get_checkout_fields() : array();
				$out['steps'][] = self::step( 'checkout', __( 'Build the checkout fields', 'axle-smoke-test' ), (bool) $fields, $fields ? '' : __( 'The checkout has no fields.', 'axle-smoke-test' ) );
			}
		} catch ( \Throwable $e ) {
			$out['steps'][] = self::step( 'error', __( 'Walk the shop', 'axle-smoke-test' ), false, $e->getMessage() );
		}

		// Whatever happened above, the test cart and its session go.
		if ( WC()->cart ) {
			WC()->cart->empty_cart( true );
			wc_clear_notices();
			if ( WC()->session && method_exists( WC()->session, 'destroy_session' ) ) {
				WC()->session->destroy_session();
			}
		}

		foreach ( $out['steps'] as $step ) {
			if ( ! $step['ok'] ) {
				$out['status'] = 'failed';
				break;
			}
		}

		/**
		 * Filters the result of the shop walk before it is stored.
		 *
		 * @param array $out status (ok, failed, skipped), steps (key, label, ok, message), product and reason.
		 */
		return (array) apply_filters( 'axle_smoke_test_shop_walk', $out );
	}

	/**
	 * Fetches the walk from this site.
	 *
	 * @return array|\WP_Error
	 */
	public function fetch() {
		return Probe::fetch( $this->settings, self::HEADER, 'shop' );
	}

	/**
	 * Walks the shop for a run.
	 *
	 * @param array $run The run.
	 * @return array What to keep on the run, empty when the shop is not there or the check is off.
	 */
	public function check( array $run ): array {
		/**
		 * Filters whether a run walks the shop (add to cart, totals, payment methods, checkout fields).
		 *
		 * @param bool  $enabled Default: the "Shop walk" setting (on) and WooCommerce being active.
		 * @param array $run     The run.
		 */
		if ( ! apply_filters( 'axle_smoke_test_shop_walk_enabled', self::available() && (bool) $this->settings->get( 'shop_walk' ), $run ) || ! empty( $run['context']['culprit'] ) ) {
			return array();
		}

		$data = $this->fetch();
		if ( is_wp_error( $data ) ) {
			$error  = $data->get_error_data();
			$status = is_array( $error ) ? (int) ( $error['status'] ?? 0 ) : 0;
			// The site answered with an error page: the walk itself broke the request.
			if ( $status >= 500 ) {
				return array(
					'status' => 'failed',
					'steps'  => array( self::step( 'error', __( 'Walk the shop', 'axle-smoke-test' ), false, sprintf( /* translators: %d: HTTP status. */ __( 'The site answered HTTP %d while the shop was walked.', 'axle-smoke-test' ), $status ) ) ),
				);
			}
			return array(
				'status' => 'unavailable',
				'reason' => $data->get_error_message(),
			);
		}

		$data['steps'] = array_values( array_filter( (array) ( $data['steps'] ?? array() ), 'is_array' ) );
		$status        = (string) ( $data['status'] ?? '' );

		/**
		 * Fires when the shop walk failed on a step.
		 *
		 * @param array $data status, steps, product.
		 * @param array $run  The run.
		 */
		if ( 'failed' === $status ) {
			do_action( 'axle_smoke_test_shop_walk_failed', $data, $run );
		}

		return $data;
	}
}

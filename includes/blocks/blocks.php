<?php
/**
 * Checkout Fees for WooCommerce - Blocks Integration Entry Point
 *
 * @package checkout-fees-for-woocommerce
 */

namespace TycheSoftwares\PaymentGatewayFees\Lite;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

add_action(
	'woocommerce_blocks_loaded',
	function () {
		require_once __DIR__ . '/class-blocks.php';

		add_action(
			'woocommerce_blocks_checkout_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new Blocks_Integration() );
			}
		);

		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => 'checkout-fees-for-woocommerce',
					'callback'  => __NAMESPACE__ . '\\update_cart_fees',
				)
			);
		}

		add_action( 'woocommerce_store_api_checkout_update_order_from_request', __NAMESPACE__ . '\\validate_checkout_fee_gateway', 10, 2 );
	}
);

/**
 * Update checkout fees based on the payment method chosen in the checkout block.
 *
 * Only gateways that are currently available can be stored as the chosen payment
 * method. Any other value is ignored.
 *
 * @param array $data Data from the block (payment_method).
 */
function update_cart_fees( $data ) {
	if ( ! WC()->session || ! WC()->cart ) {
		return;
	}
	if ( isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ) {
		$gateway_id = wc_clean( wp_unslash( $data['payment_method'] ) );
		$available  = WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : array();
		if ( isset( $available[ $gateway_id ] ) ) {
			WC()->session->set( 'chosen_payment_method', $gateway_id );
		}
	}
	WC()->cart->calculate_totals();
}

/**
 * Block (Store API) checkout guard.
 *
 * WooCommerce calculates the cart totals (and therefore this plugin's fees) before it
 * applies the payment method sent with the checkout request. If the fees were calculated
 * for a different gateway than the one the order is placed with, stop the checkout so the
 * shopper can never pay with fees/discounts that belong to another gateway.
 *
 * @param \WC_Order        $order   Order being placed.
 * @param \WP_REST_Request $request Checkout request.
 * @throws RouteException When the fee gateway does not match the order's payment method.
 */
function validate_checkout_fee_gateway( $order, $request ) {
	if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
		return;
	}
	if ( ! function_exists( 'pgbf_lite' ) || ! pgbf_lite()->core || ! $order instanceof \WC_Order || ! $order->needs_payment() ) {
		return;
	}

	$core        = pgbf_lite()->core;
	$fee_gateway = $core->cart_fee_gateway;
	if ( null === $fee_gateway ) {
		return; // Fees were not calculated in this request.
	}

	// WooCommerce has now stored the order's payment method in the session; resolve it the same way.
	$order_gateway = $core->get_current_gateway();

	if ( $fee_gateway !== $order_gateway ) {
		throw new RouteException(
			'pgbf_fee_gateway_mismatch',
			esc_html__( 'The payment method fees have changed. Please review your order total and place the order again.', 'checkout-fees-for-woocommerce' ),
			409
		);
	}

	// Remember the Stripe sub-method the fees were calculated for (verified against the real charge later).
	$core->record_stripe_fee_gateway( $order );
}

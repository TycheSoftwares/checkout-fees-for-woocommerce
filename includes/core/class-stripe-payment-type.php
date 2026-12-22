<?php
/**
 * Server side detection of the Stripe payment method type.
 *
 * The browser supplied "stripe_apm_type" is only good for previewing totals. While an
 * order is being paid, the type is read from the payment method that Stripe will charge.
 *
 * @package checkout-fees-for-woocommerce
 */

namespace TycheSoftwares\PaymentGatewayFees\Lite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stripe payment type verification.
 */
class Stripe_Payment_Type {

	/**
	 * Fields of the payment submission in this request, null when only previewing totals.
	 *
	 * @var array|null
	 */
	private static $submission = null;

	/**
	 * Looked up types, keyed by Stripe ID.
	 *
	 * @var array
	 */
	private static $types = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		// Classic checkout and Pay for Order.
		add_action( 'woocommerce_before_checkout_process', array( __CLASS__, 'capture_form_submission' ), 5 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'capture_form_submission' ), 5 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_checkout' ), 10, 2 );
		// Block checkout (Store API).
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'capture_store_api_submission' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_store_api_checkout' ) );
	}

	/**
	 * Remember the posted checkout / pay form.
	 */
	public static function capture_form_submission() {
		self::$submission = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Remember the payment data of a Store API checkout request.
	 *
	 * @param mixed            $result  Pre-dispatch result, returned untouched.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function capture_store_api_submission( $result, $server, $request ) {
		if ( 'POST' === $request->get_method() && preg_match( '#^/wc/store(/v\d+)?/checkout$#', $request->get_route() ) ) {
			$fields = array();
			foreach ( (array) $request->get_param( 'payment_data' ) as $data ) {
				if ( isset( $data['key'], $data['value'] ) ) {
					$fields[ $data['key'] ] = $data['value'];
				}
			}
			$fields['payment_method'] = $request->get_param( 'payment_method' );
			self::$submission         = $fields;
		}
		return $result;
	}

	/**
	 * Gateway chosen in the payment submission.
	 *
	 * @return string Empty string when there is no submission.
	 */
	public static function submitted_gateway() {
		return self::field( 'payment_method' );
	}

	/**
	 * Gateway ID whose fee rules must be used for the submission.
	 *
	 * @param string $gateway Submitted gateway ID.
	 * @return string
	 */
	public static function gateway_for_submission( $gateway ) {
		$type = self::submitted_type();
		if ( null === $type ) {
			return $gateway;
		}
		if ( '' === $type || 'card' === $type ) {
			return 'stripe';
		}
		return apply_filters( 'pgbf_stripe_apm_gateway_id', 'stripe_' . $type, $type );
	}

	/**
	 * True when a Stripe payment was submitted but its type could not be confirmed.
	 *
	 * @return bool
	 */
	public static function is_unverified() {
		return '' === self::submitted_type();
	}

	/**
	 * Block classic checkout when the type cannot be confirmed.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function validate_classic_checkout( $data, $errors ) {
		if ( self::is_unverified() ) {
			$errors->add( 'pgbf_unverified_payment', self::error_message() );
		}
	}

	/**
	 * Block Store API checkout when the type cannot be confirmed.
	 *
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When unverified.
	 */
	public static function validate_store_api_checkout() {
		if ( self::is_unverified() ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'pgbf_unverified_payment', self::error_message(), 400 ); // phpcs:ignore
		}
	}

	/**
	 * Customer facing error.
	 *
	 * @return string
	 */
	public static function error_message() {
		return __( 'We could not verify your payment method. Please try again.', 'checkout-fees-for-woocommerce' );
	}

	/**
	 * Read a submitted field.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function field( $key ) {
		return isset( self::$submission[ $key ] ) && is_scalar( self::$submission[ $key ] ) ? sanitize_text_field( (string) self::$submission[ $key ] ) : '';
	}

	/**
	 * Type of the payment method being charged. Follows the order of precedence used by
	 * the WooCommerce Stripe Gateway: saved token, Checkout Session, payment method,
	 * confirmation token.
	 *
	 * @return string|null Null when there is nothing to check, empty string when the check failed.
	 */
	private static function submitted_type() {
		$gateway = self::submitted_gateway();
		if ( ( 'stripe' !== $gateway && 0 !== strpos( $gateway, 'stripe_' ) ) || ! class_exists( '\WC_Stripe_API' ) ) {
			return null;
		}

		$token_key = 'wc-' . $gateway . '-payment-token';
		if ( isset( self::$submission[ $token_key ] ) && 'new' !== self::$submission[ $token_key ] ) {
			$token = \WC_Payment_Tokens::get( absint( self::field( $token_key ) ) );
			if ( ! $token || (int) $token->get_user_id() !== get_current_user_id() ) {
				return '';
			}
			return self::lookup( $token->get_token() );
		}

		// Confirmed in the browser, any posted payment method ID is ignored by Stripe.
		// The type is unknown, so the standard Stripe rules apply.
		if ( '' !== self::field( 'wc_stripe_checkout_session_id' ) ) {
			return 'card';
		}

		$id = self::field( 'wc-stripe-payment-method' );
		if ( '' === $id ) {
			$id = self::field( 'wc-stripe-confirmation-token' );
		}
		return '' === $id ? null : self::lookup( $id );
	}

	/**
	 * Ask Stripe for the type behind an ID.
	 *
	 * @param string $id Payment method or confirmation token ID.
	 * @return string Empty string on failure.
	 */
	private static function lookup( $id ) {
		if ( ! preg_match( '/^(pm|src|card|ctoken)_\w+$/', $id ) ) {
			return '';
		}
		if ( isset( self::$types[ $id ] ) ) {
			return self::$types[ $id ];
		}
		try {
			if ( 0 === strpos( $id, 'ctoken_' ) ) {
				$response = \WC_Stripe_API::retrieve( 'confirmation_tokens/' . $id );
				$object   = isset( $response->payment_method_preview ) ? $response->payment_method_preview : null;
			} else {
				$object = \WC_Stripe_API::get_payment_method( $id );
			}
		} catch ( \Exception $e ) {
			$object = null;
		}
		self::$types[ $id ] = isset( $object->type ) ? sanitize_key( $object->type ) : '';
		return self::$types[ $id ];
	}
}
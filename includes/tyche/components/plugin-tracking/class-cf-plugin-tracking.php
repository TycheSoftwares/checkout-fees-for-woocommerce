<?php
/**
 *  Payment Gateway Based Fees for WooCommerce - Data Tracking Functions
 *
 * @since   1.5.0
 * @package  Payment Gateway Based Fees/Data Tracking
 * @author  Tyche Softwares
 */

namespace TycheSoftwares\PaymentGatewayFees\Lite;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 *  Currency per Product Data Tracking Functions.
 */
class CF_Plugin_Tracking {
	/**
	 * Construct.
	 */
	public function __construct() {
		add_action( 'admin_footer', array( $this, 'ts_admin_notices_scripts' ) );
		add_action( 'pgbf_pro_init_tracker_completed', array( __CLASS__, 'init_tracker_completed' ), 10, 2 );
		add_filter( 'pgbf_pro_ts_tracker_data', array( __NAMESPACE__ . '\\Tracking_Functions', 'cf_pro_plugin_tracking_data' ), 10, 1 );
	}

	/**
	 * This function includes js files required for admin side.
	 *
	 * @hook ts_admin_notices_scripts
	 *
	 * @since 2.9.0
	 */
	public static function ts_admin_notices_scripts() {
		$nonce                     = wp_create_nonce( 'tracking_notice' );
		$pgbf_get_previous_version = get_option( 'alg_woocommerce_checkout_fees_version' );
		wp_enqueue_script(
			'pgbf_ts_dismiss_notice',
			plugin_dir_url( PGBF_LITE_PLUGIN_FILE ) . '/includes/tyche/assets/js/tyche-dismiss-tracking-notice.js',
			'',
			$pgbf_get_previous_version,
			false
		);

		wp_localize_script(
			'pgbf_ts_dismiss_notice',
			'pgbf_ts_dismiss_notice',
			array(
				'ts_prefix_of_plugin' => 'pgbf_lite',
				'ts_admin_url'        => admin_url( 'admin-ajax.php' ),
				'tracking_notice'     => $nonce,
			)
		);
	}

	/**
	 * Function init_tracker_completed.
	 *
	 * @since 2.9.0
	 */
	public static function init_tracker_completed() {
		header( 'Location: ' . admin_url( 'admin.php?page=wc-settings&tab=payment-gateway-fees-for-woocommerce' ) );
		exit;
	}
}

$cf_plugin_tracking = new CF_Plugin_Tracking();

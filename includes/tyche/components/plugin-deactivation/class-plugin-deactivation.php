<?php
/**
 * Tyche Softwares.
 *
 * Plugin Deactivation Class.
 *
 * @author      Tyche Softwares
 * @package     TycheSoftwares/PluginDeactivation
 * @category    Classes
 * @since       1.3
 */

namespace TycheSoftwares\PaymentGatewayFees\Lite;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin Deactivation.
 *
 * @since 1.1
 */
class Plugin_Deactivation {

	/**
	 * Version.
	 *
	 * @var string $version
	 */
	private $version = '1.3';

	/**
	 * Plugin Version.
	 *
	 * @var string $plugin_version
	 */
	private $plugin_version = '';

	/**
	 * API Url.
	 *
	 * @var string $api_url
	 */
	protected $api_url = 'https://tracking.tychesoftwares.com/v2/';

	/**
	 * Plugin Name.
	 *
	 * @var string $plugin_name
	 */
	private $plugin_name = '';

	/**
	 * Plugin Locale.
	 *
	 * @var string $plugin_locale
	 */
	private $plugin_locale = '';

	/**
	 * Plugin Short Name.
	 *
	 * @var string $plugin_short_name
	 */
	private $plugin_short_name = '';

	/**
	 * Plugin Base.
	 *
	 * @var string $plugin_base
	 */
	private $plugin_base = '';

	/**
	 * JS script file for handling the JS events.
	 *
	 * @var string $script_file
	 */
	private $script_file = '';

	/**
	 * Construct
	 *
	 * @since 1.1
	 * @param array $options Options.
	 */
	public function __construct( $options ) {

		if ( ! $this->init_vars( $options ) ) {
			return;
		}

		add_action( 'admin_print_scripts-plugins.php', array( $this, 'enqueue_scripts' ), 30 );
		add_action( 'wp_ajax_tyche_plugin_deactivation_submit_action', array( &$this, 'tyche_plugin_deactivation_submit_action' ) );
		add_filter( 'plugin_action_links_' . $this->plugin_base, array( &$this, 'plugin_action_links' ) );
	}

	/**
	 * Initialize variables from options array.
	 *
	 * @param array $options Options.
	 *
	 * @since 1.1
	 */
	public function init_vars( $options ) {

		if ( ! is_array( $options ) ) {
			return false;
		}

		if ( ! isset( $options['plugin_name'] ) || ! isset( $options['plugin_base'] ) || ! isset( $options['script_file'] ) || ! isset( $options['plugin_short_name'] ) || ! isset( $options['version'] ) || ! isset( $options['plugin_locale'] ) ) {
			return false;
		}

		$this->plugin_name       = $options['plugin_name'];
		$this->plugin_base       = $options['plugin_base'];
		$this->script_file       = $options['script_file'];
		$this->plugin_short_name = $options['plugin_short_name'];
		$this->plugin_version    = $options['version'];
		$this->plugin_locale     = $options['plugin_locale'];

		return true;
	}

	/**
	 * Show action links on the plugin screen.
	 *
	 * @param mixed $links Plugin Action links.
	 *
	 * @return    array
	 * @since 1.1
	 */
	public function plugin_action_links( $links ) {

		if ( isset( $links['deactivate'] ) ) {
			$links['deactivate'] .= '<i class="' . $this->plugin_short_name . ' ts-slug" data-slug="' . $this->plugin_base . '" data-plugin="' . $this->plugin_name . '"></i>';
		}

		return $links;
	}

	/**
	 * Enqueue styles and scripts from the tracking server.
	 *
	 * @since 1.1
	 */
	public function enqueue_scripts() {
		$current_screen = get_current_screen();
		if ( isset( $current_screen->id ) && 'plugins' !== $current_screen->id ) {
			return;
		}

		wp_enqueue_style(
			'tyche_plugin_deactivation',
			$this->api_url . '/assets/plugin-deactivation/css/style.css',
			array(),
			$this->plugin_version
		);

		wp_register_script(
			'tyche_plugin_deactivation_' . $this->plugin_short_name,
			$this->script_file,
			array( 'jquery', 'tyche' ),
			$this->plugin_version,
			true
		);

		$request = wp_remote_get( $this->api_url . '?action=fetch-deactivation-data&plugin=' . $this->plugin_short_name . '&language=' . apply_filters( 'tyche_plugin_deactivation_language', 'en' ) . '&version=' . $this->version );

		if ( is_wp_error( $request ) || 200 !== wp_remote_retrieve_response_code( $request ) ) {
			return false; // In case the user is offline or something else that could have probably caused an error.
		}

		$data = json_decode( wp_remote_retrieve_body( $request ), true );

		if ( ! is_array( $data ) ) {
			return false;
		}

		// The modal template and reason texts are rendered as HTML in wp-admin; never trust remote markup.
		$data = $this->sanitize_remote_data( $data );

		wp_localize_script(
			'tyche_plugin_deactivation_' . $this->plugin_short_name,
			'tyche_plugin_deactivation_' . $this->plugin_short_name . '_js',
			array(
				'deactivation_data'    => $data,
				'ajax_url'             => admin_url( 'admin-ajax.php' ),
				'nonce'                => wp_create_nonce( 'tyche_plugin_deactivation_submit_action' ),
				'deactivation_req_msg' => __( 'Please select a reason for deactivation!', $this->plugin_locale ), // phpcs:ignore
			)
		);

		wp_enqueue_script( 'tyche_plugin_deactivation_' . $this->plugin_short_name );
	}

	/**
	 * Recursively sanitize the deactivation data received from the remote server.
	 * Markup needed by the modal (form controls, layout) is kept; scripts and
	 * event-handler attributes are removed.
	 *
	 * @param mixed $data Remote data.
	 * @return mixed
	 */
	private function sanitize_remote_data( $data ) {
		if ( is_array( $data ) ) {
			$clean = array();
			foreach ( $data as $key => $value ) {
				$clean[ $key ] = $this->sanitize_remote_data( $value );
			}
			return $clean;
		}
		if ( is_string( $data ) ) {
			// The remote template uses href="javascript:void(0);" on its buttons. wp_kses() would turn that
			// into the relative URL "void(0);", so replace script URLs with "#" first; tyche.js handles the clicks.
			$data = preg_replace( '/\bhref\s*=\s*(["\'])\s*javascript:[^"\']*\1/i', 'href="#"', $data );
			return wp_kses( $data, $this->get_remote_allowed_html() );
		}
		if ( is_int( $data ) || is_float( $data ) || is_bool( $data ) || is_null( $data ) ) {
			return $data;
		}
		return '';
	}

	/**
	 * Allowed HTML for the remote deactivation modal.
	 *
	 * @return array
	 */
	private function get_remote_allowed_html() {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		$common  = array(
			'class'   => true,
			'id'      => true,
			'style'   => true,
			'title'   => true,
			'data-*'  => true,
			'aria-*'  => true,
			'role'    => true,
		);
		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( array( 'input', 'textarea', 'button', 'select', 'option', 'label', 'form' ) as $tag ) {
			$allowed[ $tag ] = array_merge(
				isset( $allowed[ $tag ] ) ? $allowed[ $tag ] : array(),
				$common,
				array(
					'type'        => true,
					'name'        => true,
					'value'       => true,
					'placeholder' => true,
					'checked'     => true,
					'selected'    => true,
					'disabled'    => true,
					'rows'        => true,
					'for'         => true,
				)
			);
		}
		foreach ( array( 'div', 'span', 'ul', 'li', 'p', 'a', 'h1', 'h2', 'h3', 'h4', 'strong', 'em', 'img' ) as $tag ) {
			$allowed[ $tag ] = array_merge( isset( $allowed[ $tag ] ) ? $allowed[ $tag ] : array(), $common );
		}
		return $allowed;
	}

	/**
	 * Called after the user has submitted his reason for deactivating the plugin.
	 *
	 * @since  1.1
	 */
	public function tyche_plugin_deactivation_submit_action() {

		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( 0, 403 );
		}

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'tyche_plugin_deactivation_submit_action' ) || ! isset( $_POST['reason_id'] ) || ! isset( $_POST['reason_text'] ) || ! isset( $_POST['plugin_short_name'] ) || ! isset( $_POST['plugin_name'] ) ) {
			wp_send_json_error( 0 );
		}

		$reason_id = isset( $_POST['reason_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reason_id'] ) ) : '';
		if ( 0 === (int) $reason_id ) {
			wp_send_json_error( 0 );
			exit;
		}

		wp_safe_remote_post(
			$this->api_url,
			array(
				'method'      => 'POST',
				'timeout'     => 60,
				'redirection' => 5,
				'httpversion' => '1.0',
				'blocking'    => false,
				'headers'     => array( 'user-agent' => 'TSTracker/' . md5( esc_url( home_url( '/' ) ) ) . ';' ),
				'body'        => wp_json_encode(
					array(
						'action'      => 'plugin-deactivation',
						'version'     => $this->version,
						'plugin_slug' => isset( $_POST['plugin_short_name'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin_short_name'] ) ) : '',
						'url'         => home_url(),
						'email'       => apply_filters( 'ts_tracker_admin_email', get_option( 'admin_email' ) ),
						'plugin_name' => isset( $_POST['plugin_name'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin_name'] ) ) : '',
						'reason_id'   => isset( $_POST['reason_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reason_id'] ) ) : '',
						'reason_text' => isset( $_POST['reason_text'] ) ? sanitize_text_field( wp_unslash( $_POST['reason_text'] ) ) : '',
						'reason_info' => isset( $_POST['reason_info'] ) ? sanitize_text_field( wp_unslash( $_POST['reason_info'] ) ) : '',
					)
				),
			)
		);

		wp_send_json_success();
	}
}

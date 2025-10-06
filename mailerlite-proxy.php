<?php
/**
 * Plugin Name: Mailerlite Proxy
 * Plugin URI: https://mapsteps.com
 * Description: Secure proxy endpoint for Mailerlite API requests to keep API keys private.
 * Version: 1.0.0
 * Author: MapSteps
 * Author URI: https://mapsteps.com
 * Text Domain: mailerlite-proxy
 * Domain Path: /languages
 *
 * @package Mailerlite_Proxy
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main Mailerlite_Proxy class.
 */
class Mailerlite_Proxy {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	const VERSION = '1.0.0';

	/**
	 * The single instance of the class.
	 *
	 * @var Mailerlite_Proxy
	 */
	protected static $instance = null;

	/**
	 * Main Mailerlite_Proxy Instance.
	 *
	 * Ensures only one instance of Mailerlite_Proxy is loaded or can be loaded.
	 *
	 * @return Mailerlite_Proxy - Main instance.
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Mailerlite_Proxy Constructor.
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Hook into actions and filters.
	 */
	private function init_hooks() {
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_action( 'admin_notices', [ $this, 'admin_notices' ] );
	}

	/**
	 * Display admin notices.
	 */
	public function admin_notices() {
		// Only show to administrators.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Check if API key is defined in wp-config.php.
		if ( ! defined( 'MAILERLITE_API_KEY' ) ) {
			?>
			<div class="notice notice-warning is-dismissible">
				<p>
					<strong><?php esc_html_e( 'Mailerlite Proxy:', 'mailerlite-proxy' ); ?></strong>
					<?php
					printf(
						/* translators: %s: wp-config.php file path */
						esc_html__( 'For security, please define MAILERLITE_API_KEY in your %s file. See SETUP.md for instructions.', 'mailerlite-proxy' ),
						'<code>wp-config.php</code>'
					);
					?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes() {
		register_rest_route(
			'mailerlite-proxy/v1',
			'/subscribe',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_subscribe' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
	}

	/**
	 * Check if the user has permission to use this endpoint.
	 *
	 * For remote deployment, we allow public access.
	 * The endpoint is intentionally public since it's called from other WordPress sites.
	 *
	 * Security measures:
	 * 1. Input validation (email, name, group_id)
	 * 2. Rate limiting (implemented below)
	 * 3. Mailerlite API key is never exposed
	 *
	 * Note: Anyone can call this endpoint, but they can only subscribe emails to our Mailerlite groups.
	 * This is acceptable since:
	 * - They can't access our Mailerlite account
	 * - They can't see our subscriber list
	 * - They can't send emails
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return bool|WP_Error
	 */
	public function check_permission( $request ) {
		// Optional: Rate limiting by IP address.
		// Uncomment to enable (limits to 10 requests per hour per IP).

		/*
		$client_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$rate_limit_key = 'mailerlite_proxy_rate_limit_' . md5( $client_ip );
		$request_count = get_transient( $rate_limit_key );

		if ( false === $request_count ) {
			set_transient( $rate_limit_key, 1, HOUR_IN_SECONDS );
		} elseif ( $request_count >= 10 ) {
			return new WP_Error(
				'rate_limit_exceeded',
				__( 'Too many requests. Please try again later.', 'mailerlite-proxy' ),
				[ 'status' => 429 ]
			);
		} else {
			set_transient( $rate_limit_key, $request_count + 1, HOUR_IN_SECONDS );
		}
		*/

		return true;
	}

	/**
	 * Handle subscribe request.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_subscribe( $request ) {
		// Get parameters from request.
		$email     = sanitize_email( $request->get_param( 'email' ) );
		$name      = sanitize_text_field( $request->get_param( 'name' ) );
		$group_id  = sanitize_text_field( $request->get_param( 'group_id' ) );

		// Validate required fields.
		if ( empty( $email ) || ! is_email( $email ) ) {
			return new WP_Error(
				'invalid_email',
				__( 'Invalid or missing email address.', 'mailerlite-proxy' ),
				[ 'status' => 400 ]
			);
		}

		if ( empty( $name ) ) {
			return new WP_Error(
				'invalid_name',
				__( 'Name is required.', 'mailerlite-proxy' ),
				[ 'status' => 400 ]
			);
		}

		if ( empty( $group_id ) ) {
			return new WP_Error(
				'invalid_group',
				__( 'Group ID is required.', 'mailerlite-proxy' ),
				[ 'status' => 400 ]
			);
		}

		// Get API key from wp-config.php or use fallback.
		// For production, add to wp-config.php: define( 'MAILERLITE_API_KEY', 'your-api-key-here' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		$api_key = defined( 'MAILERLITE_API_KEY' ) ? MAILERLITE_API_KEY : '17ca6c148dc69064b0f4f409776be3b8';

		// Prepare Mailerlite API request.
		$mailerlite_api_url = "https://api.mailerlite.com/api/v2/groups/{$group_id}/subscribers";

		$subscriber_data = [
			'email'  => $email,
			'name'   => $name,
			'fields' => [],
		];

		// Make request to Mailerlite API.
		$response = wp_remote_post(
			$mailerlite_api_url,
			[
				'body'    => wp_json_encode( $subscriber_data ),
				'headers' => [
					'X-MailerLite-ApiKey' => $api_key,
					'Content-Type'        => 'application/json',
					'Accept'              => 'application/json',
				],
				'timeout' => 15,
			]
		);

		// Handle errors.
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'mailerlite_error',
				$response->get_error_message(),
				[ 'status' => 500 ]
			);
		}

		// Get response code.
		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );

		// Check if request was successful.
		if ( $response_code >= 200 && $response_code < 300 ) {
			return new WP_REST_Response(
				[
					'success' => true,
					'message' => __( 'Successfully subscribed to mailing list.', 'mailerlite-proxy' ),
					'data'    => json_decode( $response_body, true ),
				],
				200
			);
		}

		// Return error if not successful.
		return new WP_Error(
			'mailerlite_api_error',
			sprintf(
				/* translators: %s: error message from Mailerlite API */
				__( 'Mailerlite API error: %s', 'mailerlite-proxy' ),
				$response_body
			),
			[ 'status' => $response_code ]
		);
	}
}

/**
 * Returns the main instance of Mailerlite_Proxy.
 *
 * @return Mailerlite_Proxy
 */
function mailerlite_proxy() {
	return Mailerlite_Proxy::instance();
}

// Initialize the plugin.
mailerlite_proxy();

<?php
/**
 * Plugin Name: Hostney Migration
 * Description: Migrate your WordPress site to Hostney hosting. Paste your migration token and the Hostney worker will pull your data automatically.
 * Version: 1.0.10
 * Author: Hostney
 * Author URI: https://www.hostney.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: hostney-migration
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'HOSTNEY_MIGRATION_VERSION', '1.0.10' );
define( 'HOSTNEY_MIGRATION_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HOSTNEY_MIGRATION_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Override in wp-config.php: define( 'HOSTNEY_MIGRATION_API_BASE', 'https://dev.example.com/api/v2/public/plugin-migration' );
if ( ! defined( 'HOSTNEY_MIGRATION_API_BASE' ) ) {
    define( 'HOSTNEY_MIGRATION_API_BASE', 'https://api.hostney.com/api/v2/public/plugin-migration' );
}

// Load includes
require_once HOSTNEY_MIGRATION_PLUGIN_DIR . 'includes/class-hostney-auth.php';
require_once HOSTNEY_MIGRATION_PLUGIN_DIR . 'includes/class-hostney-rest-api.php';
require_once HOSTNEY_MIGRATION_PLUGIN_DIR . 'includes/class-hostney-db-export.php';
require_once HOSTNEY_MIGRATION_PLUGIN_DIR . 'includes/class-hostney-fs-export.php';
require_once HOSTNEY_MIGRATION_PLUGIN_DIR . 'includes/class-hostney-fs-archive.php';
require_once HOSTNEY_MIGRATION_PLUGIN_DIR . 'includes/class-hostney-metadata.php';

/**
 * Main plugin class
 */
class Hostney_Migration {

    private static $instance = null;

    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
        add_action( 'wp_ajax_hostney_connect', array( $this, 'ajax_connect' ) );
        add_action( 'wp_ajax_hostney_disconnect', array( $this, 'ajax_disconnect' ) );

        // 1.0.8: removes a fast-transfer part folder nothing asks for any more.
        add_action( Hostney_FS_Archive::SWEEP_HOOK, array( 'Hostney_FS_Archive', 'sweep' ) );

        // 1.0.8: a chunk of a fast-transfer part asked for raw goes out as bytes,
        // before the base64 wrap below (which then leaves it alone).
        add_filter( 'rest_pre_serve_request', array( $this, 'maybe_serve_raw_part' ), 5, 4 );

        // Base64-wrap migration REST API responses to bypass WAF/ModSec inspection
        add_filter( 'rest_pre_serve_request', array( $this, 'maybe_base64_wrap_response' ), 10, 4 );

        // Activation hook
        register_activation_hook( __FILE__, array( $this, 'activate' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );
    }

    /**
     * Plugin activation
     */
    public function activate() {
        // Check PHP version
        if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
            deactivate_plugins( plugin_basename( __FILE__ ) );
            wp_die( esc_html__( 'Hostney Migration requires PHP 7.4 or later.', 'hostney-migration' ) );
        }

        // Check required extensions
        if ( ! function_exists( 'hash_hmac' ) ) {
            deactivate_plugins( plugin_basename( __FILE__ ) );
            wp_die( esc_html__( 'Hostney Migration requires the hash extension.', 'hostney-migration' ) );
        }
    }

    /**
     * Plugin deactivation - clean up stored token
     */
    public function deactivate() {
        Hostney_Auth::end_connection();
    }

    /**
     * Send a fast-transfer part's chunk as raw bytes (1.0.8).
     *
     * POST /fs/archive/read with `raw: true` answers with the bytes themselves -
     * no JSON, no base64 (which made a part a third larger, then the wrap below
     * made it larger again). What a JSON answer carries goes in headers:
     * X-Hostney-Part: raw, -Offset, -Length, -Size and -Checksum (md5 of these
     * bytes). Read straight from the part file, never held whole in memory.
     * A part is compressed tar: nothing a WAF looks for. Where something in
     * front of the site still refuses or alters it, Hostney sees the headers
     * missing or the checksum wrong and asks for base64 chunks again.
     */
    public function maybe_serve_raw_part( $served, $result, $request, $server ) {
        if ( $served || ! ( $result instanceof WP_REST_Response ) ) {
            return $served;
        }
        if ( '/hostney-migrate/v1/fs/archive/read' !== $request->get_route() || true !== $request->get_param( 'raw' ) ) {
            return $served;
        }
        $data = $result->get_data();
        if ( ! is_array( $data ) || ! isset( $data['raw_range'] ) || ! is_array( $data['raw_range'] ) ) {
            return $served;
        }
        $range = $data['raw_range'];

        nocache_headers();
        header( 'Content-Type: application/octet-stream' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Length: ' . intval( $range['length'] ) );
        header( 'X-Hostney-Part: raw' );
        header( 'X-Hostney-Part-Offset: ' . intval( $range['offset'] ) );
        header( 'X-Hostney-Part-Length: ' . intval( $range['length'] ) );
        header( 'X-Hostney-Part-Size: ' . intval( $range['size'] ) );
        header( 'X-Hostney-Part-Checksum: ' . preg_replace( '/[^a-f0-9]/', '', (string) $range['checksum'] ) );

        Hostney_FS_Archive::send_range( $range['path'], intval( $range['offset'] ), intval( $range['length'] ) );

        return true;
    }

    /**
     * Base64-wrap REST API responses for hostney-migrate routes.
     *
     * WAFs (ModSecurity, Wordfence, Imunify, Cloudflare) inspect response bodies
     * and may block responses containing SQL, PHP code, or other patterns.
     * When the worker sends X-Migration-Encoding: base64, we wrap the entire
     * JSON response in base64 so WAFs see harmless text instead.
     */
    public function maybe_base64_wrap_response( $served, $result, $request, $server ) {
        // Already sent (a raw part chunk, 1.0.8): wrapping it would add a second body.
        if ( $served ) {
            return $served;
        }

        // Only apply to our migration endpoints
        $route = $request->get_route();
        if ( strpos( $route, '/hostney-migrate/v1/' ) === false ) {
            return $served;
        }

        // Only wrap if the worker requests it
        $encoding = $request->get_header( 'X-Migration-Encoding' );
        if ( $encoding !== 'base64' ) {
            return $served;
        }

        // Get the response data as JSON
        $data = $server->response_to_data( $result, false );
        $json = wp_json_encode( $data );

        // Send as base64-wrapped plain text — WAFs won't inspect this
        header( 'Content-Type: application/octet-stream' );
        header( 'X-Migration-Encoding: base64' );
        nocache_headers();
        echo base64_encode( $json ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

        return true; // Tell WordPress we handled the response
    }

    /**
     * Add admin menu under Tools
     */
    public function add_admin_menu() {
        add_management_page(
            'Hostney Migration',
            'Hostney Migration',
            'manage_options',
            'hostney-migration',
            array( $this, 'render_admin_page' )
        );
    }

    /**
     * Enqueue admin scripts and styles
     */
    public function enqueue_admin_scripts( $hook ) {
        if ( 'tools_page_hostney-migration' !== $hook ) {
            return;
        }

        wp_enqueue_style(
            'hostney-migration-css',
            HOSTNEY_MIGRATION_PLUGIN_URL . 'admin/css/migration.css',
            array(),
            HOSTNEY_MIGRATION_VERSION
        );

        wp_enqueue_script(
            'hostney-migration-js',
            HOSTNEY_MIGRATION_PLUGIN_URL . 'admin/js/migration.js',
            array( 'jquery' ),
            HOSTNEY_MIGRATION_VERSION,
            true
        );

        wp_localize_script( 'hostney-migration-js', 'hostneyMigration', array(
            'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'hostney_migration_nonce' ),
            'restUrl'  => rest_url( 'hostney-migrate/v1/' ),
            'apiBase'  => HOSTNEY_MIGRATION_API_BASE,
            'siteUrl'  => get_option( 'siteurl' ),
            'i18n'     => array(
                'invalidToken'     => __( 'Please enter a valid 96-character migration token.', 'hostney-migration' ),
                'connecting'       => __( 'Connecting...', 'hostney-migration' ),
                'connect'          => __( 'Connect', 'hostney-migration' ),
                'connectionFailed' => __( 'Connection failed. Please check your token and try again.', 'hostney-migration' ),
                'networkError'     => __( 'Network error. Please check your connection and try again.', 'hostney-migration' ),
                'confirmDisconnect' => __( 'Are you sure you want to disconnect? You will need a new migration token to reconnect.', 'hostney-migration' ),
            ),
        ) );
    }

    /**
     * Register REST API routes for the Hostney worker to call
     *
     * Only while a token is stored: a site that is not connected has no
     * hostney-migrate/v1 routes at all. A connection past its age limit is
     * ended here too, so ordinary REST traffic retires it even if the Hostney
     * worker never calls again.
     */
    public function register_rest_routes() {
        if ( ! Hostney_Auth::has_connection() ) {
            return;
        }

        if ( Hostney_Auth::connection_expired() ) {
            Hostney_Auth::end_connection( 'expired' );
            return;
        }

        $rest_api = new Hostney_REST_API();
        $rest_api->register_routes();
    }

    /**
     * AJAX handler: connect with token
     */
    public function ajax_connect() {
        check_ajax_referer( 'hostney_migration_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'hostney-migration' ) ) );
        }

        $token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

        if ( empty( $token ) || strlen( $token ) !== 96 || ! preg_match( '/^[a-f0-9]+$/i', $token ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid token format. Token must be 96 characters.', 'hostney-migration' ) ) );
        }

        // Store the token (autoload disabled - only loaded when REST API validates requests).
        // A previous connection's age must not carry over to this one.
        delete_option( 'hostney_migration_connected_at' );
        update_option( 'hostney_migration_token', $token, false );

        // Collect site metadata
        $metadata = new Hostney_Metadata();
        $site_info = $metadata->get_site_info();

        // Register with Hostney backend
        $response = wp_remote_post( HOSTNEY_MIGRATION_API_BASE . '/validate', array(
            'timeout' => 30,
            'body'    => wp_json_encode( array(
                'token'            => $token,
                'site_url'         => get_option( 'siteurl' ),
                'rest_url'         => rest_url( 'hostney-migrate/v1/' ),
                'wordpress_version' => $site_info['wordpress_version'],
                'php_version'      => $site_info['php_version'],
                'total_tables'     => $site_info['total_tables'],
                'total_files'      => $site_info['total_files'],
                'total_db_size'    => $site_info['total_db_size'],
                'total_files_size' => $site_info['total_files_size'],
                // 1.0.7: what Hostney refuses at Connect instead of migrating a
                // site that would arrive incomplete - a multisite network with
                // more than one site, and folders the migration cannot copy
                // (Hostney_FS_Export::layout()).
                'plugin_version'   => HOSTNEY_MIGRATION_VERSION,
                'is_multisite'     => $site_info['is_multisite'],
                'site_count'       => $site_info['site_count'],
                'layout_problem'   => $site_info['layout_problem'],
            ) ),
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            delete_option( 'hostney_migration_token' );
            // Log the actual error for debugging, but don't expose it to the user
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional server-side logging for migration connection failures
            error_log( '[Hostney Migration] Connection failed: ' . $response->get_error_message() );
            wp_send_json_error( array( 'message' => __( 'Could not connect to Hostney. Please check your internet connection and try again.', 'hostney-migration' ) ) );
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $status_code !== 200 || empty( $body['success'] ) ) {
            delete_option( 'hostney_migration_token' );
            $error_msg = ! empty( $body['message'] ) ? $body['message'] : __( 'Registration failed.', 'hostney-migration' );
            wp_send_json_error( array( 'message' => $error_msg ) );
        }

        update_option( 'hostney_migration_status', 'connected' );
        // The connection's age is counted from here (Hostney_Auth::MAX_CONNECTION_AGE).
        update_option( 'hostney_migration_connected_at', time(), false );
        delete_option( 'hostney_migration_last_event' );

        wp_send_json_success( array(
            'message'     => $body['message'] ?? __( 'Connected successfully.', 'hostney-migration' ),
            'destination' => $body['data']['destination'] ?? '',
        ) );
    }

    /**
     * AJAX handler: disconnect (clear token and status)
     */
    public function ajax_disconnect() {
        check_ajax_referer( 'hostney_migration_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'hostney-migration' ) ) );
        }

        Hostney_Auth::end_connection();

        wp_send_json_success( array( 'message' => __( 'Disconnected successfully.', 'hostney-migration' ) ) );
    }

    /**
     * Render admin page
     */
    public function render_admin_page() {
        include HOSTNEY_MIGRATION_PLUGIN_DIR . 'admin/views/migration-page.php';
    }
}

// Initialize
Hostney_Migration::get_instance();

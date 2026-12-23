<?php
/**
 * POST /wp-json/thesocialtap/v1/connect
 *
 * The hands-off setup connects the plugin without the person clicking
 * Connect: the site owner approved an application password on WordPress's own
 * "Authorize Application" page, and The Social Tap's server calls this route
 * with that password and a one-use connect code. The code goes through the
 * same exchange as the Connect button (TheSocialTap_Connect_Exchange).
 *
 * Only an administrator may call it, and only with a code the service issued
 * for this site: the exchange checks the site address against the code.
 *
 * @package TheSocialTap
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Connect_Rest {

    const NAMESPACE_V1 = 'thesocialtap/v1';

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
    }

    public static function register() {
        register_rest_route( self::NAMESPACE_V1, '/connect', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'connect' ),
            'permission_callback' => array( __CLASS__, 'allowed' ),
            'args' => array(
                'code' => array(
                    'type' => 'string',
                    'required' => true,
                    'validate_callback' => array( __CLASS__, 'valid_code' ),
                ),
            ),
        ) );
    }

    public static function allowed() {
        return current_user_can( 'manage_options' );
    }

    public static function valid_code( $value ) {
        return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{32,64}$/', $value );
    }

    /** HTTP status for a code the service refused: the caller sent something that will not work again. */
    const STATUS_REFUSED = 400;
    /** HTTP status when the service could not be reached or answered unusably: this site was only the gateway. */
    const STATUS_UPSTREAM = 502;

    public static function connect( $request ) {
        $code = sanitize_text_field( (string) $request->get_param( 'code' ) );
        $result = TheSocialTap_Connect_Exchange::exchange( $code );
        if ( is_wp_error( $result ) ) {
            $status = self::STATUS_UPSTREAM;
            if ( TheSocialTap_Connect_Exchange::ERROR_REFUSED === $result->get_error_code() ) {
                $status = self::STATUS_REFUSED;
            }
            return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => $status ) );
        }
        return rest_ensure_response( array(
            'connected' => true,
            'websiteId' => (string) get_option( 'thesocialtap_website_id', '' ),
            'pluginVersion' => THESOCIALTAP_VERSION,
        ) );
    }
}

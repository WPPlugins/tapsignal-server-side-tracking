<?php
/**
 * Exchanging a one-use connect code for the site's credential.
 *
 * Shared by the browser flow (the Connect button returns with tst_code) and
 * the REST route a hands-off setup uses (class-thesocialtap-connect-rest.php).
 *
 * @package TheSocialTap
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Connect_Exchange {

    /** No answer, or a server error: asking again later can work. */
    const ERROR_UNREACHABLE = 'thesocialtap_connect_unreachable';
    /** The service answered and refused the code (used, expired, or for another site). */
    const ERROR_REFUSED = 'thesocialtap_connect_refused';
    /** The service accepted the code but its answer cannot be used. */
    const ERROR_BAD_ANSWER = 'thesocialtap_connect_bad_answer';

    /**
     * Exchange the code and store the connection. Returns true, or a WP_Error
     * whose code says why it failed (one of the ERROR_ constants).
     *
     * @param string $code The one-use connect code.
     * @return true|WP_Error
     */
    public static function exchange( $code ) {
        $exchange = wp_remote_post( THESOCIALTAP_API_URL . '/wordpress/connect/exchange', array(
            'timeout' => 8,
            'redirection' => 0,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body' => wp_json_encode( array( 'code' => $code, 'siteUrl' => home_url( '/' ) ) ),
        ) );
        if ( is_wp_error( $exchange ) ) {
            return new WP_Error( self::ERROR_UNREACHABLE, __( 'The Social Tap could not be reached. Try again in a moment.', 'tapsignal-server-side-tracking' ) );
        }
        $status = (int) wp_remote_retrieve_response_code( $exchange );
        if ( $status >= 400 && $status < 500 ) {
            return new WP_Error( self::ERROR_REFUSED, __( 'The Social Tap did not accept this connect code.', 'tapsignal-server-side-tracking' ) );
        }
        if ( 200 !== $status ) {
            return new WP_Error( self::ERROR_UNREACHABLE, __( 'The Social Tap could not be reached. Try again in a moment.', 'tapsignal-server-side-tracking' ) );
        }
        $body = json_decode( wp_remote_retrieve_body( $exchange ), true );
        if ( ! is_array( $body ) || empty( $body['websiteId'] ) || empty( $body['webhookKey'] ) ) {
            return self::bad_answer();
        }
        $website_id = sanitize_text_field( $body['websiteId'] );
        $webhook_key = sanitize_text_field( $body['webhookKey'] );
        if ( ! TheSocialTap_Connect::valid_credentials( $website_id, $webhook_key ) ) {
            return self::bad_answer();
        }
        $previous_website_id = (string) get_option( 'thesocialtap_website_id', '' );
        if ( $previous_website_id !== $website_id ) {
            update_option( 'thesocialtap_delivery_started_at', time() );
            // Form entries that came in under the other project, or while the site
            // was not connected, stay out of this one.
            TheSocialTap_Form_Sources::restart_from_now();
            // What the service said about form entries, it said for the other
            // project; the status report below asks again for this one.
            delete_option( TheSocialTap_Form_Sources::OPTION );
            // Conversions from the site's own code that still wait belong to the
            // other project, also the ones an older version queued without one.
            if ( function_exists( 'as_unschedule_all_actions' ) ) {
                // By hook alone: with a group as well, Action Scheduler only matches tasks without arguments.
                as_unschedule_all_actions( TheSocialTap_Code_Rules::DELIVER_HOOK );
            }
            wp_unschedule_hook( TheSocialTap_Code_Rules::DELIVER_HOOK );
            // And their records: a cancelled task keeps its arguments.
            thesocialtap_delete_task_records();
            delete_option( 'thesocialtap_last_order_ack_at' );
            delete_option( 'thesocialtap_script_origin' );
            delete_option( 'thesocialtap_script_origin_checked' );
            delete_option( 'thesocialtap_status_last_sent' );
            delete_option( 'thesocialtap_meta_browser_source_effective' );
            delete_option( TheSocialTap_Status::ONBOARDING_COMPLETE_OPTION );
        }
        $website_name = isset( $body['websiteName'] ) ? sanitize_text_field( $body['websiteName'] ) : '';
        update_option( 'thesocialtap_website_id', $website_id );
        update_option( 'thesocialtap_website_name', $website_name, false );
        // The order credential is only needed by background deliveries, never on
        // a page load, so it is kept out of the autoloaded options.
        update_option( 'thesocialtap_webhook_key', $webhook_key, false );
        delete_option( TheSocialTap_Connect::IDENTITY_OPTION );
        delete_option( TheSocialTap_Connect::PREVIOUS_OPTION );
        TheSocialTap_Connect::store_identity( $body['connection'] ?? null );

        TheSocialTap_Script::refresh_script_origin();
        TheSocialTap_Status::report();
        return true;
    }

    private static function bad_answer() {
        return new WP_Error( self::ERROR_BAD_ANSWER, __( 'The Social Tap gave an answer the plugin cannot use. Try again in a moment.', 'tapsignal-server-side-tracking' ) );
    }
}

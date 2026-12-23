<?php
/**
 * Report installation capabilities to The Social Tap without exposing the
 * order credential in a browser URL or sending it in the request body.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Status {
    const STATUS_TTL = 12 * HOUR_IN_SECONDS;
    /**
     * While the onboarding is not known to be finished, the settings screen
     * asks again after this many seconds, so its "Continue onboarding" card
     * goes away soon after the merchant finishes in the app.
     */
    const ONBOARDING_STATUS_TTL = 300;
    /** `yes` or `no` from the last answer; absent while unknown (an older API). */
    const ONBOARDING_COMPLETE_OPTION = 'thesocialtap_onboarding_complete';
    const REPORT_TIMEOUT = 15;
    const ORDER_TOTAL_OPTION = 'thesocialtap_order_total';
    const LAST_ORDER_TOTAL_OPTION = 'thesocialtap_status_last_order_total';
    /** The conversion value choices, the same keys the settings screen offers. */
    const ORDER_TOTAL_BASES = array( 'total', 'excl_shipping', 'excl_tax', 'excl_tax_shipping' );

    public static function init() {
        add_action( 'init', array( __CLASS__, 'schedule' ) );
        add_action( 'thesocialtap_report_status', array( __CLASS__, 'report' ) );
    }

    public static function schedule() {
        if ( ! wp_next_scheduled( 'thesocialtap_report_status' ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'thesocialtap_report_status' );
        }
    }

    /**
     * The Meta browser source in effect. The values `tst` and `pmw` are fixed
     * by The Social Tap service (the `metaBrowserSource` report field).
     */
    public static function meta_browser_source( $pixel_manager_version ) {
        if ( $pixel_manager_version && 'pmw' === get_option( 'thesocialtap_meta_browser_source', 'tst' ) ) {
            return 'pmw';
        }
        return 'tst';
    }

    /**
     * Which order total the plugin reports as the conversion value. Anything
     * that is not one of the known choices is reported as `total`, because
     * that is what the order code then sends.
     */
    public static function order_total_basis() {
        $basis = (string) get_option( self::ORDER_TOTAL_OPTION, 'total' );
        if ( in_array( $basis, self::ORDER_TOTAL_BASES, true ) ) {
            return $basis;
        }
        return 'total';
    }

    public static function report_if_stale() {
        $last = (int) get_option( 'thesocialtap_status_last_sent', 0 );
        $last_version = (string) get_option( 'thesocialtap_status_last_version', '' );
        $desired = self::meta_browser_source( TheSocialTap_Pixel_Manager::version() );
        $effective = get_option( 'thesocialtap_meta_browser_source_effective', 'tst' );
        $basis_reported = self::order_total_basis() === (string) get_option( self::LAST_ORDER_TOTAL_OPTION, '' );
        $ttl = self::STATUS_TTL;
        if ( 'no' === self::onboarding_complete() ) {
            $ttl = self::ONBOARDING_STATUS_TTL;
        }
        if ( time() - $last < $ttl && $desired === $effective && THESOCIALTAP_VERSION === $last_version
            && $basis_reported ) {
            return;
        }
        self::report();
    }

    /**
     * Whether the onboarding in The Social Tap is finished for this project:
     * `yes`, `no`, or an empty string when the service has not said (an API
     * from before it answered this, or no report accepted yet).
     */
    public static function onboarding_complete() {
        $value = (string) get_option( self::ONBOARDING_COMPLETE_OPTION, '' );
        if ( 'yes' === $value || 'no' === $value ) {
            return $value;
        }
        return '';
    }

    /** Keep what the answer says; an answer without the field keeps the stored value. */
    private static function store_onboarding_complete( $body ) {
        if ( ! isset( $body['onboardingComplete'] ) || ! is_bool( $body['onboardingComplete'] ) ) {
            return;
        }
        $value = 'no';
        if ( $body['onboardingComplete'] ) {
            $value = 'yes';
        }
        update_option( self::ONBOARDING_COMPLETE_OPTION, $value, false );
    }

    public static function report() {
        $website_id = (string) get_option( 'thesocialtap_website_id', '' );
        $key = (string) get_option( 'thesocialtap_webhook_key', '' );
        if ( '' === $website_id || '' === $key ) {
            return false;
        }

        $site_url = home_url( '/' );
        $sent_at = time();
        $woocommerce_active = class_exists( 'WooCommerce' );
        $pixel_manager_version = TheSocialTap_Pixel_Manager::version();
        $meta_browser_source = self::meta_browser_source( $pixel_manager_version );
        $order_total_basis = self::order_total_basis();
        $other_tracking_plugins = TheSocialTap_Tracking_Plugins::active();
        $consent_plugins = TheSocialTap_Consent_Plugins::active();
        // The canonical form and the field names below are fixed by The
        // Social Tap service, which verifies the signature. orderTotalBasis and
        // otherTrackingPlugins are deliberately outside it: plain,
        // non-sensitive facts (which total is the conversion value, which
        // other tracking plugins are active), and leaving the seven signed
        // lines alone means this report verifies on every service version.
        $canonical = implode( "\n", array(
            $website_id,
            $site_url,
            THESOCIALTAP_VERSION,
            $woocommerce_active ? '1' : '0',
            (string) $pixel_manager_version,
            $meta_browser_source,
            (string) $sent_at,
        ) );
        $payload = array(
            'websiteId'            => $website_id,
            'siteUrl'              => $site_url,
            'pluginVersion'        => THESOCIALTAP_VERSION,
            'wooCommerceActive'    => $woocommerce_active,
            'pixelManagerVersion'  => $pixel_manager_version,
            'metaBrowserSource'    => $meta_browser_source,
            'orderTotalBasis'      => $order_total_basis,
            'otherTrackingPlugins' => $other_tracking_plugins,
            // Outside the signed form too: which consent banner plugin is
            // active, so the dashboard can warn when there is none.
            'consentPlugins'       => $consent_plugins,
            'sentAt'               => $sent_at,
            'signature'            => hash_hmac( 'sha256', $canonical, $key ),
        );
        // Outside the signed form as well: the site's forms by name, with
        // how many entries each got, for the form picker in The Social Tap.
        // Left out when no supported form system is active.
        $form_sources = TheSocialTap_Form_Sources::report();
        if ( null !== $form_sources ) {
            $payload['formSources'] = $form_sources;
        }
        $response = wp_remote_post( THESOCIALTAP_API_URL . '/wordpress/status', array(
            // The API sets up the Google Ads conversion actions before it
            // answers, which can take several seconds on a cold token.
            'timeout' => self::REPORT_TIMEOUT,
            'redirection' => 0,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( $payload ),
        ) );
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
            return false;
        }
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( is_array( $body ) ) {
            TheSocialTap_Connect::store_identity( $body['connection'] ?? null );
            self::store_onboarding_complete( $body );
            TheSocialTap_Consent_Plugins::store_consent_default( $body );
            TheSocialTap_Form_Sources::store_answer( $body );
        }
        update_option( 'thesocialtap_status_last_sent', $sent_at, false );
        update_option( 'thesocialtap_status_last_version', THESOCIALTAP_VERSION, false );
        update_option( 'thesocialtap_meta_browser_source_effective', $meta_browser_source );
        update_option( self::LAST_ORDER_TOTAL_OPTION, $order_total_basis, false );
        return true;
    }
}

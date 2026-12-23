<?php
/** Detection of, and compatibility hooks for, Pixel Manager for WooCommerce. */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Pixel_Manager {
    public static function init() {
        // Pixel Manager supports this browser Purchase filter. A cash on
        // delivery order can reach Processing before any payment is collected.
        add_filter( 'pmw_conversion_prevention', array( __CLASS__, 'prevent_unpaid_purchase' ), 10, 2 );
    }

    /**
     * The running Pixel Manager version, or null when it is not active.
     *
     * Pixel Manager defines PMW_CURRENT_VERSION when it loads (on
     * plugins_loaded), in its free and its paid edition alike. Reading a
     * constant costs nothing, so this is safe on every front-end page. Before
     * plugins_loaded has run it reports null.
     */
    public static function version() {
        if ( ! defined( 'PMW_CURRENT_VERSION' ) ) {
            return null;
        }
        $version = (string) constant( 'PMW_CURRENT_VERSION' );
        return '' === $version ? null : $version;
    }

    public static function prevent_unpaid_purchase( $prevent, $order ) {
        if ( $prevent || 'pmw' !== get_option( 'thesocialtap_meta_browser_source_effective', 'tst' ) ) {
            return $prevent;
        }
        if ( ! $order || ! method_exists( $order, 'get_payment_method' )
            || 'cod' !== $order->get_payment_method() ) {
            return $prevent;
        }
        return ! $order->get_date_paid();
    }
}

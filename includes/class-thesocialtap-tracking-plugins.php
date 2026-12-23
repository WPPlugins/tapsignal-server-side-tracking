<?php
/**
 * Detection of other plugins that send Meta or Google events themselves.
 *
 * A second sender makes the ad accounts count every sale twice, so The Social
 * Tap asks the merchant to switch it off. Pixel Manager is not in this list:
 * it is reported on its own (pixelManagerVersion), because its settings
 * decide what it may keep doing.
 *
 * Detection is by the folder a plugin is installed in. Nothing is read from
 * the other plugin's settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Tracking_Plugins {
    /**
     * Plugin folder => display name. The folder names are the slugs on
     * WordPress.org (PixelYourSite Pro is sold outside it). The folder is sent
     * as `slug` and is fixed by The Social Tap service.
     */
    const KNOWN = array(
        'pixelyoursite'                             => 'PixelYourSite',
        'pixelyoursite-pro'                         => 'PixelYourSite Pro',
        'facebook-for-woocommerce'                  => 'Meta for WooCommerce',
        'google-listings-and-ads'                   => 'Google for WooCommerce',
        'google-site-kit'                           => 'Site Kit by Google',
        'duracelltomi-google-tag-manager'           => 'GTM4WP',
        'enhanced-e-commerce-for-woocommerce-store' => 'Conversios',
    );

    /**
     * The active ones, as `slug`, `name` and `version` (an empty string when
     * the header cannot be read). Network-activated plugins count too.
     */
    public static function active() {
        $found = array();
        foreach ( self::active_plugin_files() as $plugin_file ) {
            $folder = strtok( $plugin_file, '/' );
            if ( false === $folder || ! isset( self::KNOWN[ $folder ] ) || isset( $found[ $folder ] ) ) {
                continue;
            }
            $found[ $folder ] = array(
                'slug'    => $folder,
                'name'    => self::KNOWN[ $folder ],
                'version' => self::version( $plugin_file ),
            );
        }
        return array_values( $found );
    }

    /** Plugin files like `pixelyoursite/facebook-pixel-master.php`. */
    private static function active_plugin_files() {
        $files = (array) get_option( 'active_plugins', array() );
        if ( function_exists( 'is_multisite' ) && is_multisite() ) {
            $files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
        }
        return array_filter( array_map( 'strval', $files ) );
    }

    private static function version( $plugin_file ) {
        if ( ! defined( 'WP_PLUGIN_DIR' ) || ! function_exists( 'get_file_data' ) ) {
            return '';
        }
        $path = WP_PLUGIN_DIR . '/' . $plugin_file;
        if ( ! is_readable( $path ) ) {
            return '';
        }
        $data = get_file_data( $path, array( 'Version' => 'Version' ) );
        return substr( sanitize_text_field( (string) ( $data['Version'] ?? '' ) ), 0, 32 );
    }
}

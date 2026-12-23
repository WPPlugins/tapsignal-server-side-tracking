<?php
/**
 * Tell The Social Tap promptly when something that changes the installation's
 * capabilities happens: this plugin is activated, WooCommerce, Pixel Manager
 * or another tracking plugin is switched on or off, or the Meta browser source
 * is changed.
 *
 * Without this, a merchant who activates WooCommerce after connecting waits up
 * to a day (the daily status report) before the onboarding sees the shop.
 *
 * Nothing here calls the API directly. Each change only marks the status as
 * dirty, and the next admin request sends one report. That keeps a slow or
 * failing API out of the request that made the change.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Lifecycle {
    const STATUS_DIRTY_OPTION = 'thesocialtap_status_dirty';
    /** The plugin version a report was last attempted for, so a failing API is tried once per version. */
    const VERSION_ATTEMPTED_OPTION = 'thesocialtap_status_version_attempted';

    /**
     * WooCommerce, every Pixel Manager edition and every plugin in
     * TheSocialTap_Tracking_Plugins::KNOWN, by the folder it is installed in.
     */
    const WATCHED_PLUGIN_PREFIXES = array(
        'woocommerce/',
        // Its forms are reported for the form picker (TheSocialTap_Form_Sources).
        'gravityforms/',
        'woocommerce-google-adwords-conversion-tracking-tag/',
        'pixel-manager-pro-for-woocommerce/',
        'woocommerce-pixel-manager/',
        'woocommerce-pixel-manager-free/',
        'pixelyoursite/',
        'pixelyoursite-pro/',
        'facebook-for-woocommerce/',
        'google-listings-and-ads/',
        'google-site-kit/',
        'duracelltomi-google-tag-manager/',
        'enhanced-e-commerce-for-woocommerce-store/',
    );

    /** This plugin's basename as WordPress reports it, whatever folder it was installed in. */
    private static $plugin_basename = '';

    public static function init( $plugin_file ) {
        self::$plugin_basename = plugin_basename( $plugin_file );
        register_activation_hook( $plugin_file, array( __CLASS__, 'mark_status_dirty' ) );
        add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_toggled' ) );
        add_action( 'deactivated_plugin', array( __CLASS__, 'on_plugin_toggled' ) );
        add_action( 'add_option_thesocialtap_meta_browser_source', array( __CLASS__, 'mark_status_dirty' ), 10, 0 );
        add_action( 'update_option_thesocialtap_meta_browser_source', array( __CLASS__, 'mark_status_dirty' ), 10, 0 );
        add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrade' ), 10, 2 );
        add_action( 'admin_init', array( __CLASS__, 'report_if_dirty' ), 30 );
    }

    /**
     * An update replaces the plugin without activating it, so the dashboard
     * kept showing the old version until the daily report (staging T3-F9:
     * 1.5.2 shown after installing 1.5.4). The upgrader names what it updated,
     * by basename, so compare against our own basename rather than a folder
     * name: WordPress.org installs this plugin as tapsignal-server-side-tracking/.
     */
    public static function on_upgrade( $upgrader, $options ) {
        if ( ! is_array( $options ) || ( $options['type'] ?? '' ) !== 'plugin' ) {
            return;
        }
        $plugins = (array) ( $options['plugins'] ?? array() );
        if ( isset( $options['plugin'] ) ) {
            $plugins[] = $options['plugin'];
        }
        if ( '' !== self::$plugin_basename && in_array( self::$plugin_basename, array_map( 'strval', $plugins ), true ) ) {
            self::mark_status_dirty();
        }
    }

    /**
     * Whether this version of the plugin was never reported. Catches every
     * way a new version arrives (an upload, FTP, a host's auto-update) that
     * no hook announces, and asks once per version.
     */
    public static function version_unreported() {
        if ( ! defined( 'THESOCIALTAP_VERSION' ) || ! get_option( 'thesocialtap_website_id', '' ) ) {
            return false;
        }
        if ( THESOCIALTAP_VERSION === (string) get_option( 'thesocialtap_status_last_version', '' ) ) {
            return false;
        }
        return THESOCIALTAP_VERSION !== (string) get_option( self::VERSION_ATTEMPTED_OPTION, '' );
    }

    public static function mark_status_dirty() {
        update_option( self::STATUS_DIRTY_OPTION, 1, false );
    }

    /**
     * The request that (de)activates a plugin still has the old plugin list
     * loaded: WooCommerce's class exists until the next request. So mark the
     * status dirty here and report on the next admin request.
     */
    public static function on_plugin_toggled( $plugin ) {
        if ( ! self::is_watched( (string) $plugin ) ) {
            return;
        }
        self::mark_status_dirty();
    }

    public static function report_if_dirty() {
        // admin_init also runs for admin-ajax.php and admin-post.php, where a
        // logged-out visitor can arrive; only a real admin page load reports.
        if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( ! get_option( self::STATUS_DIRTY_OPTION ) && ! self::version_unreported() ) {
            return;
        }
        if ( defined( 'THESOCIALTAP_VERSION' ) ) {
            update_option( self::VERSION_ATTEMPTED_OPTION, THESOCIALTAP_VERSION, false );
        }
        // One attempt only: a failing API must not slow every admin page. The
        // daily report and the settings screen keep trying, and the dashboard
        // shows a stale heartbeat when they fail too.
        delete_option( self::STATUS_DIRTY_OPTION );
        TheSocialTap_Status::report();
    }

    public static function is_watched( $plugin ) {
        foreach ( self::WATCHED_PLUGIN_PREFIXES as $prefix ) {
            if ( 0 === strpos( $plugin, $prefix ) ) {
                return true;
            }
        }
        // A consent banner switched on or off changes whether the browser
        // half can fire at all (TheSocialTap_Consent_Plugins).
        if ( class_exists( 'TheSocialTap_Consent_Plugins' ) ) {
            return isset( TheSocialTap_Consent_Plugins::KNOWN[ strtok( $plugin, '/' ) ] );
        }
        return false;
    }
}

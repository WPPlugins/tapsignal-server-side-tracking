<?php
/**
 * Which consent banner (CMP) plugin is active, and the warning when there is
 * none while the browser half waits for consent.
 *
 * Staging T3-X4 (7 November 2026): the test shop defaulted consent to denied
 * and had no banner, so no visitor could ever grant it. The browser half (our
 * Meta pixel and Google tag) stayed silent on every page and nothing anywhere
 * said why. The project's consent default lives in The Social Tap; the status
 * answer hands it to the plugin (`browserConsentDefault`), and the plugin knows
 * which plugins are active.
 *
 * Detection is by the folder a plugin is installed in, as for the tracking
 * plugins. A banner loaded another way (a theme, Google Tag Manager, a pasted
 * script) is not seen, so the warning says "no consent plugin found", not "no
 * banner".
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Consent_Plugins {

    /** `granted` or `denied`, from the last status answer; absent while unknown. */
    const CONSENT_DEFAULT_OPTION = 'thesocialtap_browser_consent_default';
    /** How the project asks consent (websites.consent_banner), from the status answer: custom is an own banner. */
    const CONSENT_BANNER_OPTION = 'thesocialtap_consent_banner';

    /** Plugin folder => display name. Folder names are the WordPress.org slugs. */
    const KNOWN = array(
        'cookiebot'                       => 'Cookiebot',
        'complianz-gdpr'                  => 'Complianz',
        'complianz-gdpr-premium'          => 'Complianz Premium',
        'cookie-law-info'                 => 'CookieYes',
        'real-cookie-banner'              => 'Real Cookie Banner',
        'real-cookie-banner-pro'          => 'Real Cookie Banner Pro',
        'borlabs-cookie'                  => 'Borlabs Cookie',
        'cookie-notice'                   => 'Cookie Notice & Compliance',
        'gdpr-cookie-compliance'          => 'GDPR Cookie Compliance',
        'iubenda-cookie-law-solution'     => 'iubenda',
        'uk-cookie-consent'               => 'Termly',
        'cookie-script-com'               => 'Cookie-Script',
        'usercentrics-cmp'                => 'Usercentrics',
        'onetrust-cookie-consent'         => 'OneTrust',
        'wpconsent-cookies-banner-privacy-suite' => 'WPConsent',
        'consent-magic'                   => 'Consent Magic',
    );

    public static function init() {
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
    }

    /** The active consent plugins, as `slug` and `name`. */
    public static function active() {
        $files = (array) get_option( 'active_plugins', array() );
        if ( function_exists( 'is_multisite' ) && is_multisite() ) {
            $files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
        }
        $found = array();
        foreach ( $files as $file ) {
            $folder = strtok( (string) $file, '/' );
            if ( false === $folder || ! isset( self::KNOWN[ $folder ] ) || isset( $found[ $folder ] ) ) {
                continue;
            }
            $found[ $folder ] = array( 'slug' => $folder, 'name' => self::KNOWN[ $folder ] );
        }
        return array_values( $found );
    }

    /** Keep the project's consent default from a status answer; an answer without it keeps the stored one. */
    public static function store_consent_default( $body ) {
        if ( is_array( $body ) && array_key_exists( 'consentBanner', $body ) ) {
            // How the project asks consent: "custom" is an own banner that calls the consent API, which no plugin scan can see.
            update_option( self::CONSENT_BANNER_OPTION, is_string( $body['consentBanner'] ) ? sanitize_key( $body['consentBanner'] ) : '', false );
        }
        if ( ! is_array( $body ) || ! isset( $body['browserConsentDefault'] ) ) {
            return;
        }
        if ( in_array( $body['browserConsentDefault'], array( 'granted', 'denied' ), true ) ) {
            // Read only by the admin notice, so not loaded on every page.
            update_option( self::CONSENT_DEFAULT_OPTION, $body['browserConsentDefault'], false );
        }
    }

    /** Consent starts denied and no consent plugin is active: no advertising tag loads in the browser. */
    public static function banner_missing() {
        if ( 'custom' === get_option( self::CONSENT_BANNER_OPTION, '' ) ) {
            return false;
        }
        return 'denied' === get_option( self::CONSENT_DEFAULT_OPTION, '' ) && empty( self::active() );
    }

    /** On this plugin's own settings screen only. */
    public static function render_notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only: the admin page slug decides whether this notice is shown on this plugin's settings screen. Nothing is stored or changed.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( TheSocialTap_Settings::PAGE_SLUG !== $page || ! self::banner_missing() ) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>'
            . esc_html__( 'Consent starts as denied and no consent banner plugin was found.', 'tapsignal-server-side-tracking' )
            . '</strong></p><p>'
            . esc_html__( 'Only banner plugins are detected. If your banner is not loaded by a plugin, you can ignore this; otherwise no visitor can make a choice. No advertising tag is loaded in the browser. The tracking script still sets its visitor cookie, and its click-ID cookies unless your project switched those off. Its events are still sent to The Social Tap and forwarded, unless your project\'s default for statistics is "denied" too: the script then holds its events until a visitor accepts, so nothing is measured. An order without a known choice is reported to The Social Tap but forwarded to no advertising platform. Install a consent banner plugin, or change the consent default in The Social Tap.', 'tapsignal-server-side-tracking' )
            . '</p></div>';
    }
}

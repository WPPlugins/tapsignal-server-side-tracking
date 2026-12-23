<?php
/**
 * The visitor's answer to the consent banner, read from the banner's own
 * cookies at checkout.
 *
 * Our own consent cookies are not enough. CookieYes files `_tst_cmp_consent`
 * and our visitor id under "other" and deletes them until the visitor agrees
 * (staging test shop, 13 and 14 December 2026). A visitor who refused then
 * reached the order with no choice at all, and the order went to the ad
 * platforms that do not require a stated "yes". A banner never deletes its own
 * record of the answer, because it needs it itself.
 *
 * Read the same way as the tracking script reads these banners in the browser:
 * only an answered banner counts, and what the visitor did not allow is
 * refused, except statistics in Complianz without a cookie, which a site that
 * does not ask for statistics never writes. Each method returns the choice per
 * purpose (`granted`, `denied` or `unknown`), or null when that banner has no
 * answer on this request.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Banner_Consent {

    /** CookieYes: `consentid:...,action:yes,analytics:no,advertisement:no`. */
    const COOKIEYES_COOKIE = 'cookieyes-consent';

    /** Cookiebot: `{stamp:'...',necessary:true,statistics:false,marketing:false,method:'explicit',...}`. */
    const COOKIEBOT_COOKIE = 'CookieConsent';

    /** Cookiebot's value for a visitor outside a region that needs consent: everything is allowed. */
    const COOKIEBOT_NOT_REQUIRED = '-1';

    /** Complianz writes `{prefix}banner-status`, `{prefix}marketing` and `{prefix}statistics`. */
    const COMPLIANZ_PREFIX = 'cmplz_';

    /** Every answered banner on this request, one choice each. */
    public static function choices() {
        $choices = array();
        foreach ( array( self::cookieyes(), self::cookiebot(), self::complianz() ) as $choice ) {
            if ( null !== $choice ) {
                $choices[] = $choice;
            }
        }
        return $choices;
    }

    public static function cookieyes() {
        $raw = self::cookie( self::COOKIEYES_COOKIE );
        if ( '' === $raw ) {
            return null;
        }
        $pairs = array();
        foreach ( explode( ',', rawurldecode( $raw ) ) as $item ) {
            $separator = strpos( $item, ':' );
            if ( false === $separator || 0 === $separator ) {
                continue;
            }
            $pairs[ trim( substr( $item, 0, $separator ) ) ] = trim( substr( $item, $separator + 1 ) );
        }
        if ( ! isset( $pairs['action'] ) || 'yes' !== $pairs['action'] ) {
            return null;
        }
        return array(
            'analytics' => self::granted_when( isset( $pairs['analytics'] ) && 'yes' === $pairs['analytics'] ),
            'marketing' => self::granted_when( isset( $pairs['advertisement'] ) && 'yes' === $pairs['advertisement'] ),
        );
    }

    public static function cookiebot() {
        $raw = rawurldecode( self::cookie( self::COOKIEBOT_COOKIE ) );
        if ( self::COOKIEBOT_NOT_REQUIRED === $raw ) {
            return array( 'analytics' => 'granted', 'marketing' => 'granted' );
        }
        if ( ! preg_match( '/statistics:(true|false)/', $raw, $statistics ) || ! preg_match( '/marketing:(true|false)/', $raw, $marketing ) ) {
            return null;
        }
        return array(
            'analytics' => self::granted_when( 'true' === $statistics[1] ),
            'marketing' => self::granted_when( 'true' === $marketing[1] ),
        );
    }

    public static function complianz() {
        if ( 'dismissed' !== self::cookie( self::COMPLIANZ_PREFIX . 'banner-status' ) ) {
            return null;
        }
        $statistics = self::cookie( self::COMPLIANZ_PREFIX . 'statistics' );
        $analytics  = 'unknown';
        if ( 'allow' === $statistics ) {
            $analytics = 'granted';
        }
        if ( 'deny' === $statistics ) {
            $analytics = 'denied';
        }
        return array(
            'analytics' => $analytics,
            'marketing' => self::granted_when( 'allow' === self::cookie( self::COMPLIANZ_PREFIX . 'marketing' ) ),
        );
    }

    private static function granted_when( $allowed ) {
        if ( $allowed ) {
            return 'granted';
        }
        return 'denied';
    }

    private static function cookie( $name ) {
        if ( ! isset( $_COOKIE[ $name ] ) ) {
            return '';
        }
        return sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
    }
}

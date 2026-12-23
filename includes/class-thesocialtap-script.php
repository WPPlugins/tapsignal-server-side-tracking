<?php
/**
 * Tracking script loader for The Social Tap plugin.
 *
 * Two things the loader has to get right, because neither fails visibly:
 *
 * 1. **The script origin.** The tracking script reads its own origin from the
 *    `src` of its tag, and that origin is where every event is sent. Loading it
 *    from a hardcoded shared origin would silently disable first-party
 *    tracking for a customer who has it set up on their own subdomain.
 *
 * 2. **A call that arrives before the script.** The loader defines
 *    `window.TheSocialTap.consent()`, `.track()` and `.setUserData()` as a
 *    queue up front, so a cookie banner or a conversion that fires early is
 *    remembered instead of lost. Optimisation plugins are told not to delay
 *    the loader, otherwise the queue would arrive after those calls.
 *
 * The loader is the same shape as the snippet The Social Tap app hands out.
 * What has to stay identical: the consent queue, the `__TST_LOADED` check, and
 * the fallback to the shared origin.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Script {

    /** How long a fetched script origin is trusted before we ask again. */
    const ORIGIN_TTL = HOUR_IN_SECONDS;

    const HANDLE = 'thesocialtap-loader';

    /** The global that assets/loader.js reads its values from, set by wp_localize_script. */
    const CONFIG_OBJECT = 'TheSocialTapLoader';

    /**
     * Initialize script hooks.
     */
    public static function init() {
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_loader' ), 1 );
        add_action( 'thesocialtap_refresh_script_origin', array( __CLASS__, 'refresh_script_origin' ) );

        // Caching and optimisation plugins delay or defer scripts until the
        // visitor interacts. Our loader defines TheSocialTap.consent/track/
        // setUserData; delayed, the merchant's own inline code (a cookie banner,
        // a thank-you page reporting its conversion) runs first and finds no
        // object, and the call is lost without an error anyone sees.
        add_filter( 'rocket_delay_js_exclusions', array( __CLASS__, 'add_optimizer_exclusions' ) );
        add_filter( 'rocket_exclude_defer_js', array( __CLASS__, 'add_optimizer_exclusions' ) );
        add_filter( 'rocket_exclude_js', array( __CLASS__, 'add_optimizer_exclusions' ) );
        add_filter( 'litespeed_optm_js_defer_exc', array( __CLASS__, 'add_optimizer_exclusions' ) );
        add_filter( 'litespeed_optimize_js_excludes', array( __CLASS__, 'add_optimizer_exclusions' ) );
        add_filter( 'autoptimize_filter_js_exclude', array( __CLASS__, 'add_autoptimize_exclusions' ) );
    }

    /**
     * What identifies our loader to an optimiser: the loader file's path, and
     * the inline data and queue names, which those plugins match against
     * inline script content.
     */
    public static function optimizer_exclusions() {
        $loader_path = (string) wp_parse_url( THESOCIALTAP_PLUGIN_URL . 'assets/loader.js', PHP_URL_PATH );
        return array_values( array_filter( array( $loader_path, self::CONFIG_OBJECT, 'TheSocialTapQ' ) ) );
    }

    /**
     * WP Rocket and LiteSpeed Cache pass an array of exclusions.
     *
     * @param mixed $excluded The exclusions so far.
     * @return array
     */
    public static function add_optimizer_exclusions( $excluded ) {
        if ( ! is_array( $excluded ) ) {
            $excluded = array();
        }
        return array_values( array_unique( array_merge( $excluded, self::optimizer_exclusions() ) ) );
    }

    /**
     * Autoptimize passes a comma-separated string.
     *
     * @param mixed $excluded The exclusions so far.
     * @return string
     */
    public static function add_autoptimize_exclusions( $excluded ) {
        $current = array_filter( array_map( 'trim', explode( ',', (string) $excluded ) ) );
        return implode( ', ', array_values( array_unique( array_merge( $current, self::optimizer_exclusions() ) ) ) );
    }

    /**
     * The origin to load the script from.
     *
     * Cached in an option because this runs on every front-end page render and
     * must never make an HTTP call there. The refresh happens on a schedule and
     * when an administrator opens the settings screen, both away from the
     * visitor's request.
     *
     * Falls back to the shared origin whenever we have nothing, so a site that
     * cannot reach the API keeps measuring.
     */
    public static function script_origin() {
        $stored = get_option( 'thesocialtap_script_origin', '' );
        if ( is_string( $stored ) && '' !== $stored ) {
            return $stored;
        }
        return THESOCIALTAP_API_URL;
    }

    /**
     * Ask the API where the script should be loaded from.
     *
     * Public endpoint, keyed on the website id, which is public anyway: it sits
     * in the page source of every visitor. Returns true when something was
     * stored, so the caller can tell "asked and answered" from "could not ask".
     */
    public static function refresh_script_origin() {
        $website_id = (string) get_option( 'thesocialtap_website_id', '' );
        if ( '' === $website_id ) {
            return false;
        }

        $response = wp_remote_get(
            THESOCIALTAP_API_URL . '/events/config/' . rawurlencode( $website_id ),
            // A redirect is not followed: the answer decides where every
            // visitor's script comes from, so only the API itself may give it.
            array( 'timeout' => 5, 'redirection' => 0 )
        );

        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
            return false;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $body ) ) {
            return false;
        }

        // Absent and null both mean "use the shared origin". Absent can also
        // mean an older API, and that reads the same way, which is what we want.
        $returned = '';
        if ( isset( $body['scriptOrigin'] ) && is_string( $body['scriptOrigin'] ) ) {
            $returned = $body['scriptOrigin'];
        }
        $home = wp_parse_url( home_url() );
        $site_host = is_array( $home ) && isset( $home['host'] ) ? (string) $home['host'] : '';

        // Read by the loader on every public page, so it stays autoloaded.
        update_option( 'thesocialtap_script_origin', self::accepted_origin( $returned, THESOCIALTAP_API_URL, $site_host ) );
        update_option( 'thesocialtap_script_origin_checked', time(), false );
        return true;
    }

    /**
     * Decide which origin a returned script origin may become.
     *
     * The string ends up in a script src on every page, so it is never trusted
     * blindly. Accepted: https, and a host that is either the API's own host or
     * the site's own host or one of its subdomains (the customer's first-party
     * tracking domain). Anything else falls back to the API origin.
     */
    public static function accepted_origin( $origin, $api_url, $site_host ) {
        $fallback = untrailingslashit( $api_url );
        $parts = wp_parse_url( (string) $origin );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
            return $fallback;
        }
        if ( 'https' !== strtolower( $parts['scheme'] ) ) {
            return $fallback;
        }
        $host = strtolower( $parts['host'] );

        $api = wp_parse_url( $api_url );
        $api_host = is_array( $api ) && isset( $api['host'] ) ? strtolower( $api['host'] ) : '';
        if ( '' !== $api_host && $host === $api_host ) {
            return $fallback;
        }

        $own_host = strtolower( (string) $site_host );
        if ( 0 === strpos( $own_host, 'www.' ) ) {
            $own_host = substr( $own_host, 4 );
        }
        if ( '' === $own_host ) {
            return $fallback;
        }
        $own_suffix = '.' . $own_host;
        $is_subdomain = strlen( $host ) > strlen( $own_suffix )
            && substr( $host, -strlen( $own_suffix ) ) === $own_suffix;
        if ( $host === $own_host || $is_subdomain ) {
            return 'https://' . $host;
        }
        return $fallback;
    }

    /** Refresh when the cached value is older than the TTL. Safe to call often. */
    public static function refresh_script_origin_if_stale() {
        $checked = (int) get_option( 'thesocialtap_script_origin_checked', 0 );
        if ( ( time() - $checked ) < self::ORIGIN_TTL ) {
            return;
        }
        self::refresh_script_origin();
    }

    /**
     * Is this visitor one of the shop's own people? The rule itself lives in
     * TheSocialTap_Exclusion, which every sender asks.
     */
    public static function visitor_is_excluded() {
        return TheSocialTap_Exclusion::visitor_is_excluded();
    }

    /**
     * Enqueue the loader in the <head> and hand it this site's values.
     *
     * The loader is a static file (assets/loader.js). It runs synchronously,
     * as the inline loader before it did, so `TheSocialTap.consent()` exists
     * before a cookie banner further down the page can call it. The tracking
     * script the loader injects is the part that loads asynchronously.
     */
    public static function enqueue_loader() {
        if ( is_admin() || self::visitor_is_excluded() ) {
            return;
        }

        $website_id = (string) get_option( 'thesocialtap_website_id', '' );
        if ( '' === $website_id ) {
            return;
        }

        wp_enqueue_script( self::HANDLE, THESOCIALTAP_PLUGIN_URL . 'assets/loader.js', array(), THESOCIALTAP_VERSION, false );
        wp_localize_script( self::HANDLE, self::CONFIG_OBJECT, self::loader_config( $website_id ) );
    }

    /**
     * The data-tst-* attributes the tracking script reads. The attribute names
     * and values are fixed by The Social Tap tracking script.
     */
    private static function script_attributes() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return array();
        }
        // With WooCommerce the plugin reports the funnel itself, from
        // WooCommerce's own product, price and currency. The script's page
        // heuristic is switched off, otherwise one add-to-cart click would be
        // counted twice: once guessed from the page, once from WooCommerce.
        $attributes = array(
            'data-tst-ecommerce'   => 'off',
            'data-tst-woocommerce' => '1',
        );
        $pixel_manager_version = TheSocialTap_Pixel_Manager::version();
        if ( $pixel_manager_version ) {
            $attributes['data-tst-pixel-manager'] = '1';
            if ( 'pmw' === get_option( 'thesocialtap_meta_browser_source_effective', 'tst' ) ) {
                $attributes['data-tst-meta-browser'] = 'pmw';
            }
        }
        return $attributes;
    }

    /**
     * The values assets/loader.js reads from `window.TheSocialTapLoader`.
     *
     * `fallbackSrc` stays empty on the shared origin, because there is nothing
     * to fall back to. On the customer's own subdomain anything can go wrong,
     * and in every case tracking has to keep running: the DNS record may not
     * exist yet, it may have been removed after a plan change, or a wildcard
     * record may answer with the web server's own HTML and a 200. The loader
     * then fetches the copy from the shared domain.
     *
     * `window.TheSocialTap`, `window.TheSocialTapQ`, `window.__TST_LOADED` and
     * the `data-website-id` / `data-tst-*` attributes are fixed by The Social
     * Tap tracking script.
     */
    public static function loader_config( $website_id ) {
        $origin = self::script_origin();
        $shared = THESOCIALTAP_API_URL;

        $fallback_src = '';
        if ( $origin !== $shared ) {
            $fallback_src = $shared . '/t.js';
        }

        return array(
            'websiteId'   => (string) $website_id,
            'src'         => $origin . '/t.js',
            'fallbackSrc' => $fallback_src,
            // An object, so an empty set is `{}` and the names keep their order.
            'attributes'  => (object) self::script_attributes(),
        );
    }
}

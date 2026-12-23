<?php
/**
 * Keep a secret in a page address out of the next page's referrer.
 *
 * The WooCommerce thank-you page lives at /order-received/<id>/?key=wc_order_...
 * and that key opens the order, with the buyer's name and address, to whoever
 * holds the link. The browser hands the full address of a page to the next
 * same-site page as its referrer, and from there the Meta pixel (rl=), the
 * Google tag (dr=) and every other tag on that page read it (staging R2-N1,
 * 8 November 2026). The tracking script holds its own pixels and strips the
 * referrer it sends, but other tags on the shop do not.
 *
 * So on such a page the plugin sets the referrer policy to `strict-origin`:
 * the next page, and every request this page makes, learns only the shop's
 * origin. Nothing else changes on the page, and the guest's order link keeps
 * working.
 *
 * Which pages: the WooCommerce order pages (order received, view order, order
 * pay) and any request whose query carries one of the secret parameters the
 * tracking script never sends (backend/src/tracking/secret-url-params.ts; the
 * plugin's JS test keeps the two lists equal).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Referrer_Policy {

    /** Only the origin, and nothing when a link leaves https for http. */
    const POLICY = 'strict-origin';

    /** Query parameters that carry a secret, matched case-insensitively. */
    const SECRET_PARAMS = array(
        'key',
        'order_key',
        'login',
        'token',
        'checkout_token',
        'access_token',
        'refresh_token',
        'id_token',
        'auth_token',
        'reset_token',
        'reset_password_token',
        'password',
        'pwd',
        'api_key',
        'apikey',
        'secret',
        'client_secret',
        'moderation-hash',
        'unapproved',
        '_r',
        'email',
        'e-mail',
        'invitee_email',
        'invitee_full_name',
        'invitee_first_name',
        'invitee_last_name',
        'text_reminder_number',
    );

    /**
     * Parameters that carry a contact detail without being a secret: they do
     * not change the referrer policy, but they are taken out of a page address
     * before it is stored or sent, like the secrets.
     */
    const CONTACT_PARAMS = array( 'tst_em', 'phone', 'tel', 'name', 'first_name', 'last_name' );

    /**
     * Contact parameters that do change the referrer policy: The Social Tap's
     * own email-link parameter holds a readable email address, and the readme
     * promises the policy for a parameter named after one. The generic names
     * above stay out: "name" or "tel" is in far too many ordinary addresses.
     */
    const REFERRER_CONTACT_PARAMS = array( 'tst_em' );

    /**
     * Parts of a parameter name that make it private even when the full name
     * is not in the lists above: `billing_email`, `verification_token`,
     * `user_pass`. Matched case-insensitively, for the referrer policy and
     * for what is removed from a stored page address. The contact names
     * (name, tel, phone) are matched exactly only: as parts they are in too
     * many ordinary parameter names.
     */
    const REFERRER_NAME_PARTS = array( 'token', 'pass', 'email', 'secret', 'apikey', 'api_key' );

    public static function init() {
        // The header covers the requests the page makes before its <head> is
        // parsed; the meta tag covers a page cache that drops headers.
        add_action( 'template_redirect', array( __CLASS__, 'send_header' ) );
        add_action( 'wp_head', array( __CLASS__, 'print_meta' ), 0 );
    }

    /** Whether this request's page address carries a secret. */
    public static function applies() {
        if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
            return true;
        }
        if ( function_exists( 'is_view_order_page' ) && is_view_order_page() ) {
            return true;
        }
        if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
            return true;
        }
        $names = self::query_names();
        if ( array_intersect( $names, self::REFERRER_CONTACT_PARAMS ) ) {
            return true;
        }
        if ( self::names_have_private_part( $names ) ) {
            return true;
        }
        return self::names_have_secret( $names );
    }

    /**
     * The names of this request's query parameters, cleaned. Only the names:
     * no value is read here or anywhere in this class. They come from the raw
     * query string, not from PHP's parsed keys: for `form[email]=x` PHP only
     * gives `form`, and the part that names the contact detail is lost.
     */
    private static function query_names() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the names of the query parameters are read, to decide whether this page gets the referrer policy; each name goes through sanitize_key in name_candidates(), sanitize_text_field here would drop the encoded brackets of a nested name; no value is used, stored or sent, and nothing changes on the site.
        $raw = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
        $names = array();
        foreach ( self::raw_pairs( is_string( $raw ) ? $raw : '' ) as $pair ) {
            $names = array_merge( $names, self::name_candidates( self::raw_name( $pair ) ) );
        }
        return array_values( array_unique( $names ) );
    }

    /** The `name=value` parts of a raw query string, untouched. */
    private static function raw_pairs( $query ) {
        $pairs = array();
        foreach ( explode( '&', (string) $query ) as $pair ) {
            if ( '' !== $pair ) {
                $pairs[] = $pair;
            }
        }
        return $pairs;
    }

    /** The decoded name of one raw `name=value` part. */
    private static function raw_name( $pair ) {
        $cut = strpos( $pair, '=' );
        if ( false !== $cut ) {
            $pair = substr( $pair, 0, $cut );
        }
        return urldecode( $pair );
    }

    /**
     * Every name one raw parameter name stands for: the whole name, the part
     * before its first bracket and each bracketed part, so `form[email]`
     * counts as `form` and as `email`, and `data[api_key][0]` as `api_key`.
     * Cleaned with sanitize_key, and with the spaces and dots PHP itself turns
     * into underscores.
     */
    private static function name_candidates( $name ) {
        $name = (string) $name;
        $parts = preg_split( '/[\[\]]+/', $name, -1, PREG_SPLIT_NO_EMPTY );
        $parts = is_array( $parts ) ? $parts : array();
        $parts[] = $name;
        $names = array();
        foreach ( $parts as $part ) {
            $clean = sanitize_key( str_replace( array( ' ', '.' ), '_', trim( $part ) ) );
            if ( '' !== $clean ) {
                $names[ $clean ] = true;
            }
        }
        return array_map( 'strval', array_keys( $names ) );
    }

    /**
     * Whether a query carries a secret parameter, by name only.
     *
     * @param mixed $query A parsed query: parameter names as keys.
     * @return bool
     */
    public static function query_has_secret( $query ) {
        if ( ! is_array( $query ) ) {
            return false;
        }
        return self::names_have_secret( array_keys( $query ) );
    }

    private static function names_have_private_part( $names ) {
        foreach ( $names as $name ) {
            if ( self::has_private_part( $name ) ) {
                return true;
            }
        }
        return false;
    }

    private static function has_private_part( $name ) {
        $lower = strtolower( (string) $name );
        foreach ( self::REFERRER_NAME_PARTS as $part ) {
            if ( false !== strpos( $lower, $part ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether a parameter is taken out of a page address before it is stored or sent. */
    private static function is_removed_name( $name ) {
        if ( self::is_secret_name( $name ) || self::has_private_part( $name ) ) {
            return true;
        }
        return in_array( strtolower( (string) $name ), self::CONTACT_PARAMS, true );
    }

    private static function names_have_secret( $names ) {
        foreach ( $names as $name ) {
            if ( self::is_secret_name( $name ) ) {
                return true;
            }
        }
        return false;
    }

    private static function is_secret_name( $name ) {
        return in_array( strtolower( (string) $name ), self::SECRET_PARAMS, true );
    }

    /**
     * A page address without its secret and contact parameters: the exact
     * names above, and any name that contains one of the private parts. An
     * address that has none comes back untouched, character for character.
     */
    public static function without_secrets( $url ) {
        $url = (string) $url;
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['query'] ) ) {
            return $url;
        }
        $pairs = self::raw_pairs( $parts['query'] );
        $kept = array();
        foreach ( $pairs as $pair ) {
            if ( ! self::is_removed_raw_name( self::raw_name( $pair ) ) ) {
                $kept[] = $pair;
            }
        }
        if ( count( $kept ) === count( $pairs ) ) {
            return $url;
        }
        $address = strtok( $url, '?#' );
        if ( empty( $kept ) ) {
            return $address;
        }
        // The parameters that stay are kept as they were written.
        return $address . '?' . implode( '&', $kept );
    }

    /** Whether a raw parameter name, or one of its bracketed parts, is taken out of a page address. */
    private static function is_removed_raw_name( $name ) {
        foreach ( self::name_candidates( $name ) as $candidate ) {
            if ( self::is_removed_name( $candidate ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether this request already sent its own Referrer-Policy header. */
    private static $sent_own = false;

    public static function send_header() {
        if ( headers_sent() || ! self::applies() || static::site_set_policy() ) {
            return;
        }
        header( 'Referrer-Policy: ' . self::POLICY );
        self::$sent_own = true;
    }

    public static function print_meta() {
        // A policy the site set itself is left as it is: a meta tag would
        // replace it for this page.
        if ( ! self::applies() || static::site_set_policy() ) {
            return;
        }
        echo '<meta name="referrer" content="' . esc_attr( self::POLICY ) . '" />' . "\n";
    }

    /**
     * Whether the site, a server-side plugin or the theme already set a
     * Referrer-Policy header for this response, other than the plugin's own.
     */
    protected static function site_set_policy() {
        if ( self::$sent_own ) {
            return false;
        }
        return self::has_policy_header( static::response_headers() );
    }

    /** Whether a list of header lines holds a Referrer-Policy header, whatever its case. */
    public static function has_policy_header( $headers ) {
        foreach ( (array) $headers as $line ) {
            if ( 0 === stripos( ltrim( (string) $line ), 'referrer-policy:' ) ) {
                return true;
            }
        }
        return false;
    }

    /** The header lines PHP is about to send. */
    protected static function response_headers() {
        return headers_list();
    }
}

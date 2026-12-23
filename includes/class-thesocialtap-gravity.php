<?php
/**
 * Gravity Forms: note every new entry the moment it exists.
 *
 * Measured on Gravity Forms 3.2.3.1 (docs/gravity-forms in the service
 * repository): a valid submission is always stored as an entry, also when
 * another plugin crashes later in the same request, and since 3.0.2 Gravity
 * swallows such a crash and silently skips the rest of that hook. So this does
 * not rely on a feed or on gform_after_submission. It listens on
 * gform_entry_created before everything else, writes what only exists during
 * this request (the visitor's cookies, consent and the full page address) next
 * to the entry, and leaves the sending to TheSocialTap_Form_Outbox, which also
 * picks up whatever this listener never saw.
 *
 * Nothing here may ever break the form: gform_entry_created is a plain
 * do_action, so an error thrown from this listener would be the visitor's
 * error page. Every entry point catches everything.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Gravity {

    /** Entry meta: where this entry stands. A short value, so the sweep can find `pending` by index. */
    const META_STATE = 'thesocialtap_state';
    /** Entry meta: the submission reference, fixed once and reused on every send. */
    const META_REF = 'thesocialtap_ref';
    /** Entry meta: what only existed during the submission. Removed as soon as the entry reaches a final state. */
    const META_CONTEXT = 'thesocialtap_context';
    /** Entry meta: the project the entry belongs to, so a cloned site never reports another project's entries. */
    const META_WEBSITE = 'thesocialtap_website';

    /** The names these four had up to 1.6.0, by their current name. Renamed once on update, removed on uninstall. */
    const LEGACY_META_KEYS = array(
        'thesocialtap_state'   => 'tst_state',
        'thesocialtap_ref'     => 'tst_ref',
        'thesocialtap_context' => 'tst_context',
        'thesocialtap_website' => 'tst_website',
    );

    /**
     * The visitor's consent choice at the moment of the submission, as
     * `<marketing>:<analytics>` in the words granted, denied and unknown. Kept
     * apart from the visit (cookies, page address), which is removed after
     * seven days, on a disconnect and on deactivation: an entry sent after
     * that must still say that its visitor refused.
     */
    const META_CONSENT = 'thesocialtap_consent';

    const STATE_PENDING = 'pending';

    /** The query parameter the rule wizard adds to the form link to mark one submission as a test. Fixed by The Social Tap service. */
    const TEST_PARAM = 'tst_form_test';

    /** The hidden field the tracking script fills with the address the visitor is really on. Fixed by the script. */
    const PAGE_URL_FIELD = 'tst_page_url';

    /** Click parameters read from the page address when no cookie carries them. Names fixed by the ad platforms. */
    const CLICK_PARAMS = array( 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid' );

    /** The identity cookies that are click ids, by the field they are sent as. */
    const CLICK_FIELDS = array( 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid' );

    public static function init() {
        add_action( 'gform_entry_created', array( __CLASS__, 'on_entry_created' ), PHP_INT_MIN, 2 );
        add_action( 'gform_update_status', array( __CLASS__, 'on_status_change' ), 10, 3 );
        add_filter( 'gform_confirmation', array( __CLASS__, 'mark_confirmation' ), 99, 3 );
    }

    public static function on_entry_created( $entry = null, $form = null ) {
        try {
            if ( ! TheSocialTap_Form_Sources::enabled() || ! is_array( $entry ) || empty( $entry['id'] ) ) {
                return;
            }
            // A partial entry is not a submission (the Partial Entries add-on saves the form while it is being typed).
            if ( '' !== (string) rgar( $entry, 'partial_entry_id' ) ) {
                return;
            }
            $entry_id = (int) $entry['id'];
            $form_id = (int) rgar( $entry, 'form_id' );
            $context = self::context();
            // Decided before anything is stored: for one of the shop's own
            // people, without a test code, the entry gets its final state and
            // nothing else, no reference, no consent choice and no visit details.
            if ( self::excluded( $context, $entry ) ) {
                TheSocialTap_Form_Outbox::finish( $entry_id, $form_id, TheSocialTap_Form_Outbox::STATE_EXCLUDED );
                return;
            }
            self::start( $entry, $context );
            TheSocialTap_Form_Outbox::after_response( $entry_id );
        } catch ( \Throwable $error ) {
            self::log( 'entry listener failed: ' . $error->getMessage() );
        }
    }

    /**
     * An entry taken out of spam or the trash is a lead after all: queue it,
     * unless it was already sent. An entry this listener never saw gets its
     * reference now.
     */
    public static function on_status_change( $entry_id = 0, $status = '', $previous = '' ) {
        try {
            if ( ! TheSocialTap_Form_Sources::enabled() || 'active' !== $status || ! in_array( $previous, array( 'spam', 'trash' ), true ) ) {
                return;
            }
            $entry_id = (int) $entry_id;
            $state = (string) gform_get_meta( $entry_id, self::META_STATE );
            if ( TheSocialTap_Form_Outbox::STATE_SENT === $state || TheSocialTap_Form_Outbox::STATE_EXCLUDED === $state ) {
                return;
            }
            $entry = GFAPI::get_entry( $entry_id );
            if ( is_wp_error( $entry ) || ! is_array( $entry ) ) {
                return;
            }
            if ( '' === (string) gform_get_meta( $entry_id, self::META_REF ) ) {
                // Never seen by the listener. Only an entry created while
                // entries were being taken gets a reference now.
                if ( ! TheSocialTap_Form_Sources::created_while_taken( $entry ) ) {
                    return;
                }
                if ( self::excluded( null, $entry ) ) {
                    TheSocialTap_Form_Outbox::finish( $entry_id, (int) rgar( $entry, 'form_id' ), TheSocialTap_Form_Outbox::STATE_EXCLUDED );
                    return;
                }
                self::start( $entry, null );
            } else {
                gform_update_meta( $entry_id, self::META_STATE, self::STATE_PENDING, (int) rgar( $entry, 'form_id' ) );
            }
            TheSocialTap_Form_Outbox::after_response( $entry_id );
        } catch ( \Throwable $error ) {
            self::log( 'status listener failed: ' . $error->getMessage() );
        }
    }

    /**
     * Give an entry its reference, its project and the state `pending`.
     * `$context` is null for an entry found later: the visitor is gone then.
     */
    public static function start( $entry, $context ) {
        $entry_id = (int) $entry['id'];
        $form_id = (int) rgar( $entry, 'form_id' );
        gform_update_meta( $entry_id, self::META_REF, self::reference( $entry ), $form_id );
        gform_update_meta( $entry_id, self::META_WEBSITE, (string) get_option( 'thesocialtap_website_id', '' ), $form_id );
        if ( is_array( $context ) ) {
            gform_update_meta( $entry_id, self::META_CONTEXT, wp_json_encode( $context ), $form_id );
            if ( isset( $context['consent'] ) && is_array( $context['consent'] ) ) {
                gform_update_meta( $entry_id, self::META_CONSENT,
                    self::strictest( array( (string) ( $context['consent']['marketing'] ?? '' ) ) ) . ':' . self::strictest( array( (string) ( $context['consent']['analytics'] ?? '' ) ) ),
                    $form_id );
            }
        }
        gform_update_meta( $entry_id, self::META_STATE, self::STATE_PENDING, $form_id );
    }

    /**
     * The submission reference: the entry id and the time Gravity created it.
     * Computed once and stored, never recomputed: Gravity can rewrite
     * date_created when an entry is edited, and a restored backup can hand an
     * old entry id to a new submission.
     */
    public static function reference( $entry ) {
        $created = strtotime( (string) rgar( $entry, 'date_created' ) . ' UTC' );
        if ( false === $created || $created <= 0 ) {
            $created = time();
        }
        return (int) $entry['id'] . '-' . $created;
    }

    /**
     * What only exists during the visitor's own request. Empty outside one:
     * in a cron run, WP-CLI or the REST API the cookies and the address belong
     * to whoever made that call, not to the person who filled in the form.
     */
    public static function context() {
        if ( ! self::is_visitor_request() ) {
            return array( 'visitor' => false );
        }
        $page_url = self::page_url();
        return array(
            'visitor'  => true,
            'cookies'  => self::identity_cookies(),
            'consent'  => self::consent(),
            'pageUrl'  => $page_url,
            'testCode' => self::test_code( $page_url ),
            'excluded' => TheSocialTap_Script::visitor_is_excluded(),
        );
    }

    public static function is_visitor_request() {
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            return false;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return false;
        }
        if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
            return false;
        }
        return ! empty( $_SERVER['REQUEST_METHOD'] );
    }

    /**
     * Whether the entry belongs to one of the shop's own people: a visitor
     * logged in with an excluded role, or an entry saved under such an account.
     */
    public static function excluded_person( $context, $entry = null ) {
        if ( is_array( $context ) && ! empty( $context['excluded'] ) ) {
            return true;
        }
        return is_array( $entry ) && TheSocialTap_Exclusion::user_is_excluded( (int) rgar( $entry, 'created_by' ) );
    }

    /**
     * The shop's own people are not measured, unless the page address carries
     * the rule wizard's test code: then the entry is announced without field
     * values and only sent when the service confirms that test is open
     * (TheSocialTap_Form_Outbox::process), so the test works while logged in.
     */
    public static function excluded( $context, $entry = null ) {
        if ( ! self::excluded_person( $context, $entry ) ) {
            return false;
        }
        return ! is_array( $context ) || '' === (string) ( $context['testCode'] ?? '' );
    }

    /** The cookies our script and the ad platforms set, by the field they are sent as. The test-session cookie stays out. */
    public static function identity_cookies() {
        $found = array();
        foreach ( TheSocialTap_Orders::IDENTITY_COOKIES as $cookie => $field ) {
            if ( 'testSession' === $field || empty( $_COOKIE[ $cookie ] ) ) {
                continue;
            }
            $found[ $field ] = substr( sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ), 0, 255 );
        }
        return $found;
    }

    /**
     * What the visitor chose, per purpose: granted, denied or unknown.
     *
     * Four sources, and a refusal in any of them wins: the choice our script
     * stored (`_tst_consent`), the WP Consent API cookies a consent plugin
     * writes, our script's short-lived reading of the banner
     * (`_tst_cmp_consent`), and the banner's own cookies for CookieYes,
     * Cookiebot and Complianz (TheSocialTap_Banner_Consent), which survive
     * when a banner deletes ours. No source at all is unknown, never granted: the
     * script may have been blocked. Our cookies hold analytics and marketing as
     * `g`, `d` or `n` around a colon; the cookie names are fixed by the
     * tracking script.
     */
    public static function consent() {
        $marketing = array();
        $analytics = array();
        foreach ( array( '_tst_consent', '_tst_cmp_consent' ) as $cookie ) {
            $value = isset( $_COOKIE[ $cookie ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) : '';
            if ( preg_match( '/^[gdn]:[gdn]$/', $value ) ) {
                $analytics[] = self::choice_of_letter( substr( $value, 0, 1 ) );
                $marketing[] = self::choice_of_letter( substr( $value, 2, 1 ) );
            }
        }
        if ( function_exists( 'wp_has_consent' ) ) {
            $marketing[] = self::choice_of_consent_api( 'marketing' );
            $analytics[] = self::choice_of_consent_api( 'statistics' );
        }
        foreach ( TheSocialTap_Banner_Consent::choices() as $banner ) {
            $marketing[] = $banner['marketing'];
            $analytics[] = $banner['analytics'];
        }
        return array( 'marketing' => self::strictest( $marketing ), 'analytics' => self::strictest( $analytics ) );
    }

    private static function choice_of_letter( $letter ) {
        if ( 'g' === $letter ) {
            return 'granted';
        }
        if ( 'd' === $letter ) {
            return 'denied';
        }
        return 'unknown';
    }

    /**
     * The WP Consent API stores each category in a cookie, `allow` or `deny`.
     * Only a stored choice counts: without the cookie the API falls back to the
     * site's default, which is not something the visitor chose.
     */
    private static function choice_of_consent_api( $category ) {
        // Not our hook: `wp_consent_cookie_prefix` is the WP Consent API's own
        // filter for its cookie names, and reading its cookies means asking it.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a hook of the WP Consent API plugin
        $prefix = (string) apply_filters( 'wp_consent_cookie_prefix', 'wp_consent' );
        $cookie = $prefix . '_' . $category;
        $value = isset( $_COOKIE[ $cookie ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) : '';
        if ( 'allow' === $value ) {
            return 'granted';
        }
        if ( 'deny' === $value ) {
            return 'denied';
        }
        return 'unknown';
    }

    /** A refusal wins over everything, a grant over not knowing. */
    public static function strictest( $choices ) {
        if ( in_array( 'denied', $choices, true ) ) {
            return 'denied';
        }
        if ( in_array( 'granted', $choices, true ) ) {
            return 'granted';
        }
        return 'unknown';
    }

    /**
     * The page the form was on, with its query string. Kept here because
     * Gravity stores its own copy cut to 200 characters, which cuts an ad
     * address with a click id in half. Gravity's own function knows the three
     * ways a submission arrives (a page post, admin-ajax with a referer, the
     * newer Ajax handler's field).
     *
     * The query string stays for the campaign tags and the click id. A
     * parameter that carries a secret or a person's details (a reset token, an
     * email address a mailing tool put in the link) is taken out before the
     * address is stored or sent.
     */
    public static function page_url() {
        return TheSocialTap_Referrer_Policy::without_secrets( self::raw_page_url() );
    }

    private static function raw_page_url() {
        $url = '';
        if ( class_exists( 'GFFormsModel' ) && method_exists( 'GFFormsModel', 'get_current_page_url' ) ) {
            $url = (string) GFFormsModel::get_current_page_url();
        }
        // Gravity builds this address from the request's Host header, which
        // the sender chooses. Only this site's own hosts are believed.
        $url     = self::on_own_host( substr( esc_url_raw( $url ), 0, 2000 ) );
        $browser = self::browser_page_url( $url );
        if ( '' !== $browser ) {
            return $browser;
        }
        $referer = self::referer_page_url( $url );
        if ( '' !== $referer ) {
            return $referer;
        }
        return $url;
    }

    /**
     * The address in the request's Referer header, when it is the very page
     * the form was posted to with a query string that page's address lost.
     *
     * A visitor who blocks our script sends no hidden field, but their browser
     * still names the page it posts from. Behind a page cache that is the only
     * place the campaign tags and the click id survive. Only one of this
     * site's own hosts and the same path count: the referer of a page post is
     * the form's own page.
     */
    public static function referer_page_url( $posted_to ) {
        if ( empty( $_SERVER['HTTP_REFERER'] ) || ! is_string( $_SERVER['HTTP_REFERER'] ) ) {
            return '';
        }
        $referer = substr( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 0, 2000 );
        if ( ! self::is_own_host( self::host_of( $referer ) ) ) {
            return '';
        }
        if ( self::path_of( $referer ) !== self::path_of( $posted_to ) ) {
            return '';
        }
        // Nothing to gain when the posted address already carries a query string of its own.
        if ( '' !== (string) wp_parse_url( $posted_to, PHP_URL_QUERY ) || '' === (string) wp_parse_url( $referer, PHP_URL_QUERY ) ) {
            return '';
        }
        return $referer;
    }

    /** The path of an address without a trailing slash, so /offerte and /offerte/ are one page. */
    private static function path_of( $url ) {
        return rtrim( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/' );
    }

    /**
     * The address the visitor's browser says it is on, when the tracking script
     * sent one along with the form and it is a page of this same site.
     *
     * Behind a page cache that ignores campaign parameters the form posts to
     * the cached page's address, so the address above has lost its utm tags
     * and click id. The script fills this field from the real address bar.
     * It is only believed for one of this site's own hosts (those of
     * home_url and site_url, not the request's Host header): a visitor can
     * already type any query string, but not make this site's lead point at
     * another site.
     */
    public static function browser_page_url( $posted_to ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form submission by an anonymous visitor, where a nonce does not apply; the value is only an address, passed through esc_url_raw and accepted only for this site's own hosts below.
        if ( empty( $_POST[ self::PAGE_URL_FIELD ] ) || ! is_string( $_POST[ self::PAGE_URL_FIELD ] ) ) {
            return '';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form submission by an anonymous visitor, where a nonce does not apply; the value is only an address, passed through esc_url_raw and accepted only for this site's own hosts below.
        $url = substr( esc_url_raw( wp_unslash( $_POST[ self::PAGE_URL_FIELD ] ) ), 0, 2000 );
        if ( ! self::is_own_host( self::host_of( $url ) ) ) {
            return '';
        }
        return $url;
    }

    /** The hosts of this site's own addresses, without "www.". */
    public static function own_hosts() {
        return array_values( array_unique( array_filter( array(
            self::host_of( home_url() ),
            self::host_of( site_url() ),
        ) ) ) );
    }

    private static function is_own_host( $host ) {
        return '' !== $host && in_array( $host, self::own_hosts(), true );
    }

    /**
     * The same address on this site's own host: an address on a host that is
     * not one of this site's keeps its path and query string on the host of
     * home_url. An empty or unreadable address stays empty.
     */
    public static function on_own_host( $url ) {
        if ( '' === (string) $url || self::is_own_host( self::host_of( $url ) ) ) {
            return (string) $url;
        }
        $parts = wp_parse_url( (string) $url );
        if ( ! is_array( $parts ) ) {
            return '';
        }
        $address = self::home_origin() . ( $parts['path'] ?? '/' );
        if ( ! empty( $parts['query'] ) ) {
            $address .= '?' . $parts['query'];
        }
        return $address;
    }

    /** The scheme, host and port of home_url, without its path. */
    public static function home_origin() {
        $home = wp_parse_url( home_url() );
        if ( ! is_array( $home ) || empty( $home['host'] ) ) {
            return '';
        }
        $scheme = empty( $home['scheme'] ) ? 'https' : $home['scheme'];
        $port = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
        return $scheme . '://' . $home['host'] . $port;
    }

    /** The host of an http(s) address without "www.", or an empty string. */
    private static function host_of( $url ) {
        $parts = wp_parse_url( (string) $url );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) {
            return '';
        }
        return preg_replace( '/^www\./', '', strtolower( $parts['host'] ) );
    }

    /** The rule wizard's test code from the page address, or an empty string. */
    public static function test_code( $page_url ) {
        $query = array();
        parse_str( (string) wp_parse_url( (string) $page_url, PHP_URL_QUERY ), $query );
        $code = isset( $query[ self::TEST_PARAM ] ) && is_string( $query[ self::TEST_PARAM ] ) ? $query[ self::TEST_PARAM ] : '';
        if ( preg_match( '/^[A-Za-z0-9]{4,32}$/', $code ) ) {
            return $code;
        }
        return '';
    }

    /** The click ids in a page address, by parameter name. */
    public static function click_ids_of_url( $page_url ) {
        $query = array();
        parse_str( (string) wp_parse_url( (string) $page_url, PHP_URL_QUERY ), $query );
        $found = array();
        foreach ( self::CLICK_PARAMS as $param ) {
            if ( ! empty( $query[ $param ] ) && is_string( $query[ $param ] ) ) {
                $found[ $param ] = substr( sanitize_text_field( $query[ $param ] ), 0, 255 );
            }
        }
        return $found;
    }

    /**
     * Tell the browser which entry this confirmation belongs to, so our script
     * can fire the pixel for a real lead and for nothing else. Only on a text
     * confirmation of an active entry we are handling; a redirect confirmation
     * is an array and is left alone.
     */
    public static function mark_confirmation( $confirmation, $form = null, $entry = null ) {
        try {
            if ( ! is_string( $confirmation ) || ! is_array( $entry ) || empty( $entry['id'] ) || 'active' !== rgar( $entry, 'status' ) ) {
                return $confirmation;
            }
            if ( ! TheSocialTap_Form_Sources::enabled() ) {
                return $confirmation;
            }
            $reference = (string) gform_get_meta( (int) $entry['id'], self::META_REF );
            if ( ! preg_match( '/^[0-9]+-[0-9]+$/', $reference ) ) {
                return $confirmation;
            }
            $marker = sprintf(
                '<span class="tst-form-submission" hidden data-tst-provider="%s" data-tst-form="%d" data-tst-submission="%s"></span>',
                esc_attr( TheSocialTap_Form_Sources::PROVIDER_GRAVITY ),
                (int) rgar( $entry, 'form_id' ),
                esc_attr( $reference )
            );
            return $confirmation . $marker;
        } catch ( \Throwable $error ) {
            self::log( 'confirmation marker failed: ' . $error->getMessage() );
            return $confirmation;
        }
    }

    public static function log( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[TapSignal] Gravity Forms: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG on, for the site's own developer
        }
    }
}

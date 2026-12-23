<?php
/**
 * Code rules reported from the site's own PHP.
 *
 * A code rule in The Social Tap has no page, click or form to match: the site
 * says "this conversion happened" at the moment it knows. In the browser that
 * is TheSocialTap.track. From PHP it is this action:
 *
 *     do_action( 'thesocialtap_track', $rule_id, array(
 *         'event_id' => $order_or_signup_id, // stops counting the same conversion twice
 *         'value'    => 49.95,               // optional, the amount of this conversion
 *         'currency' => 'EUR',               // optional, the rule's currency otherwise
 *         'email'    => $customer_email,     // optional, better matching
 *         'phone'    => $customer_phone,     // optional, better matching
 *         'user_id'  => $customer_user_id,   // optional, the WordPress account converting
 *     ) );
 *
 * The rule id is the link to the rule: its event name, platforms and value
 * live in The Social Tap, so renaming the event there needs no code change.
 * A browser call with the same event_id is the same conversion and is counted
 * once.
 *
 * Delivery is a background task, like order reports: the page that called
 * the action never waits on our API (a "non-blocking" wp_remote_post still
 * waits for the connection with cURL), a failed send is retried with backoff,
 * and the request is signed with the webhook key in a header instead of
 * carrying it in the URL, where it ended up in access logs. Without a caller
 * event_id one is generated when the call is queued and kept with the task, so
 * a retry is the same conversion and never a second one.
 *
 * "Do not measure these roles" holds here as well: nothing is queued while
 * the logged-in visitor, or the account passed as user_id, has an excluded
 * role, and the task drops the conversion when it runs if either of those
 * accounts has such a role by then.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Code_Rules {

    const ACTION = 'thesocialtap_track';

    /** The background task that sends one queued conversion. */
    const DELIVER_HOOK = 'thesocialtap_deliver_code_rule';

    /** Failed sends that gave up, for the settings screen and support. */
    const ATTENTION_OPTION = 'thesocialtap_code_rule_attention';

    /** Attempts before a conversion is given up on and marked for attention. */
    const MAX_ATTEMPTS = 8;

    /** Backoff base and ceiling in seconds, as for order reports. */
    const RETRY_BASE_SECONDS = 300;
    const RETRY_MAX_SECONDS = 21600;

    /**
     * Sent as `track`. The server takes the event name from the code rule, so
     * this only labels the request; it must pass the API's event name bounds.
     */
    const DEFAULT_TRACK = 'CodeRule';

    /** The API bounds short text fields at 256 characters. */
    const MAX_TEXT = 255;

    public static function init() {
        add_action( self::ACTION, array( __CLASS__, 'track' ), 10, 2 );
        add_action( self::DELIVER_HOOK, array( __CLASS__, 'deliver' ), 10, 6 );
    }

    /**
     * Report one conversion for a code rule. Never throws: bad input drops the
     * field (or the whole call for a missing rule id), it does not break the
     * page that called it.
     *
     * @param mixed $rule_id The rule id shown in The Social Tap's rule wizard.
     * @param mixed $args    event_id, value, currency, email, phone, user_id; all optional.
     * @return bool Whether the conversion was queued for delivery.
     */
    public static function track( $rule_id = '', $args = array() ) {
        $key = (string) get_option( 'thesocialtap_webhook_key', '' );
        if ( '' === $key || '' === (string) get_option( 'thesocialtap_website_id', '' ) ) {
            return false;
        }
        // The shop's own people are not measured, here as everywhere else.
        if ( TheSocialTap_Exclusion::visitor_is_excluded() ) {
            return false;
        }
        $rule = self::text( $rule_id );
        if ( '' === $rule ) {
            self::log( 'thesocialtap_track called without a rule id; nothing sent.' );
            return false;
        }
        if ( ! is_array( $args ) ) {
            $args = array();
        }
        // The account your code names as the one converting, for a call made
        // outside that person's own visit (a payment webhook, an admin action).
        if ( isset( $args['user_id'] ) && is_numeric( $args['user_id'] ) && TheSocialTap_Exclusion::user_is_excluded( (int) $args['user_id'] ) ) {
            return false;
        }

        // Built now, while the visitor's cookies, IP and page are still here;
        // the task that sends it runs later, outside this request.
        $payload = self::payload( $rule, $args );
        if ( empty( $payload['eventId'] ) ) {
            $payload['eventId'] = self::generated_event_id();
        }
        $website_id = (string) get_option( 'thesocialtap_website_id', '' );
        // Both accounts are checked again at delivery, so a role excluded
        // after queueing still holds: the one logged in, and the one your
        // code named. 0 stands for none.
        $user_id = (int) get_current_user_id();
        $named_user_id = 0;
        if ( isset( $args['user_id'] ) && is_numeric( $args['user_id'] ) && (int) $args['user_id'] > 0 ) {
            $named_user_id = (int) $args['user_id'];
        }
        // The moment this connection was made, checked again at delivery: a
        // site that disconnects and connects the same project again must not
        // send what waited under the earlier connection.
        $connected_at = self::connected_at();
        if ( ! TheSocialTap_Delivery::schedule( self::DELIVER_HOOK, array( $payload, 0, $website_id, $user_id, $named_user_id, $connected_at ) ) ) {
            self::needs_attention( $payload, 0 );
            return false;
        }
        return true;
    }

    /**
     * Send one queued conversion. Retries with backoff on a network failure, a
     * 5xx or a 429; stops at once on another 4xx (a rule or key the service
     * refuses will not start working by asking again), and after MAX_ATTEMPTS.
     *
     * `$user_id` is the account that was logged in when the conversion was
     * queued, `$named_user_id` the account your code passed as user_id; 0
     * for none. A task queued by a version before 1.7.15 carries neither and
     * is sent as before; a 4-argument task carries only the first.
     *
     * `$connected_at` is the moment of the connection the conversion was
     * queued under (the thesocialtap_delivery_started_at option). A task
     * whose moment differs from the current connection's is dropped. A task
     * queued before this argument existed carries none, and is sent when its
     * project matches, as before.
     */
    public static function deliver( $payload, $attempt = 0, $website_id = '', $user_id = 0, $named_user_id = 0, $connected_at = null ) {
        if ( ! is_array( $payload ) || empty( $payload['rule'] ) ) {
            return;
        }
        // A role excluded after the task was queued, for either account:
        // dropped, not retried.
        if ( TheSocialTap_Exclusion::user_is_excluded( (int) $user_id ) || TheSocialTap_Exclusion::user_is_excluded( (int) $named_user_id ) ) {
            return;
        }
        // A conversion belongs to the project the site was connected to when
        // it happened. After a disconnect, or a switch to another project, it
        // is dropped: not retried and never sent to the other project. A task
        // that carries no project was queued by a version before 1.7.1; nobody
        // can say which project it was meant for, so it is dropped as well.
        $website_id = (string) $website_id;
        $connected_to = (string) get_option( 'thesocialtap_website_id', '' );
        if ( '' === $connected_to || '' === (string) get_option( 'thesocialtap_webhook_key', '' ) ) {
            return;
        }
        if ( $website_id !== $connected_to ) {
            return;
        }
        // The same project, but connected again since: dropped as well. This
        // does not depend on the waiting tasks having been cleared at the
        // reconnect, which only happens while Action Scheduler is loaded.
        if ( null !== $connected_at && (int) $connected_at !== self::connected_at() ) {
            return;
        }
        $attempt = (int) $attempt;
        $status = TheSocialTap_Delivery::post( $payload );
        if ( 200 === $status ) {
            return;
        }
        $permanent = $status >= 400 && $status < 500 && 429 !== $status;
        $next = $attempt + 1;
        if ( $permanent || $next >= self::MAX_ATTEMPTS ) {
            self::needs_attention( $payload, $status );
            return;
        }
        $delay = min( self::RETRY_BASE_SECONDS * ( 2 ** $next ), self::RETRY_MAX_SECONDS );
        if ( ! TheSocialTap_Delivery::schedule( self::DELIVER_HOOK, self::retry_arguments( $payload, $next, $website_id, (int) $user_id, (int) $named_user_id, $connected_at ), $delay ) ) {
            self::needs_attention( $payload, $status );
        }
    }

    /** When the current connection was made, as Unix seconds; 0 when the site holds no such moment. */
    private static function connected_at() {
        return (int) get_option( 'thesocialtap_delivery_started_at', 0 );
    }

    /**
     * The arguments of the next attempt. A task that came without a
     * connection moment keeps its five arguments: adding one now would tie a
     * conversion of an earlier version to a connection nobody recorded for it.
     */
    private static function retry_arguments( $payload, $attempt, $website_id, $user_id, $named_user_id, $connected_at ) {
        $arguments = array( $payload, $attempt, $website_id, $user_id, $named_user_id );
        if ( null !== $connected_at ) {
            $arguments[] = (int) $connected_at;
        }
        return $arguments;
    }

    /** A stable id for a call without one, kept with the queued task. */
    private static function generated_event_id() {
        if ( function_exists( 'wp_generate_uuid4' ) ) {
            return 'wp-code-rule-' . wp_generate_uuid4();
        }
        return 'wp-code-rule-' . bin2hex( random_bytes( 16 ) );
    }

    /**
     * Record a conversion that will not be delivered. Kept as one small option
     * (a count and the last failure), not one row per conversion, so a broken
     * key on a busy site cannot grow the options table.
     */
    private static function needs_attention( $payload, $status ) {
        $current = get_option( self::ATTENTION_OPTION, array() );
        $count = is_array( $current ) && isset( $current['count'] ) ? (int) $current['count'] : 0;
        update_option( self::ATTENTION_OPTION, array(
            'count'      => $count + 1,
            'lastAt'     => time(),
            'lastStatus' => (int) $status,
            'lastRule'   => isset( $payload['rule'] ) ? (string) $payload['rule'] : '',
            'lastEvent'  => isset( $payload['eventId'] ) ? (string) $payload['eventId'] : '',
        ), false );
        self::log( 'thesocialtap_track gave up on a conversion (status ' . (int) $status . ').' );
    }

    /** The /collect/hook body. Field names are fixed by The Social Tap service. */
    public static function payload( $rule, $args ) {
        $payload = array(
            'track' => self::DEFAULT_TRACK,
            'rule'  => $rule,
        );
        $text_fields = array(
            'event_id' => 'eventId',
            'currency' => 'currency',
            'email'    => 'email',
            'phone'    => 'phone',
        );
        foreach ( $text_fields as $arg => $field ) {
            if ( ! isset( $args[ $arg ] ) ) {
                continue;
            }
            $value = self::text( $args[ $arg ] );
            if ( '' !== $value ) {
                $payload[ $field ] = $value;
            }
        }
        if ( isset( $args['value'] ) && is_numeric( $args['value'] ) && (float) $args['value'] >= 0 ) {
            $payload['value'] = (float) $args['value'];
        }
        // The consent choice of the visitor in this request, read like for an
        // order or a form entry. Without it the service could not know that a
        // visitor who signs up had refused marketing. Nothing is added when no
        // choice is known, as in a payment webhook or an admin action.
        $consent = TheSocialTap_Gravity::consent();
        $payload = array_merge( $payload, TheSocialTap_Orders::consent_fields(
            TheSocialTap_Orders::consent_letter( $consent['analytics'] ),
            TheSocialTap_Orders::consent_letter( $consent['marketing'] )
        ) );
        if ( isset( $payload['consentAdUserData'] ) || isset( $payload['consentAnalytics'] ) ) {
            // Read now, in this request, for any choice that is sent. Field name fixed by The Social Tap service.
            $payload['consentObservedAt'] = time();
        }
        $url = self::current_url();
        if ( '' !== $url ) {
            $payload['url'] = $url;
        }
        return array_merge( $payload, self::visitor() );
    }

    /**
     * The visitor's own cookies, IP and browser, when a visitor is the one
     * converting. The same cookies the order report reads at checkout.
     */
    private static function visitor() {
        $visitor = array();
        foreach ( TheSocialTap_Orders::IDENTITY_COOKIES as $cookie => $field ) {
            if ( ! empty( $_COOKIE[ $cookie ] ) ) {
                $visitor[ $field ] = substr( sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ), 0, self::MAX_TEXT );
            }
        }
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            $visitor['clientIpAddress'] = $ip;
        }
        if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
            $visitor['clientUserAgent'] = substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 );
        }
        return $visitor;
    }

    /**
     * The public page the conversion happened on, without its query string.
     * The host is the site's own (home_url), never the request's Host
     * header, which the sender chooses. The request path is kept whole, so a
     * site in a subfolder is not given that folder twice.
     */
    private static function current_url() {
        if ( empty( $_SERVER['REQUEST_URI'] ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
            return '';
        }
        $origin = TheSocialTap_Gravity::home_origin();
        $path = (string) strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?#' );
        if ( '' === $origin || '/' !== substr( $path, 0, 1 ) ) {
            return '';
        }
        return esc_url_raw( $origin . $path );
    }

    /** A scalar as trimmed, sanitized text; anything else as empty. */
    private static function text( $value ) {
        if ( ! is_scalar( $value ) || is_bool( $value ) ) {
            return '';
        }
        return substr( trim( sanitize_text_field( (string) $value ) ), 0, self::MAX_TEXT );
    }

    private static function log( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[TapSignal] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG on, for the site's own developer
        }
    }
}

<?php
/**
 * Send form entries to The Social Tap, and catch up on the ones that were missed.
 *
 * The form system's own entries table is the outbox: every entry carries a
 * state in its meta (TheSocialTap_Gravity::META_STATE), and anything `pending`
 * still has to be sent. Two routes lead out of it:
 *
 *  - the fast route, at the end of the request that created the entry, after
 *    the visitor has their answer where the server allows that;
 *  - the sweep, which sends what is still pending and finds entries the
 *    listener never saw. It runs from WP-Cron, at the end of every submission
 *    and on admin pages, so a site with a page cache or a dead cron still
 *    catches up as soon as anything runs PHP.
 *
 * Each entry is first announced (form, entry reference, time, status: no
 * personal data). The service answers whether it wants the entry; only then
 * are the visitor's details sent. An entry is marked sent only on the
 * service's explicit "received". The JSON field names and the header name are
 * fixed by The Social Tap service.
 *
 * Failure rules, on purpose different from the order queue: a problem with the
 * connection, the key or the project (no answer, 401, 403, 404, 429, 5xx,
 * "retry later") pauses sending and leaves every entry pending, so an outage
 * on either side never turns leads into "given up". An entry is only given up
 * on its age.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Form_Outbox {

    const STATE_SENT = 'sent';
    const STATE_NO_RULE = 'no_rule';
    const STATE_REFUSED = 'refused';
    const STATE_EXPIRED = 'expired';
    const STATE_INACTIVE = 'inactive';
    const STATE_EXCLUDED = 'excluded';
    const STATE_OTHER_PROJECT = 'other_project';
    /** Spam or trash for longer than an entry may wait: what was kept about its visitor is gone. */
    const STATE_RETIRED = 'retired';

    const SWEEP_HOOK = 'thesocialtap_sweep_forms';

    /** Unix time until which nothing is sent, and why. */
    const PAUSE_OPTION = 'thesocialtap_form_pause_until';
    const PAUSE_REASON_OPTION = 'thesocialtap_form_pause_reason';
    /** The highest entry id the sweep has looked at; entries before the feature was switched on are never sent. */
    const HIGH_WATER_OPTION = 'thesocialtap_form_high_water';
    const LOCK_OPTION = 'thesocialtap_form_sweep_lock';
    const LAST_SENT_OPTION = 'thesocialtap_form_last_sent_at';
    /** How many entries were given up on their age, for the settings screen and the status report. */
    const EXPIRED_COUNT_OPTION = 'thesocialtap_form_expired_count';
    const ADMIN_SWEEP_TRANSIENT = 'thesocialtap_form_admin_sweep';

    /** Seconds one request may take. The form's own response must never wait long for us. */
    const REQUEST_TIMEOUT = 2;
    /** An entry older than this is given up: Meta refuses a conversion older than seven days. */
    const MAX_AGE_SECONDS = 7 * DAY_IN_SECONDS;
    const SWEEP_BATCH = 20;
    /** At most this many batches of old entries are cleaned in one sweep. */
    const MAX_CLEANUP_BATCHES = 25;
    const LOCK_SECONDS = 120;
    const ADMIN_SWEEP_SECONDS = 300;

    /** No answer, a rate limit or a server error: try again soon. */
    const PAUSE_UNREACHABLE = 120;
    /** The service said "retry later" (tracking paused, the project's switch off). */
    const PAUSE_RETRY_LATER = 300;
    /** The key or the project is refused: only reconnecting or the service can fix that. */
    const PAUSE_REFUSED_KEY = HOUR_IN_SECONDS;

    /** Entry ids to send at the end of this request. */
    private static $queued = array();
    private static $flush_registered = false;

    public static function init() {
        add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
        add_action( 'init', array( __CLASS__, 'schedule' ) );
        add_action( 'admin_init', array( __CLASS__, 'sweep_from_admin' ), 40 );
    }

    public static function schedule() {
        // Whenever Gravity Forms is there, not only while entries are being
        // sent: the same sweep removes what was kept about a visitor, and that
        // has to go on after the lane is switched off or the site disconnected.
        if ( ! TheSocialTap_Form_Sources::gravity_ready() ) {
            return;
        }
        if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
            wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
        }
    }

    /** An admin page load is a chance to catch up on a site whose cron does not run, at most once per few minutes. */
    public static function sweep_from_admin() {
        // admin_init also runs for admin-ajax.php and admin-post.php, where a
        // logged-out visitor can arrive; only a real admin page load counts.
        if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        // Also with the feature off, as long as it once ran: what was kept
        // about a visitor still has to be removed on its seventh day.
        if ( ! TheSocialTap_Form_Sources::was_ever_answered() || ! TheSocialTap_Form_Sources::gravity_ready()
            || get_transient( self::ADMIN_SWEEP_TRANSIENT ) ) {
            return;
        }
        set_transient( self::ADMIN_SWEEP_TRANSIENT, 1, self::ADMIN_SWEEP_SECONDS );
        self::run_at_shutdown();
    }

    /** Send this entry once the visitor has their answer. */
    public static function after_response( $entry_id ) {
        self::$queued[ (int) $entry_id ] = true;
        self::run_at_shutdown();
    }

    private static function run_at_shutdown() {
        if ( self::$flush_registered ) {
            return;
        }
        self::$flush_registered = true;
        // After WordPress flushed its output buffers (priority 1), so the page is on its way first.
        add_action( 'shutdown', array( __CLASS__, 'flush' ), 100 );
    }

    public static function flush() {
        try {
            TheSocialTap_Response::release();
            foreach ( array_keys( self::$queued ) as $entry_id ) {
                self::process( $entry_id );
            }
            self::$queued = array();
            self::sweep();
        } catch ( \Throwable $error ) {
            TheSocialTap_Gravity::log( 'sending failed: ' . $error->getMessage() );
        }
    }

    public static function paused() {
        return (int) get_option( self::PAUSE_OPTION, 0 ) > time();
    }

    private static function pause( $seconds, $reason ) {
        update_option( self::PAUSE_OPTION, time() + (int) $seconds, false );
        update_option( self::PAUSE_REASON_OPTION, self::clean_reason( $reason ), false );
    }

    /** The fallback when the service gives no usable reason for a pause. */
    const DEFAULT_PAUSE_REASON = 'retry_later';

    /** Longest reason that is kept. */
    const MAX_REASON_LENGTH = 80;

    /**
     * The reason of a pause as a plain code. It comes out of the service's
     * answer, so it is not trusted: only text is taken, and only as a key
     * (lowercase letters, digits, dashes and underscores).
     */
    private static function clean_reason( $reason ) {
        if ( ! is_string( $reason ) ) {
            return self::DEFAULT_PAUSE_REASON;
        }
        $clean = substr( sanitize_key( $reason ), 0, self::MAX_REASON_LENGTH );
        if ( '' === $clean ) {
            return self::DEFAULT_PAUSE_REASON;
        }
        return $clean;
    }

    /**
     * Put an entry in a final state and remove what was kept about its
     * visitor. One exception: a spam or trashed entry keeps it, because a
     * person can take it out of spam the next day and it is then a lead with
     * its click and its consent. The sweep removes it once the entry is too
     * old to be sent anyway (remove_old_context).
     */
    public static function finish( $entry_id, $form_id, $state ) {
        gform_update_meta( (int) $entry_id, TheSocialTap_Gravity::META_STATE, $state, (int) $form_id );
        if ( self::STATE_INACTIVE !== $state ) {
            gform_delete_meta( (int) $entry_id, TheSocialTap_Gravity::META_CONTEXT );
        }
        if ( self::STATE_EXPIRED === $state ) {
            update_option( self::EXPIRED_COUNT_OPTION, (int) get_option( self::EXPIRED_COUNT_OPTION, 0 ) + 1, false );
        }
        if ( self::STATE_SENT === $state ) {
            update_option( self::LAST_SENT_OPTION, time(), false );
        }
    }

    /** Announce one pending entry and, when the service wants it, send it. Returns the entry's state afterwards. */
    public static function process( $entry_id ) {
        $entry_id = (int) $entry_id;
        if ( ! TheSocialTap_Form_Sources::enabled() || self::paused() ) {
            return TheSocialTap_Gravity::STATE_PENDING;
        }
        if ( TheSocialTap_Gravity::STATE_PENDING !== (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_STATE ) ) {
            return (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_STATE );
        }
        $entry = GFAPI::get_entry( $entry_id );
        if ( is_wp_error( $entry ) || ! is_array( $entry ) ) {
            return TheSocialTap_Gravity::STATE_PENDING;
        }
        $form_id = (int) rgar( $entry, 'form_id' );
        $website_id = (string) get_option( 'thesocialtap_website_id', '' );
        if ( '' === $website_id || (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_WEBSITE ) !== $website_id ) {
            // Stored for another project: a cloned site, or a site connected to a different project since.
            self::finish( $entry_id, $form_id, self::STATE_OTHER_PROJECT );
            return self::STATE_OTHER_PROJECT;
        }
        $reference = (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_REF );
        $created_at = self::created_at_of( $reference );
        if ( 0 === $created_at ) {
            self::finish( $entry_id, $form_id, self::STATE_REFUSED );
            return self::STATE_REFUSED;
        }
        if ( time() - $created_at > self::MAX_AGE_SECONDS ) {
            self::finish( $entry_id, $form_id, self::STATE_EXPIRED );
            return self::STATE_EXPIRED;
        }
        // An entry that was already waiting when entries stopped being taken
        // (the switch went off, the site was disconnected, the plugin was
        // deactivated) is not sent when they are taken again.
        if ( ! TheSocialTap_Form_Sources::taken_since( $created_at ) ) {
            self::finish( $entry_id, $form_id, self::STATE_EXPIRED );
            return self::STATE_EXPIRED;
        }
        $context = json_decode( (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_CONTEXT ), true );
        if ( ! is_array( $context ) ) {
            $context = array();
        }
        $identity = array(
            'websiteId'     => $website_id,
            'provider'      => TheSocialTap_Form_Sources::PROVIDER_GRAVITY,
            'formRef'       => (string) $form_id,
            'submissionRef' => $reference,
            'createdAt'     => $created_at,
        );
        if ( ! empty( $context['testCode'] ) ) {
            $identity['testCode'] = (string) $context['testCode'];
        }
        // An entry saved under the account of one of the shop's own people is
        // not measured, however it reached us: the listener, an entry found
        // later by the sweep, the REST API or WP-CLI. The rule wizard's own
        // test is the one exception, because the person testing is by
        // definition one of them. A test code in the page address is not
        // enough for that: the entry is announced without field values, and
        // the service has to confirm in its answer that it is waiting for
        // this very test.
        $excluded = TheSocialTap_Gravity::excluded_person( $context, $entry );
        if ( $excluded && empty( $identity['testCode'] ) ) {
            self::finish( $entry_id, $form_id, self::STATE_EXCLUDED );
            return self::STATE_EXCLUDED;
        }

        $status = (string) rgar( $entry, 'status' );
        if ( ! in_array( $status, array( 'active', 'spam', 'trash' ), true ) ) {
            $status = 'trash';
        }
        $announced = self::call( 'announce', array_merge( $identity, array( 'status' => $status ) ) );
        $decision = self::decision_of( $announced, $entry_id, $form_id );
        if ( 'send' !== $decision ) {
            return self::settle( $entry_id, $form_id, $decision );
        }
        if ( $excluded && ! self::is_open_test( $announced ) ) {
            self::finish( $entry_id, $form_id, self::STATE_EXCLUDED );
            return self::STATE_EXCLUDED;
        }
        $form = GFAPI::get_form( $form_id );
        $sent = self::call( 'submission', array_merge( $identity, self::submission_fields( $entry, $form, $context ) ) );
        return self::settle( $entry_id, $form_id, self::decision_of( $sent, $entry_id, $form_id ) );
    }

    /** Whether the service answered that this entry belongs to a test it is waiting for. */
    private static function is_open_test( $answer ) {
        return is_array( $answer ) && is_array( $answer['body'] ?? null ) && true === ( $answer['body']['test'] ?? null );
    }

    /** The creation time inside a reference (`<entry id>-<unix seconds>`), or 0 when it is not one of ours. */
    public static function created_at_of( $reference ) {
        if ( ! preg_match( '/^[0-9]+-([0-9]+)$/', (string) $reference, $match ) ) {
            return 0;
        }
        return (int) $match[1];
    }

    /**
     * What one answer means for this entry: a decision of the service
     * (`send`, `received`, `no_rule`, `not_active`), `refused` when the
     * service rejects this entry itself, or `wait` after sending was paused.
     */
    private static function decision_of( $answer, $entry_id, $form_id ) {
        $status = (int) $answer['status'];
        if ( 200 === $status && is_array( $answer['body'] ) && isset( $answer['body']['decision'] ) ) {
            $decision = (string) $answer['body']['decision'];
            if ( 'retry_later' === $decision ) {
                self::pause( self::PAUSE_RETRY_LATER, $answer['body']['reason'] ?? self::DEFAULT_PAUSE_REASON );
                return 'wait';
            }
            return $decision;
        }
        if ( 400 === $status || 422 === $status ) {
            // The service read this entry and rejects it: asking again cannot change that.
            return 'refused';
        }
        if ( 401 === $status || 403 === $status || 404 === $status ) {
            self::pause( self::PAUSE_REFUSED_KEY, 'http_' . $status );
            return 'wait';
        }
        self::pause( self::PAUSE_UNREACHABLE, 'http_' . $status );
        return 'wait';
    }

    /** Store the entry's state for a decision; `send` and `wait` leave it pending. */
    private static function settle( $entry_id, $form_id, $decision ) {
        $states = array(
            'received'   => self::STATE_SENT,
            'no_rule'    => self::STATE_NO_RULE,
            'not_active' => self::STATE_INACTIVE,
            'refused'    => self::STATE_REFUSED,
        );
        if ( ! isset( $states[ $decision ] ) ) {
            return TheSocialTap_Gravity::STATE_PENDING;
        }
        self::finish( $entry_id, $form_id, $states[ $decision ] );
        return $states[ $decision ];
    }

    /** One signed request to the form door. Always returns a status (0 for no answer) and the decoded body or null. */
    private static function call( $path, $fields ) {
        $key = (string) get_option( 'thesocialtap_webhook_key', '' );
        $fields['sentAt'] = time();
        $body = wp_json_encode( $fields );
        if ( '' === $key || ! is_string( $body ) ) {
            return array( 'status' => 0, 'body' => null );
        }
        $response = wp_remote_post( THESOCIALTAP_API_URL . '/collect/forms/' . $path, array(
            'timeout'     => self::REQUEST_TIMEOUT,
            'blocking'    => true,
            'redirection' => 0,
            'headers'     => array(
                'Content-Type'    => 'application/json',
                'X-TST-Signature' => hash_hmac( 'sha256', $body, $key ),
            ),
            'body'        => $body,
        ) );
        if ( is_wp_error( $response ) ) {
            return array( 'status' => 0, 'body' => null );
        }
        return array(
            'status' => (int) wp_remote_retrieve_response_code( $response ),
            'body'   => json_decode( wp_remote_retrieve_body( $response ), true ),
        );
    }

    /**
     * Who submitted and in which visit. The person comes from the entry's own
     * fields, found by field type; the visit from what the listener kept. An
     * entry found later has no visit, and its consent is unknown.
     */
    public static function submission_fields( $entry, $form, $context ) {
        $cookies = isset( $context['cookies'] ) && is_array( $context['cookies'] ) ? $context['cookies'] : array();
        $consent = isset( $context['consent'] ) && is_array( $context['consent'] ) ? $context['consent'] : self::kept_consent( $entry );
        // Cleaned again here: an address stored by an older version of the plugin was stored as it came.
        $page_url = TheSocialTap_Referrer_Policy::without_secrets( (string) ( $context['pageUrl'] ?? '' ) );
        if ( '' === $page_url ) {
            // Gravity's own copy of the address, for an entry whose visit was not kept. Cleaned like ours,
            // and put on the site's own host: Gravity built it from the request's Host header.
            $page_url = TheSocialTap_Gravity::on_own_host( TheSocialTap_Referrer_Policy::without_secrets( (string) rgar( $entry, 'source_url' ) ) );
        }
        $fields = array(
            'pageUrl'          => $page_url,
            'consentMarketing' => self::choice( $consent['marketing'] ?? '' ),
            'consentAnalytics' => self::choice( $consent['analytics'] ?? '' ),
        );
        foreach ( $cookies as $field => $value ) {
            if ( is_string( $value ) && '' !== $value ) {
                $fields[ $field ] = $value;
            }
        }
        $click_source = 'none';
        foreach ( TheSocialTap_Gravity::CLICK_FIELDS as $click_field ) {
            if ( ! empty( $fields[ $click_field ] ) ) {
                $click_source = 'cookie';
            }
        }
        if ( 'none' === $click_source ) {
            foreach ( TheSocialTap_Gravity::click_ids_of_url( $page_url ) as $param => $value ) {
                $fields[ $param ] = $value;
                $click_source = 'url';
            }
        }
        $fields['clickSource'] = $click_source;

        $email = self::value_of_type( $entry, $form, 'email' );
        $phone = self::value_of_type( $entry, $form, 'phone' );
        $name = self::name_of( $entry, $form );
        foreach ( array( 'email' => $email, 'phone' => $phone, 'firstName' => $name['first'], 'lastName' => $name['last'] ) as $field => $value ) {
            if ( '' !== $value ) {
                $fields[ $field ] = substr( $value, 0, 255 );
            }
        }
        $fields['fieldsFound'] = array(
            'email' => '' !== $email,
            'phone' => '' !== $phone,
            'name'  => '' !== $name['first'] || '' !== $name['last'],
        );
        // Gravity's own values: it leaves the address out when the site told it not to store one.
        $ip = (string) rgar( $entry, 'ip' );
        if ( '' !== $ip ) {
            $fields['clientIpAddress'] = substr( $ip, 0, 64 );
        }
        $user_agent = (string) rgar( $entry, 'user_agent' );
        if ( '' !== $user_agent ) {
            $fields['clientUserAgent'] = substr( $user_agent, 0, 500 );
        }
        return $fields;
    }

    /** The consent choice kept with the entry, for an entry whose visit has been removed. Empty for an entry that never had a visit. */
    private static function kept_consent( $entry ) {
        $kept = explode( ':', (string) gform_get_meta( (int) rgar( $entry, 'id' ), TheSocialTap_Gravity::META_CONSENT ) );
        if ( 2 !== count( $kept ) ) {
            return array();
        }
        return array( 'marketing' => $kept[0], 'analytics' => $kept[1] );
    }

    private static function choice( $value ) {
        if ( 'granted' === $value || 'denied' === $value ) {
            return $value;
        }
        return 'unknown';
    }

    /** The entry's value for the first field of a type, as text. */
    private static function value_of_type( $entry, $form, $type ) {
        $field = TheSocialTap_Form_Sources::first_field_of_type( $form, $type );
        if ( null === $field ) {
            return '';
        }
        $id = is_object( $field ) ? ( $field->id ?? '' ) : ( $field['id'] ?? '' );
        $value = rgar( $entry, (string) $id );
        return is_scalar( $value ) ? trim( (string) $value ) : '';
    }

    /** First and last name from Gravity's Name field (inputs .3 and .6), or the whole value of a single-input one. */
    private static function name_of( $entry, $form ) {
        $field = TheSocialTap_Form_Sources::first_field_of_type( $form, 'name' );
        if ( null === $field ) {
            return array( 'first' => '', 'last' => '' );
        }
        $id = (string) ( is_object( $field ) ? ( $field->id ?? '' ) : ( $field['id'] ?? '' ) );
        $first = trim( (string) rgar( $entry, $id . '.3' ) );
        $last = trim( (string) rgar( $entry, $id . '.6' ) );
        if ( '' === $first && '' === $last ) {
            $whole = rgar( $entry, $id );
            $first = is_scalar( $whole ) ? trim( (string) $whole ) : '';
        }
        return array( 'first' => $first, 'last' => $last );
    }

    /**
     * Send what is still pending, then look for entries the listener never
     * saw. One sweep at a time; a sweep that died gives its lock back after a
     * while.
     */
    public static function sweep() {
        try {
            if ( ! TheSocialTap_Form_Sources::gravity_ready() || ! self::take_lock() ) {
                return;
            }
            if ( TheSocialTap_Form_Sources::enabled() && ! self::paused() ) {
                self::send_pending();
            }
            if ( TheSocialTap_Form_Sources::enabled() && ! self::paused() ) {
                self::discover();
            }
            // Not behind the switch or a pause: the seven days are a promise
            // about what is kept, and it holds while nothing is being sent.
            self::remove_old_context();
            delete_option( self::LOCK_OPTION );
        } catch ( \Throwable $error ) {
            delete_option( self::LOCK_OPTION );
            TheSocialTap_Gravity::log( 'sweep failed: ' . $error->getMessage() );
        }
    }

    private static function take_lock() {
        if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
            return true;
        }
        if ( time() - (int) get_option( self::LOCK_OPTION, 0 ) < self::LOCK_SECONDS ) {
            return false;
        }
        update_option( self::LOCK_OPTION, time(), false );
        return true;
    }

    /** Entries in the state `pending`, oldest first. A lookup on our own short meta value, never a scan. */
    public static function pending_criteria() {
        return array(
            'status'        => 'active',
            'field_filters' => array( array( 'key' => TheSocialTap_Gravity::META_STATE, 'value' => TheSocialTap_Gravity::STATE_PENDING ) ),
        );
    }

    private static function send_pending() {
        $entries = GFAPI::get_entries( 0, self::pending_criteria(), array( 'key' => 'id', 'direction' => 'ASC' ),
            array( 'offset' => 0, 'page_size' => self::SWEEP_BATCH ) );
        if ( is_wp_error( $entries ) || ! is_array( $entries ) ) {
            return;
        }
        foreach ( $entries as $entry ) {
            if ( self::paused() ) {
                return;
            }
            self::process( (int) $entry['id'] );
        }
    }

    /** The entry statuses Gravity Forms knows. */
    const ENTRY_STATUSES = array( 'active', 'spam', 'trash' );

    /**
     * Remove what was kept about a visitor from every entry that is older
     * than an entry may wait, whatever its status and whatever state it is in.
     *
     * Two states still hold a visit: `pending` (not sent yet, for whatever
     * reason: a pause, the feature switched off, an entry that went to spam
     * before it was announced) and `inactive` (spam or trash, kept in case a
     * person takes it out). An active entry is given up and counted; a spam or
     * trashed one is retired, and is announced again without a visit when it
     * is taken out later.
     */
    private static function remove_old_context() {
        foreach ( self::ENTRY_STATUSES as $status ) {
            foreach ( array( TheSocialTap_Gravity::STATE_PENDING, self::STATE_INACTIVE ) as $state ) {
                // A backlog larger than one batch is worked through in this same run, within a bound.
                $batches = 0;
                do {
                    $removed = self::remove_old_context_of( $status, $state );
                    $batches++;
                } while ( self::SWEEP_BATCH === $removed && $batches < self::MAX_CLEANUP_BATCHES );
            }
        }
    }

    /** One batch of the oldest entries in a status and state. Returns how many it finished. */
    private static function remove_old_context_of( $status, $state ) {
        // Oldest first, so one batch always reaches the entries that are due.
        $entries = GFAPI::get_entries( 0,
            array( 'status' => $status, 'field_filters' => array( array( 'key' => TheSocialTap_Gravity::META_STATE, 'value' => $state ) ) ),
            array( 'key' => 'id', 'direction' => 'ASC' ),
            array( 'offset' => 0, 'page_size' => self::SWEEP_BATCH ) );
        if ( is_wp_error( $entries ) || ! is_array( $entries ) ) {
            return 0;
        }
        $removed = 0;
        $final = self::STATE_RETIRED;
        if ( 'active' === $status && TheSocialTap_Gravity::STATE_PENDING === $state ) {
            $final = self::STATE_EXPIRED;
        }
        foreach ( $entries as $entry ) {
            $entry_id = (int) $entry['id'];
            $created_at = self::created_at_of( (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_REF ) );
            if ( time() - $created_at > self::MAX_AGE_SECONDS ) {
                self::finish( $entry_id, (int) rgar( $entry, 'form_id' ), $final );
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * Active entries above the high-water mark that have no reference yet:
     * created while the listener did not run (an import through the form's
     * own API, a crash before our hook). The mark starts at the newest entry
     * the first time, so history is never uploaded.
     */
    private static function discover() {
        $mark = get_option( self::HIGH_WATER_OPTION, null );
        if ( null === $mark || false === $mark ) {
            update_option( self::HIGH_WATER_OPTION, self::newest_entry_id(), false );
            return;
        }
        $mark = (int) $mark;
        $entries = GFAPI::get_entries( 0,
            array( 'status' => 'active', 'field_filters' => array( array( 'key' => 'id', 'operator' => '>', 'value' => $mark ) ) ),
            array( 'key' => 'id', 'direction' => 'ASC' ),
            array( 'offset' => 0, 'page_size' => self::SWEEP_BATCH ) );
        if ( is_wp_error( $entries ) || ! is_array( $entries ) ) {
            return;
        }
        foreach ( $entries as $entry ) {
            $entry_id = (int) $entry['id'];
            $mark = max( $mark, $entry_id );
            if ( '' !== (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_REF ) ) {
                continue;
            }
            // Not a submission yet: a form still being typed, or a payment still on its way.
            if ( '' !== (string) rgar( $entry, 'partial_entry_id' ) || 'Processing' === (string) rgar( $entry, 'payment_status' ) ) {
                continue;
            }
            // Created while the feature was off or the site was not connected:
            // left alone for good, the mark moves past it.
            if ( ! TheSocialTap_Form_Sources::created_while_taken( $entry ) ) {
                continue;
            }
            // Already settled without a reference: an excluded person's entry.
            if ( '' !== (string) gform_get_meta( $entry_id, TheSocialTap_Gravity::META_STATE ) ) {
                continue;
            }
            if ( TheSocialTap_Gravity::excluded( null, $entry ) ) {
                self::finish( $entry_id, (int) rgar( $entry, 'form_id' ), self::STATE_EXCLUDED );
                continue;
            }
            TheSocialTap_Gravity::start( $entry, null );
            if ( ! self::paused() ) {
                self::process( $entry_id );
            }
        }
        update_option( self::HIGH_WATER_OPTION, $mark, false );
    }

    private static function newest_entry_id() {
        $entries = GFAPI::get_entries( 0, array( 'status' => 'active' ), array( 'key' => 'id', 'direction' => 'DESC' ),
            array( 'offset' => 0, 'page_size' => 1 ) );
        if ( is_wp_error( $entries ) || empty( $entries[0]['id'] ) ) {
            return 0;
        }
        return (int) $entries[0]['id'];
    }

    /** Where the outbox stands, for the settings screen. */
    public static function summary() {
        $pending = 0;
        if ( TheSocialTap_Form_Sources::gravity_ready() ) {
            $pending = (int) GFAPI::count_entries( 0, self::pending_criteria() );
        }
        $paused_until = (int) get_option( self::PAUSE_OPTION, 0 );
        return array(
            'pending'      => $pending,
            'pausedUntil'  => $paused_until > time() ? $paused_until : 0,
            'pauseReason'  => (string) get_option( self::PAUSE_REASON_OPTION, '' ),
            'lastSentAt'   => (int) get_option( self::LAST_SENT_OPTION, 0 ),
            'expiredCount' => (int) get_option( self::EXPIRED_COUNT_OPTION, 0 ),
        );
    }
}

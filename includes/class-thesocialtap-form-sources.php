<?php
/**
 * Form systems on this site whose saved entries The Social Tap can count.
 *
 * A lead counts when the form system stored it, not when a browser clicked
 * submit. Gravity Forms is the first (and so far only) system. This class
 * answers two things: is the feature on for this project, and which forms does
 * the site have. The entries themselves are handled by TheSocialTap_Gravity
 * and TheSocialTap_Form_Outbox.
 *
 * Off until The Social Tap confirms it. The service says in its status answer
 * whether it takes form entries (`formSources.supported`) and takes them for
 * this project (`formSources.enabled`; the service answers true for every
 * project). Until both are true (no accepted status report yet, or an older
 * service) this plugin stores nothing about entries and sends nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Form_Sources {

    /** `on`, `off`, or absent while The Social Tap has not said. */
    const OPTION = 'thesocialtap_form_sources';

    /**
     * The site's own switch, on the settings screen: `1` (the default) or `0`.
     * The service can only narrow what this plugin does with form entries; with
     * this switch off nothing about forms or entries is stored or sent, whatever
     * the service answers.
     */
    const LOCAL_OPTION = 'thesocialtap_send_form_entries';

    /** The provider name is fixed by The Social Tap service. */
    const PROVIDER_GRAVITY = 'gravity';

    /** The oldest Gravity Forms this was measured on; older versions are left alone. */
    const MIN_GRAVITY_VERSION = '3.2';

    /** The service accepts at most this many forms in one report. */
    const MAX_REPORTED_FORMS = 500;

    const ENTRY_WINDOW_DAYS = 30;

    /**
     * The moment form entries last started or stopped being taken: the site's
     * switch changed, the service's answer changed, or the site was
     * disconnected. An entry created before it is never picked up afterwards,
     * so switching the feature back on (or connecting again) does not send
     * what came in while it was off.
     */
    const FROM_OPTION = 'thesocialtap_form_entries_from';

    public static function init() {
        foreach ( array( self::OPTION, self::LOCAL_OPTION ) as $option ) {
            add_action( 'add_option_' . $option, array( __CLASS__, 'restart_from_now' ), 10, 0 );
            add_action( 'update_option_' . $option, array( __CLASS__, 'restart_from_now' ), 10, 0 );
            add_action( 'delete_option_' . $option, array( __CLASS__, 'restart_from_now' ), 10, 0 );
        }
        // A new, renamed, trashed or (de)activated form reaches the form picker on the next admin request.
        foreach ( array( 'gform_after_save_form', 'gform_post_form_trashed', 'gform_post_form_restored', 'gform_post_form_activated', 'gform_post_form_deactivated', 'gform_after_delete_form' ) as $hook ) {
            add_action( $hook, array( 'TheSocialTap_Lifecycle', 'mark_status_dirty' ), 10, 0 );
        }
    }

    /** Whether Gravity Forms is active in a version this plugin was measured on. */
    public static function gravity_ready() {
        if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFForms' ) ) {
            return false;
        }
        return version_compare( self::gravity_version(), self::MIN_GRAVITY_VERSION, '>=' );
    }

    public static function gravity_version() {
        if ( ! class_exists( 'GFForms' ) || ! isset( GFForms::$version ) ) {
            return '';
        }
        return (string) GFForms::$version;
    }

    /** Whether form entries are sent at all: the service takes them, the project's switch is on, Gravity is ready. */
    public static function enabled() {
        return self::allowed_by_site() && 'on' === get_option( self::OPTION, '' ) && self::gravity_ready();
    }

    /** Entries created up to now stay out; see FROM_OPTION. */
    public static function restart_from_now() {
        update_option( self::FROM_OPTION, time(), false );
    }

    /**
     * Whether an entry found afterwards (by the sweep, or taken out of spam)
     * was created while entries were being taken. Gravity stores date_created
     * in UTC.
     */
    public static function created_while_taken( $entry ) {
        $from = (int) get_option( self::FROM_OPTION, 0 );
        if ( $from <= 0 ) {
            return true;
        }
        $created = is_array( $entry ) && isset( $entry['date_created'] ) ? strtotime( (string) $entry['date_created'] . ' UTC' ) : false;
        if ( false === $created ) {
            return false;
        }
        return $created > $from;
    }

    /** Whether a moment (Unix seconds) lies after the last time entries started or stopped being taken. */
    public static function taken_since( $created_at ) {
        $from = (int) get_option( self::FROM_OPTION, 0 );
        return $from <= 0 || (int) $created_at > $from;
    }

    /** The site's own switch. On unless the site turned it off. */
    public static function allowed_by_site() {
        return '0' !== (string) get_option( self::LOCAL_OPTION, '1' );
    }

    /** Whether the service ever answered about form entries for this connection, on or off. */
    public static function was_ever_answered() {
        return '' !== (string) get_option( self::OPTION, '' );
    }

    /** Keep what the status answer says. An answer without the field is a service that does not take form entries. */
    public static function store_answer( $body ) {
        if ( ! is_array( $body ) || ! isset( $body['formSources'] ) || ! is_array( $body['formSources'] ) ) {
            delete_option( self::OPTION );
            return;
        }
        $answer = $body['formSources'];
        $value = 'off';
        if ( ! empty( $answer['supported'] ) && ! empty( $answer['enabled'] ) ) {
            $value = 'on';
        }
        update_option( self::OPTION, $value, false );
    }

    /**
     * The site's forms for the status report: name and counts, no entry data.
     * Null when no supported form system is active, so the report leaves the
     * field out. The field names are fixed by The Social Tap service.
     */
    public static function report() {
        if ( ! self::gravity_ready() || ! self::allowed_by_site() ) {
            return null;
        }
        $forms = array();
        $since = gmdate( 'Y-m-d H:i:s', time() - self::ENTRY_WINDOW_DAYS * DAY_IN_SECONDS );
        // Active and inactive forms, not the trashed ones.
        $all = array_merge( (array) GFAPI::get_forms( true, false ), (array) GFAPI::get_forms( false, false ) );
        foreach ( $all as $form ) {
            if ( count( $forms ) >= self::MAX_REPORTED_FORMS || empty( $form['id'] ) ) {
                continue;
            }
            $forms[] = array(
                'formRef'       => (string) $form['id'],
                'name'          => substr( (string) ( $form['title'] ?? '' ), 0, 255 ),
                'hasEmailField' => self::has_field_of_type( $form, 'email' ),
                'active'        => ! empty( $form['is_active'] ),
                'entries30d'    => (int) GFAPI::count_entries( (int) $form['id'], array( 'status' => 'active', 'start_date' => $since ) ),
            );
        }
        return array( array(
            'provider' => self::PROVIDER_GRAVITY,
            'version'  => self::gravity_version(),
            'forms'    => $forms,
        ) );
    }

    public static function has_field_of_type( $form, $type ) {
        return null !== self::first_field_of_type( $form, $type );
    }

    /** The first field of a type in a form, or null. Gravity fields are objects; an array is read the same way. */
    public static function first_field_of_type( $form, $type ) {
        if ( ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
            return null;
        }
        foreach ( $form['fields'] as $field ) {
            $field_type = is_object( $field ) ? ( $field->type ?? '' ) : ( $field['type'] ?? '' );
            if ( $type === $field_type ) {
                return $field;
            }
        }
        return null;
    }
}

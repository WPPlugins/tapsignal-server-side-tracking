<?php
/**
 * Validate the credentials returned by the WordPress connection exchange, and
 * keep the account, workspace and project the site is connected to.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Connect {
    public static function valid_credentials( $website_id, $webhook_key ) {
        return is_string( $website_id )
            && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $website_id )
            && is_string( $webhook_key )
            && 1 === preg_match( '/^[A-Za-z0-9_-]{8,128}$/', $webhook_key );
    }

    /** The option holding which account, workspace and project the site is connected to. */
    const IDENTITY_OPTION = 'thesocialtap_connection';

    /**
     * The connection before the last disconnect: the identity plus the
     * project id. Kept so the screen can say where this site was connected,
     * and so the connect page can tell an account that cannot see that
     * project to sign in with the one that can, instead of creating a second
     * project for the same site.
     */
    const PREVIOUS_OPTION = 'thesocialtap_previous_connection';

    /**
     * Store the connection identity The Social Tap sent back.
     *
     * It arrives on connect and again with every status report, so a renamed
     * project or workspace reaches this screen without reconnecting. Anything
     * that is not the expected shape is ignored and the stored copy stays.
     * The field names and the `accountRole` values are fixed by The Social Tap
     * service.
     */
    public static function store_identity( $connection ) {
        if ( ! is_array( $connection ) || empty( $connection['workspaceName'] ) ) {
            return;
        }
        $role = 'workspace_owner';
        if ( isset( $connection['accountRole'] ) && 'connected_by' === $connection['accountRole'] ) {
            $role = 'connected_by';
        }
        update_option( self::IDENTITY_OPTION, array(
            'workspace'    => sanitize_text_field( (string) $connection['workspaceName'] ),
            'project'      => sanitize_text_field( (string) ( $connection['websiteName'] ?? '' ) ),
            'domain'       => sanitize_text_field( (string) ( $connection['websiteDomain'] ?? '' ) ),
            'account'      => sanitize_email( (string) ( $connection['accountEmail'] ?? '' ) ),
            'account_role' => $role,
            'connected_at' => sanitize_text_field( (string) ( $connection['connectedAt'] ?? '' ) ),
        ), false );
        if ( ! empty( $connection['websiteName'] ) ) {
            update_option( 'thesocialtap_website_name', sanitize_text_field( (string) $connection['websiteName'] ), false );
        }
    }

    /** Keep the current connection as the previous one. Called just before a disconnect. */
    public static function remember_as_previous( $website_id ) {
        $identity = self::identity();
        if ( '' === (string) $website_id ) {
            return;
        }
        $identity['website_id'] = (string) $website_id;
        update_option( self::PREVIOUS_OPTION, $identity, false );
    }

    /** The previous connection, or null when there is none worth showing. */
    public static function previous() {
        $stored = get_option( self::PREVIOUS_OPTION, array() );
        if ( ! is_array( $stored ) || empty( $stored['website_id'] ) ) {
            return null;
        }
        return array_merge( self::identity_defaults(), $stored );
    }

    /** The stored identity, with every field present. */
    public static function identity() {
        $stored = get_option( self::IDENTITY_OPTION, array() );
        if ( ! is_array( $stored ) ) {
            $stored = array();
        }
        return array_merge( self::identity_defaults(), $stored );
    }

    private static function identity_defaults() {
        return array(
            'workspace'    => '',
            'project'      => '',
            'domain'       => '',
            'account'      => '',
            'account_role' => 'workspace_owner',
            'connected_at' => '',
        );
    }
}

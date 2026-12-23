<?php
/**
 * The "Do not measure these roles" setting, in one place.
 *
 * Every path that sends or stores something about a person asks here: the
 * tracking script, the browser shop events, the order reports (purchase,
 * renewal, refund, cancellation, the daily catch-up), conversions from the
 * site's own code and form entries. A path that decides for itself is a path
 * that forgets, and the setting then promises more than the plugin does.
 *
 * A browser request is judged on the logged-in user. An order is judged on
 * the account it belongs to, because the request that reports it is often not
 * the buyer's: a payment provider's callback, a shop manager refunding, a
 * subscription renewing, the daily check.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Exclusion {

    const OPTION = 'thesocialtap_excluded_roles';

    /**
     * Order meta: this order was placed by a logged-in visitor with an
     * excluded role. Kept for the checkout that does not put the order on
     * that visitor's account (a filter that makes it a guest order), so the
     * order is still recognised when it is paid, refunded or cancelled.
     */
    const META_PLACED_BY_EXCLUDED = '_thesocialtap_placed_by_excluded';

    /** The roles the site chose not to measure. Empty by default. */
    public static function roles() {
        return array_values( array_filter( (array) get_option( self::OPTION, array() ), 'is_string' ) );
    }

    /** Whether the logged-in visitor of this request has one of those roles. */
    public static function visitor_is_excluded() {
        if ( empty( self::roles() ) || ! is_user_logged_in() ) {
            return false;
        }
        return self::user_is_excluded( get_current_user_id() );
    }

    /** Whether this user account has one of those roles. Account 0 is a guest and is never excluded. */
    public static function user_is_excluded( $user_id ) {
        $roles = self::roles();
        $user_id = (int) $user_id;
        if ( empty( $roles ) || $user_id <= 0 ) {
            return false;
        }
        $user = get_userdata( $user_id );
        if ( ! $user || empty( $user->roles ) ) {
            return false;
        }
        return (bool) array_intersect( $roles, (array) $user->roles );
    }

    /** Whether an order belongs to an account with one of those roles. */
    public static function order_is_excluded( $order ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_customer_id' ) ) {
            return false;
        }
        if ( method_exists( $order, 'get_meta' ) && $order->get_meta( self::META_PLACED_BY_EXCLUDED ) ) {
            return true;
        }
        return self::user_is_excluded( $order->get_customer_id() );
    }
}

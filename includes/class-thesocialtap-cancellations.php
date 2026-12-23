<?php
/**
 * A paid order that is cancelled or fails afterwards, reported like a refund.
 *
 * Until 1.5.5 only refunds went back out. A shop that cancels a paid order
 * (or a gateway that marks it failed after a charge was reversed) left the
 * Purchase counted for good: in our revenue, in Google Ads, in Meta's
 * optimisation. Nothing said so, because nothing was ever sent.
 *
 * The reversal travels as a Refund through the same signed door and the same
 * server decision as a real refund: the whole recorded conversion value has
 * gone back, so the server retracts the conversion (Google RETRACTION) and
 * reverses the revenue. One per order, because an order is cancelled once.
 *
 * A status change to Refunded needs nothing here: WooCommerce itself creates
 * a refund for the remaining amount (wc_order_fully_refunded), and that refund
 * goes out through TheSocialTap_Orders::send_refund.
 *
 * Not handled: an order restored from Cancelled to Processing. Google cannot
 * undo a retraction, so it is not reported a second time.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Cancellations {

    /** Order meta: set once the reversal was accepted. */
    const META_SENT = '_thesocialtap_cancellation_sent';

    /** Order meta: when the order was cancelled, frozen at the first report. */
    const META_CANCELLED_AT = '_thesocialtap_cancelled_at';

    /** The statuses that undo a paid order. Woo's own status slugs. */
    const REVERSING_STATUSES = array( 'cancelled', 'failed' );

    /** Prefix of the refund id that keeps the reversal apart from real refunds. */
    const REFUND_ID_PREFIX = 'cancelled-';

    public static function init() {
        add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 20 );
    }

    public static function register() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'send_cancellation' ), 10, 1 );
        add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'send_cancellation' ), 10, 1 );
    }

    public static function send_cancellation( $order_id ) {
        if ( empty( get_option( 'thesocialtap_webhook_key', '' ) ) || empty( get_option( 'thesocialtap_website_id', '' ) ) ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! self::reverses_a_purchase( $order ) ) {
            return;
        }
        TheSocialTap_Delivery::queue_cancellation( $order );
    }

    /**
     * A paid order in a reversing status, whose purchase was (or will be)
     * reported and not yet reversed. An order that never got paid had no
     * Purchase, and a fully refunded one was already retracted by its refund.
     */
    public static function reverses_a_purchase( $order ) {
        if ( ! $order || ! method_exists( $order, 'get_status' ) ) {
            return false;
        }
        if ( ! in_array( $order->get_status(), self::REVERSING_STATUSES, true ) ) {
            return false;
        }
        if ( TheSocialTap_Exclusion::order_is_excluded( $order ) ) {
            return false;
        }
        if ( ! $order->get_date_paid() || $order->get_meta( self::META_SENT ) ) {
            return false;
        }
        if ( (float) $order->get_total() > 0 && (float) $order->get_total_refunded() >= (float) $order->get_total() ) {
            return false;
        }
        return (bool) $order->get_meta( TheSocialTap_Orders::META_SENT ) || TheSocialTap_Orders::eligible_purchase( $order );
    }

    /** Freeze when it was cancelled, so a retry days later reports the same moment. */
    public static function remember_cancelled_at( $order ) {
        if ( $order->get_meta( self::META_CANCELLED_AT ) ) {
            return false;
        }
        $order->update_meta_data( self::META_CANCELLED_AT, time() );
        return true;
    }

    /**
     * The reversal as a Refund of everything that is left. `totalRefunded`
     * equals `orderTotal`, which is what makes the server retract rather than
     * restate; `value` is only the part no earlier refund already took back,
     * so GA4's refund total ends at the purchase value and not past it.
     */
    public static function payload( $order ) {
        $purchase_value = TheSocialTap_Order_Value::recorded_conversion_value( $order );
        $refunded = TheSocialTap_Order_Value::conversion_refunded_total( $order );
        $remaining = max( 0.0, round( $purchase_value - $refunded, TheSocialTap_Order_Value::money_decimals() ) );
        $cancelled_at = (int) $order->get_meta( self::META_CANCELLED_AT );
        if ( $cancelled_at <= 0 ) {
            $cancelled_at = time();
        }
        $payload = array(
            'track'         => 'Refund',
            'value'         => $remaining,
            'currency'      => $order->get_currency(),
            'orderId'       => (string) $order->get_id(),
            'transactionId' => (string) $order->get_order_number(),
            'refundId'      => self::REFUND_ID_PREFIX . $order->get_id(),
            'orderTotal'    => $purchase_value,
            'totalRefunded' => $purchase_value,
            'url'           => TheSocialTap_Orders::public_order_url( $order ),
            'occurredAt'    => $cancelled_at,
        );
        return TheSocialTap_Orders::add_customer( $payload, $order );
    }
}

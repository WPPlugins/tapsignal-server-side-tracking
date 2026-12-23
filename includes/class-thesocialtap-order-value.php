<?php
/**
 * The conversion value of an order and of its refunds.
 *
 * Split out of class-thesocialtap-orders.php (598 lines) on 7 November 2026,
 * unchanged, before cancellations were added there. The value basis is pinned
 * on the order when it is first queued, so a settings change cannot make a
 * refund correct a different amount than the purchase reported.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Order_Value {

    public static function money_decimals() {
        return function_exists( 'wc_get_price_decimals' )
            ? max( 0, min( 4, (int) wc_get_price_decimals() ) ) : 2;
    }

    /**
     * The amount that goes out as the conversion value.
     *
     * By default everything the customer paid. A merchant who steers on margin
     * can leave tax and shipping out: those are not what the shop earns, and a
     * platform bidding on them is bidding on air. The choice lives on the
     * settings screen and nowhere else, because two places deciding the same
     * amount drift apart.
     */
    public static function conversion_value( $order, $basis = null ) {
        $total    = (float) $order->get_total();
        $tax      = (float) $order->get_total_tax();
        $shipping = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        $decimals = self::money_decimals();
        if ( null === $basis ) {
            $basis = get_option( 'thesocialtap_order_total', 'total' );
        }

        switch ( $basis ) {
            case 'excl_shipping':
                return round( $total - $shipping, $decimals );
            case 'excl_tax':
                return round( $total - $tax, $decimals );
            case 'excl_tax_shipping':
                // Shipping here includes its own tax, and that tax is also in
                // $tax. Without this correction it is subtracted twice and
                // every conversion is too low.
                return round( $total - $tax - ( (float) $order->get_shipping_total() ), $decimals );
            default:
                return round( $total, $decimals );
        }
    }

    /** Freeze the value/basis before a queued report can outlive a settings change. */
    public static function pin_conversion_value( $order ) {
        if ( is_numeric( $order->get_meta( TheSocialTap_Orders::META_CONVERSION_VALUE ) )
            && is_numeric( $order->get_meta( TheSocialTap_Orders::META_CONVERSION_GROSS ) )
            && $order->get_meta( TheSocialTap_Orders::META_CONVERSION_BASIS ) ) {
            return false;
        }
        $basis = (string) get_option( 'thesocialtap_order_total', 'total' );
        $order->update_meta_data( TheSocialTap_Orders::META_CONVERSION_VALUE,
            self::conversion_value( $order, $basis ) );
        $order->update_meta_data( TheSocialTap_Orders::META_CONVERSION_GROSS, (float) $order->get_total() );
        $order->update_meta_data( TheSocialTap_Orders::META_CONVERSION_BASIS, $basis );
        return true;
    }

    /**
     * Whether line prices carry tax, the same way the conversion value does.
     * GA4 checks that its items add up to the value; prices without tax next
     * to a value with tax looked like a different amount.
     */
    public static function line_prices_include_tax( $order ) {
        $basis = (string) $order->get_meta( TheSocialTap_Orders::META_CONVERSION_BASIS );
        if ( '' === $basis ) {
            $basis = (string) get_option( 'thesocialtap_order_total', 'total' );
        }
        return 'excl_tax' !== $basis && 'excl_tax_shipping' !== $basis;
    }

    public static function recorded_conversion_value( $order ) {
        $pinned = $order->get_meta( TheSocialTap_Orders::META_CONVERSION_VALUE );
        return is_numeric( $pinned ) ? (float) $pinned : self::conversion_value( $order );
    }

    public static function conversion_refund_amount( $order, $refund ) {
        $purchase_value = self::recorded_conversion_value( $order );
        $gross_meta = $order->get_meta( TheSocialTap_Orders::META_CONVERSION_GROSS );
        $gross_total = is_numeric( $gross_meta ) ? (float) $gross_meta : (float) $order->get_total();
        $amount = abs( (float) $refund->get_amount() );
        if ( $amount <= 0 || $purchase_value <= 0 ) {
            return 0.0;
        }
        $basis = (string) $order->get_meta( TheSocialTap_Orders::META_CONVERSION_BASIS );
        if ( '' === $basis ) {
            $basis = (string) get_option( 'thesocialtap_order_total', 'total' );
        }
        if ( 'total' === $basis ) {
            return min( $purchase_value, round( $amount, self::money_decimals() ) );
        }
        if ( $gross_total <= 0 ) {
            return $purchase_value;
        }
        $item_gross = 0.0;
        $item_basis = 0.0;
        foreach ( $refund->get_items() as $item ) {
            if ( ! method_exists( $item, 'get_total' ) ) {
                continue;
            }
            $net = abs( (float) $item->get_total() );
            $tax = method_exists( $item, 'get_total_tax' )
                ? abs( (float) $item->get_total_tax() ) : 0.0;
            $item_gross += $net + $tax;
            $shipping = method_exists( $item, 'get_type' ) && 'shipping' === $item->get_type();
            if ( $shipping && ( 'excl_shipping' === $basis || 'excl_tax_shipping' === $basis ) ) {
                continue;
            }
            $item_basis += ( 'excl_tax' === $basis || 'excl_tax_shipping' === $basis )
                ? $net : $net + $tax;
        }
        if ( $item_gross > $amount && $item_gross > 0 ) {
            $item_basis *= $amount / $item_gross;
        }
        // A manually entered amount has no item breakdown. Apply the
        // original conversion/gross ratio only to that unknown remainder.
        $unclassified = max( 0.0, $amount - $item_gross );
        return min( $purchase_value,
            round( $item_basis + $unclassified * ( $purchase_value / $gross_total ),
                self::money_decimals() ) );
    }

    /** Refunds with line details can exclude refunded tax/shipping exactly. */
    public static function conversion_refunded_total( $order ) {
        $purchase_value = self::recorded_conversion_value( $order );
        $gross_meta = $order->get_meta( TheSocialTap_Orders::META_CONVERSION_GROSS );
        $gross_total = is_numeric( $gross_meta ) ? (float) $gross_meta : (float) $order->get_total();
        $gross_refunded = (float) $order->get_total_refunded();
        if ( $gross_refunded <= 0 || $purchase_value <= 0 ) {
            return 0.0;
        }
        if ( $gross_total <= 0 || $gross_refunded >= $gross_total ) {
            return $purchase_value;
        }
        $converted_refunds = 0.0;
        foreach ( $order->get_refunds() as $refund ) {
            $converted_refunds += self::conversion_refund_amount( $order, $refund );
        }
        return min( $purchase_value,
            round( $converted_refunds, self::money_decimals() ) );
    }
}

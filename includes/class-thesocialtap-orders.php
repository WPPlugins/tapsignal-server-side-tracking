<?php
/**
 * Server-side order tracking.
 *
 * Why this exists. Until now a purchase was only ever known because the buyer's
 * browser reached the thank-you page and our script read the order off it. That
 * holds for a card payment and falls apart everywhere else:
 *
 *   - iDEAL, Klarna, Mollie, PayPal and friends send the buyer to the bank. A
 *     good share of them pay and close the tab. The order is paid and nothing
 *     is ever measured.
 *   - WooCommerce hides the order details from a guest after a short grace
 *     period. Revisiting the same URL then returns a perfectly ordinary 200
 *     with no order on it, which no browser-side check can tell apart from
 *     success.
 *   - An automatic subscription renewal runs in a background job. There is no
 *     browser and no page at all.
 *
 * None of those are fixable in JavaScript. WooCommerce itself knows when an
 * order is paid, so this listens for that and reports from the server.
 *
 * The signed WooCommerce path is keyed on the order ID. For Meta its delivery
 * event ID matches Pixel Manager's browser Purchase (pmw_<order id>), so Meta
 * can deduplicate when both sources target the same dataset. A separate
 * Pixel Manager server sender still needs to be disabled during setup.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Orders {

    /** Order meta: set once a purchase has been reported, so retries stay silent. */
    const META_SENT = '_thesocialtap_purchase_sent';

    /** Refund meta: set once a refund has been reported. On the refund, not the
     *  order, because one order can be refunded more than once. */
    const META_REFUND_SENT = '_thesocialtap_refund_sent';

    /** Order meta holding the browser identity captured at checkout. */
    const META_IDENTITY = '_thesocialtap_identity';
    const META_CONSENT = '_thesocialtap_consent_snapshot';
    /**
     * When that choice was read, in Unix seconds. A renewal, a refund or a
     * late payment repeats the choice of the first checkout; with its moment
     * the service can tell a permission from January from a refusal in March.
     */
    const META_CONSENT_AT = '_thesocialtap_consent_at';
    const META_CONVERSION_VALUE = '_thesocialtap_conversion_value';
    const META_CONVERSION_GROSS = '_thesocialtap_conversion_gross_total';
    const META_CONVERSION_BASIS = '_thesocialtap_conversion_basis';

    /**
     * The cookies worth carrying into a server-side event.
     *
     * `_fbp` and `_fbc` are Meta's own; the rest are the click ids our script
     * stores when someone arrives from an ad. The cookie names are fixed by
     * The Social Tap tracking script. Without them a server-side event
     * has the customer's details but no idea which click caused the sale, and
     * an unattributed conversion teaches an ad platform nothing.
     */
    const IDENTITY_COOKIES = array(
        '_fbp'       => 'fbp',
        '_fbc'       => 'fbc',
        '_tst_gclid' => 'gclid',
        '_tst_gbraid' => 'gbraid',
        '_tst_wbraid' => 'wbraid',
        '_tst_msclk' => 'msclkid',
        '_tst_ttclk' => 'ttclid',
        '_tst_eid'   => 'externalId',
        '_ga'        => 'gaClientId', // Google Analytics' own; the API parses it.
        // The GA4 session of the property The Social Tap sends to, written by
        // our script. Without it GA4 books the purchase outside the visit and
        // reports its source as "(not set)".
        '_tst_gasid' => 'gaSessionId',
        // A browser opened through a Google test session link (Test events >
        // Google): its order shows in GA4 DebugView and is only validated by
        // Google Ads. The API checks the token against the running session.
        '_tst_test'  => 'testSession',
    );

    /**
     * Register on `plugins_loaded`, not immediately.
     *
     * Plugins load alphabetically, so "the-social-tap" runs before
     * "woocommerce" and `class_exists( 'WooCommerce' )` is false at that
     * moment. Checking it here meant every hook below was silently skipped and
     * not one order was ever reported. The plugin looked installed, the script
     * went out, and the server-side half simply did not exist.
     */
    public static function init() {
        add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 20 );
    }

    public static function register() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }

        // Capture who this is while the browser is still here. Both hooks,
        // because the classic checkout and the Store API used by the block
        // checkout do not share one.
        add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_identity' ), 10, 1 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'capture_identity' ), 10, 1 );
        // The block checkout creates a new customer's account AFTER the hook
        // above, so a shopper who gets an excluded role by signing up was
        // still a guest when their details were captured. Looked at again
        // once the order is complete, on both checkouts.
        add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'forget_capture_of_excluded' ), 10, 1 );
        add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'forget_capture_of_excluded' ), 10, 3 );

        // Report the purchase when the money is in.
        //
        // In practice the status hooks do all the work: WC_Order::save() fires
        // `woocommerce_order_status_*` from status_transition() before
        // payment_complete() gets to its own do_action, so the status hook
        // always reaches this first. `payment_complete` stays as a belt for
        // gateways that set the status by another route. The sent-flag keeps
        // them from reporting twice.
        add_action( 'woocommerce_payment_complete', array( __CLASS__, 'send_purchase' ), 10, 1 );
        add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'send_purchase' ), 10, 1 );
        add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'send_purchase' ), 10, 1 );

        // A renewal inherits the original order's delivery and value meta.
        // Strip those so it gets its own Purchase and current amount; keep the
        // identity meta to attribute it back to the original customer journey.
        add_filter( 'wcs_renewal_order_meta', array( __CLASS__, 'strip_sent_flag_from_renewal' ), 10, 1 );
        add_filter( 'wc_subscriptions_renewal_order_data', array( __CLASS__, 'strip_sent_flag_from_renewal' ), 10, 1 );

        // And report money going back out. Without this a shop with returns
        // reports more revenue than it made, for good, and the ad platform
        // keeps bidding on the difference.
        add_action( 'woocommerce_order_refunded', array( __CLASS__, 'send_refund' ), 10, 2 );
    }

    /**
     * Keep the old delivery and value off a renewal, but preserve visitor
     * identity. Both associative and row-list filter shapes are supported.
     */
    public static function strip_sent_flag_from_renewal( $data ) {
        if ( ! is_array( $data ) ) {
            return $data;
        }
        $remove = array( self::META_SENT, TheSocialTap_Delivery::PURCHASE_STATE,
            TheSocialTap_Delivery::WEBSITE_ID, self::META_CONVERSION_VALUE,
            self::META_CONVERSION_GROSS, self::META_CONVERSION_BASIS );
        foreach ( $remove as $key ) {
            unset( $data[ $key ] );
        }
        foreach ( $data as $index => $row ) {
            if ( is_array( $row ) && isset( $row['meta_key'] ) && in_array( $row['meta_key'], $remove, true ) ) {
                unset( $data[ $index ] );
            }
            if ( is_object( $row ) && isset( $row->meta_key ) && in_array( $row->meta_key, $remove, true ) ) {
                unset( $data[ $index ] );
            }
        }
        return $data;
    }

    /**
     * Store the browser's identity on the order.
     *
     * Read here rather than at send time on purpose: `payment_complete` can run
     * in a webhook from the payment provider, hours later, in a request that
     * has none of the buyer's cookies. Reading $_COOKIE there would quietly
     * attach nothing, or worse, whatever the provider's request happened to
     * carry.
     */
    public static function capture_identity( $order ) {
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }
        // Nothing is kept about a buyer whose order will never be reported:
        // a site that is not connected, or one of the shop's own people.
        if ( ! self::connected() ) {
            return;
        }
        if ( TheSocialTap_Exclusion::visitor_is_excluded() ) {
            $order->update_meta_data( TheSocialTap_Exclusion::META_PLACED_BY_EXCLUDED, '1' );
            return;
        }

        $identity = array();
        foreach ( self::IDENTITY_COOKIES as $cookie => $field ) {
            if ( ! empty( $_COOKIE[ $cookie ] ) ) {
                // Truncated, because a cookie holds kilobytes and the API
                // bounds these fields at 256 characters. An oversized value
                // meant the whole event was rejected, and anyone who can set a
                // cookie on a sibling subdomain can set one for every visitor.
                $identity[ $field ] = substr( sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ), 0, 255 );
            }
        }

        // The buyer's own IP and browser, captured while they are here.
        //
        // Meta documents the user agent as required for a website event sent
        // through the API. Reading either at send time would give the shop's
        // own server, or the payment provider's data centre, because that is
        // who delivers the webhook. WooCommerce stores both on the order for
        // exactly this reason.
        $ip = $order->get_customer_ip_address();
        if ( ! empty( $ip ) ) {
            $identity['clientIpAddress'] = $ip;
        }
        $ua = $order->get_customer_user_agent();
        if ( ! empty( $ua ) ) {
            $identity['clientUserAgent'] = substr( $ua, 0, 500 );
        }

        if ( ! empty( $identity ) ) {
            $order->update_meta_data( self::META_IDENTITY, wp_json_encode( $identity ) );
        }

        // Payment-provider callbacks have no shopper cookie. Keep the choice
        // known in this checkout on the order, read the same way as for a
        // form entry: a refusal in any source wins, and no source at all is
        // unknown and must not be turned into advertising permission.
        $consent = TheSocialTap_Gravity::consent();
        if ( 'unknown' !== $consent['analytics'] || 'unknown' !== $consent['marketing'] ) {
            $order->update_meta_data( self::META_CONSENT, self::consent_letter( $consent['analytics'] ) . ':' . self::consent_letter( $consent['marketing'] ) );
            $order->update_meta_data( self::META_CONSENT_AT, time() );
        }
    }

    /**
     * The consent fields of a report, for the purposes that are known (`g` or
     * `d`): marketing for the advertising platforms, statistics for Google
     * Analytics. The field names are fixed by The Social Tap service.
     */
    public static function consent_fields( $analytics_letter, $marketing_letter ) {
        $fields = array();
        if ( 'g' === $marketing_letter || 'd' === $marketing_letter ) {
            $fields['consentAdUserData'] = 'g' === $marketing_letter;
            $fields['consentAdPersonalization'] = 'g' === $marketing_letter;
        }
        if ( 'g' === $analytics_letter || 'd' === $analytics_letter ) {
            $fields['consentAnalytics'] = 'g' === $analytics_letter;
        }
        return $fields;
    }

    /** One purpose of the consent snapshot: g, d, or n for not known. */
    public static function consent_letter( $choice ) {
        if ( 'granted' === $choice ) {
            return 'g';
        }
        if ( 'denied' === $choice ) {
            return 'd';
        }
        return 'n';
    }

    /**
     * An order that turns out to belong to an excluded account keeps nothing
     * about the visitor: what the checkout captured goes and the mark is set.
     * Accepts an order or an order id (the classic checkout passes the id,
     * then the posted data, then the order).
     */
    public static function forget_capture_of_excluded( $order_or_id, $posted = null, $order = null ) {
        // A site that is not connected keeps nothing new on an order, not even the mark.
        if ( ! self::connected() ) {
            return;
        }
        $subject = $order_or_id;
        if ( is_object( $order ) ) {
            $subject = $order;
        }
        if ( ! is_object( $subject ) && function_exists( 'wc_get_order' ) ) {
            $subject = wc_get_order( $subject );
        }
        if ( ! is_object( $subject ) || ! method_exists( $subject, 'get_meta' ) ) {
            return;
        }
        if ( $subject->get_meta( TheSocialTap_Exclusion::META_PLACED_BY_EXCLUDED ) || ! TheSocialTap_Exclusion::order_is_excluded( $subject ) ) {
            return;
        }
        $subject->delete_meta_data( self::META_IDENTITY );
        $subject->delete_meta_data( self::META_CONSENT );
        $subject->delete_meta_data( self::META_CONSENT_AT );
        $subject->update_meta_data( TheSocialTap_Exclusion::META_PLACED_BY_EXCLUDED, '1' );
        $subject->save();
    }

    /** Both halves of the connection: the project and the key that signs reports. */
    public static function connected() {
        return '' !== (string) get_option( 'thesocialtap_webhook_key', '' )
            && '' !== (string) get_option( 'thesocialtap_website_id', '' );
    }

    /**
     * Whether an order was placed after this site was connected to its current
     * project. Without a known connection time nothing qualifies.
     */
    public static function placed_since_connecting( $order ) {
        $started_at = (int) get_option( 'thesocialtap_delivery_started_at', 0 );
        if ( $started_at <= 0 || ! $order || ! method_exists( $order, 'get_date_created' ) ) {
            return false;
        }
        $created = $order->get_date_created();
        if ( ! $created ) {
            return false;
        }
        return $created->getTimestamp() >= $started_at;
    }

    /**
     * Report a paid order, once.
     */
    public static function send_purchase( $order_id ) {
        // Both halves, so a disconnect really disconnects. The key alone used
        // to be enough to keep reporting orders after the site had been
        // disconnected in the settings.
        $key = get_option( 'thesocialtap_webhook_key', '' );
        if ( empty( $key ) || empty( get_option( 'thesocialtap_website_id', '' ) ) ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        if ( ! self::eligible_purchase( $order ) ) {
            return;
        }

        TheSocialTap_Delivery::queue_purchase( $order );
    }

    /** Keep admin/import orders out while allowing a real checkout and renewal. */
    public static function eligible_purchase( $order ) {
        // A full refund can arrive before Action Scheduler delivers the paid
        // purchase. Woo then changes the status to refunded, but date_paid is
        // still proof that money was captured and must be corrected.
        if ( ! $order || ( ! $order->is_paid() && ! $order->get_date_paid() ) ) {
            return false;
        }
        // The shop's own people are not measured. Asked here, so the purchase,
        // the renewal, the queued task and the daily catch-up all get the
        // same answer.
        if ( TheSocialTap_Exclusion::order_is_excluded( $order ) ) {
            return false;
        }
        // An order placed before this site was connected to its project is
        // never reported, also not when its status changes afterwards.
        if ( ! self::placed_since_connecting( $order ) ) {
            return false;
        }
        // WooCommerce puts cash-on-delivery orders in Processing before money
        // is collected. is_paid() follows that status, so it alone would send
        // an unpaid Purchase from the block checkout.
        if ( 'cod' === $order->get_payment_method() && ! $order->get_date_paid() ) {
            return false;
        }
        $created_via = method_exists( $order, 'get_created_via' ) ? $order->get_created_via() : '';
        if ( in_array( $created_via, array( 'checkout', 'store-api' ), true ) ) {
            return true;
        }
        if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
            return true;
        }
        // An alternative checkout can name its own created_via value. The
        // identity we captured during that buyer's checkout is stronger proof
        // than a plugin-name allowlist, and admin-created orders lack it.
        return ! empty( $order->get_meta( self::META_IDENTITY ) );
    }

    /**
     * Report money going back to the buyer.
     *
     * Only for an order we actually reported: correcting a conversion that was
     * never sent is a correction to nothing, and Google answers such an
     * adjustment with an error that looks like a real failure.
     *
     * The flag lives on the refund, not on the order, because a shop can refund
     * the same order several times and each of those is its own correction. One
     * flag on the order would report the first and silently swallow the rest.
     */
    public static function send_refund( $order_id, $refund_id ) {
        $key = get_option( 'thesocialtap_webhook_key', '' );
        if ( empty( $key ) || empty( get_option( 'thesocialtap_website_id', '' ) ) ) {
            return;
        }

        $order  = wc_get_order( $order_id );
        $refund = wc_get_order( $refund_id );
        if ( ! $order || ! $refund ) {
            return;
        }
        if ( TheSocialTap_Exclusion::order_is_excluded( $order ) ) {
            return;
        }
        // A fully refunded order no longer has a paid status. Its recorded
        // purchase is still the exact conversion this refund must correct.
        if ( ! $order->get_meta( self::META_SENT ) && ! self::eligible_purchase( $order ) ) {
            return;
        }

        if ( $refund->get_meta( self::META_REFUND_SENT ) ) {
            return;
        }
        TheSocialTap_Delivery::queue_refund( $order, $refund );
    }

    /**
     * Turn a refund into the payload the collect endpoint expects.
     *
     * Three amounts travel, and they are not interchangeable:
     *
     * - `value` is THIS refund on the original conversion-value basis. GA4's
     *   refund must reverse the value that its Purchase used.
     * - `orderTotal` is what the order was worth when we reported it.
     * - `totalRefunded` is everything refunded so far, this one included.
     *
     * The last two are what let the server decide between removing the
     * conversion and restating its value, and that decision needs the running
     * total rather than this single refund. A shop that returns an order in
     * three goes must end up retracted, not restated three times.
     */
    public static function refund_payload( $order, $refund ) {
        $payload = array(
            'track'         => 'Refund',
            'value'         => TheSocialTap_Order_Value::conversion_refund_amount( $order, $refund ),
            'currency'      => $order->get_currency(),
            'orderId'       => (string) $order->get_id(),
            'transactionId' => (string) $order->get_order_number(),
            'refundId'      => (string) $refund->get_id(),
            // Google RESTATEMENT uses the same conversion-value basis as the
            // original Purchase, even when the shop excludes tax or shipping.
            'orderTotal'    => TheSocialTap_Order_Value::recorded_conversion_value( $order ),
            'totalRefunded' => TheSocialTap_Order_Value::conversion_refunded_total( $order ),
            'url'           => self::public_order_url( $order ),
            'occurredAt'    => self::timestamp_of( $refund->get_date_created(), time() ),
        );

        $contents = self::refund_contents( $order, $refund );
        if ( ! empty( $contents ) ) {
            $payload['contents'] = $contents;
        }

        return self::add_customer( $payload, $order );
    }

    /**
     * The lines that went back, when the shop refunded specific items. GA4
     * shows item-level refunds off this; a refund typed in as a bare amount
     * has no lines and that is a legitimate shape, not an error. The unit
     * price follows the same basis as the purchase lines: with tax when the
     * order's conversion value has tax.
     */
    public static function refund_contents( $order, $refund ) {
        $prices_with_tax = TheSocialTap_Order_Value::line_prices_include_tax( $order );
        $contents = array();
        foreach ( $refund->get_items() as $item ) {
            $quantity = abs( (int) $item->get_quantity() );
            if ( 0 === $quantity ) {
                continue;
            }
            $amount = (float) $item->get_total();
            if ( $prices_with_tax ) {
                $amount += (float) $item->get_total_tax();
            }
            $id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
            $contents[] = array(
                'id'        => (string) $id,
                'quantity'  => $quantity,
                'itemPrice' => abs( $amount ) / $quantity,
            );
        }
        return $contents;
    }

    /** Freeze the value/basis before a queued report can outlive a settings change. */
    public static function pin_conversion_value( $order ) {
        return TheSocialTap_Order_Value::pin_conversion_value( $order );
    }

    /** Only the shop's own scheme, host and path may reach an ad platform. */
    public static function public_order_url( $order ) {
        $home = home_url( '/' );
        $site = wp_parse_url( $home );
        $order_url = wp_parse_url( $order->get_checkout_order_received_url() );
        if ( ! is_array( $site ) || ! is_array( $order_url )
            || empty( $site['host'] ) || empty( $order_url['host'] )
            || ! isset( $order_url['scheme'] )
            || ! in_array( strtolower( $order_url['scheme'] ), array( 'http', 'https' ), true )
            || strtolower( $site['host'] ) !== strtolower( $order_url['host'] )
            || ( isset( $site['port'] ) ? (int) $site['port'] : null )
                !== ( isset( $order_url['port'] ) ? (int) $order_url['port'] : null ) ) {
            return strtok( $home, '?#' );
        }
        $port = isset( $order_url['port'] ) ? ':' . (int) $order_url['port'] : '';
        $path = isset( $order_url['path'] ) && '/' === substr( $order_url['path'], 0, 1 )
            ? $order_url['path'] : '/';
        return strtolower( $order_url['scheme'] ) . '://' . $order_url['host'] . $port . $path;
    }

    /** The order's paid date as Unix seconds, its creation date for a gateway that sets none. */
    public static function paid_at( $order ) {
        $created = self::timestamp_of( $order->get_date_created(), time() );
        return self::timestamp_of( $order->get_date_paid(), $created );
    }

    /** A WC_DateTime as Unix seconds, or the fallback when there is none. */
    private static function timestamp_of( $date, $fallback ) {
        if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) ) {
            return (int) $date->getTimestamp();
        }
        return (int) $fallback;
    }

    /**
     * Turn an order into the payload the collect endpoint expects. The field
     * names are fixed by The Social Tap service.
     */
    public static function purchase_payload( $order ) {
        $contents  = array();
        $num_items = 0;
        $prices_with_tax = TheSocialTap_Order_Value::line_prices_include_tax( $order );
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            if ( ! $product ) {
                continue;
            }
            // The variation where there is one, the product otherwise. Meta
            // matches content_ids against the catalogue, and a catalogue is
            // keyed on the thing that was actually bought.
            $id       = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
            $quantity = (int) $item->get_quantity();
            $contents[] = array(
                'id'        => (string) $id,
                'quantity'  => $quantity,
                // The unit price paid, after discount, with tax when the value has it.
                'itemPrice' => (float) $order->get_item_total( $item, $prices_with_tax, true ),
                // GA4 lists a product without a name as "(not set)".
                'title'     => substr( wp_strip_all_tags( $item->get_name() ), 0, 255 ),
            );
            $num_items += $quantity;
        }

        $payload = array(
            'track'    => 'Purchase',
            'value'    => TheSocialTap_Order_Value::recorded_conversion_value( $order ),
            'currency' => $order->get_currency(),
            'orderId'  => (string) $order->get_id(),
            'transactionId' => (string) $order->get_order_number(),
            'numItems' => $num_items,
            // The full WooCommerce URL contains the private order key; other
            // query parameters can also contain visitor data. None may reach
            // our event log or an advertising platform.
            'url'      => self::public_order_url( $order ),
            // When the money came in. The report itself runs from Action
            // Scheduler, which on a quiet shop is hours later.
            'occurredAt' => self::paid_at( $order ),
        );

        if ( ! empty( $contents ) ) {
            $payload['contents'] = $contents;
        }

        return self::add_customer( $payload, $order );
    }

    /**
     * Put the buyer on a payload.
     *
     * Shared by the purchase and the refund on purpose. Two copies of this
     * would drift, and the way it would show is that corrections stop matching
     * the conversions they correct: same shop, same order, different identity,
     * and no error anywhere.
     *
     * All of it optional, all of it hashed on our side. A guest order is not
     * identity-poor: the address alone carries most of what an ad platform
     * matches on.
     */
    public static function add_customer( $payload, $order ) {
        $consent = (string) $order->get_meta( self::META_CONSENT );
        // Only a choice the visitor made: `g` or `d`, per purpose. `n` is "not
        // chosen", and sending that as a refusal would state something nobody
        // said. The snapshot is `<statistics>:<marketing>`.
        if ( preg_match( '/^[gdn]:[gdn]$/', $consent ) ) {
            $payload = array_merge( $payload, self::consent_fields( substr( $consent, 0, 1 ), substr( $consent, 2, 1 ) ) );
            $consent_at = (int) $order->get_meta( self::META_CONSENT_AT );
            // With any choice that is sent, marketing or statistics, so every
            // stated choice carries the moment it was read.
            if ( $consent_at > 0 && ( isset( $payload['consentAdUserData'] ) || isset( $payload['consentAnalytics'] ) ) ) {
                // Field name fixed by The Social Tap service.
                $payload['consentObservedAt'] = $consent_at;
            }
        }
        $identity = json_decode( (string) $order->get_meta( self::META_IDENTITY ), true );
        if ( ! is_array( $identity ) ) {
            $identity = array();
        }

        $fields = array(
            'email'     => $order->get_billing_email(),
            'phone'     => $order->get_billing_phone(),
            'firstName' => $order->get_billing_first_name(),
            'lastName'  => $order->get_billing_last_name(),
            'city'      => $order->get_billing_city(),
            'postCode'  => $order->get_billing_postcode(),
            'country'   => $order->get_billing_country(),
            'state'     => $order->get_billing_state(),
        );
        foreach ( $fields as $name => $value ) {
            if ( ! empty( $value ) ) {
                $payload[ $name ] = $value;
            }
        }

        // The click that caused the sale, as captured while the buyer was here.
        foreach ( array( 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid', 'externalId', 'gaClientId', 'gaSessionId', 'testSession' ) as $field ) {
            if ( ! empty( $identity[ $field ] ) ) {
                $payload[ $field ] = $identity[ $field ];
            }
        }

        // The browser's own identifiers, passed through whole.
        //
        // These were captured and then thrown away: the payload carried only
        // the click ids, so the one buyer this whole path exists for, a
        // first-time guest who paid through iDEAL and never came back, arrived
        // at Meta with no browser id, no device and no address. There was no
        // earlier session to enrich from either, because it was their first.
        //
        // `fbc` goes as the cookie rather than the bare click id on purpose:
        // the cookie carries the moment of the click, and rebuilding it at send
        // time reports a click from six days ago as one from checkout.
        foreach ( array( 'fbp', 'fbc', 'clientIpAddress', 'clientUserAgent' ) as $field ) {
            if ( ! empty( $identity[ $field ] ) ) {
                $payload[ $field ] = $identity[ $field ];
            }
        }

        return $payload;
    }
}

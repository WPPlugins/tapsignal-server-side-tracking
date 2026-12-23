<?php
/**
 * WordPress' own privacy tools.
 *
 * Three things a site owner expects from a plugin that handles personal
 * data: a text to put in the site's privacy policy, and the stored data of
 * one person in the export and in the erasure that WordPress offers under
 * Tools. What this plugin stores about a person is on the WooCommerce order:
 * the browser cookies, IP address and user agent captured at checkout, and
 * the consent choice. They also go when WooCommerce itself anonymises an
 * order. What waits elsewhere for a short time (a form entry's visit, a
 * queued conversion from the site's own code) is not covered by these tools;
 * the readme says how long each is kept.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Privacy {

    const GROUP_ID = 'thesocialtap_orders';

    /** The cookies, IP address, user agent and choice a version before 1.4.0 kept on an order. */
    const LEGACY_CAPTURE_KEYS = array( '_tst_identity', '_tst_consent_snapshot' );

    /** Orders looked at in one request; WordPress calls again with the next page until `done`. */
    const PAGE_SIZE = 50;

    public static function init() {
        add_action( 'admin_init', array( __CLASS__, 'suggest_policy_text' ) );
        add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
        // WooCommerce anonymises an order on an erasure request (when the shop
        // set that) and after its own retention period, and replaces the
        // billing email while doing so. Our eraser, which looks orders up by
        // that email, would then find nothing: remove our part right there.
        add_action( 'woocommerce_privacy_remove_order_personal_data', array( __CLASS__, 'forget_order' ), 10, 1 );
        add_action( 'woocommerce_privacy_remove_subscription_personal_data', array( __CLASS__, 'forget_order' ), 10, 1 );
    }

    /** Remove what this plugin keeps about the buyer on one order. Returns whether anything was there. */
    public static function forget_order( $order ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'delete_meta_data' ) || ! self::has_something_to_forget( $order ) ) {
            return false;
        }
        $order->delete_meta_data( TheSocialTap_Orders::META_IDENTITY );
        // What a version before 1.4.0 captured, under its old names.
        foreach ( self::LEGACY_CAPTURE_KEYS as $legacy_key ) {
            $order->delete_meta_data( $legacy_key );
        }
        // A refusal stays. It identifies nobody, and without it a later refund
        // or renewal of this order would be reported as "no choice known" and
        // forwarded for a buyer who said no.
        if ( false === strpos( (string) $order->get_meta( TheSocialTap_Orders::META_CONSENT ), 'd' ) ) {
            $order->delete_meta_data( TheSocialTap_Orders::META_CONSENT );
            // The moment a choice was read belongs to that choice and goes with it.
            $order->delete_meta_data( TheSocialTap_Orders::META_CONSENT_AT );
        }
        $order->save();
        return true;
    }

    /** Whether an erasure would still change this order: captured details, or a choice that is not a refusal. */
    private static function has_something_to_forget( $order ) {
        if ( '' !== (string) $order->get_meta( TheSocialTap_Orders::META_IDENTITY ) ) {
            return true;
        }
        foreach ( self::LEGACY_CAPTURE_KEYS as $legacy_key ) {
            if ( '' !== (string) $order->get_meta( $legacy_key ) ) {
                return true;
            }
        }
        $consent = (string) $order->get_meta( TheSocialTap_Orders::META_CONSENT );
        return '' !== $consent && false === strpos( $consent, 'd' );
    }

    public static function suggest_policy_text() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        wp_add_privacy_policy_content( 'TapSignal Server-Side Tracking', wp_kses_post( wpautop( self::policy_text(), false ) ) );
    }

    private static function policy_text() {
        $paragraphs = array(
            '<span class="privacy-policy-tutorial">' . __( 'This text describes what the TapSignal plugin does on a site that is connected to The Social Tap. Adapt it to how you use the service and to the advertising platforms you connected there.', 'tapsignal-server-side-tracking' ) . '</span>',
            __( 'We use The Social Tap, a conversion tracking service of The Social Tap LLC, to measure visits, form entries and orders and to report conversions to the advertising platforms we use.', 'tapsignal-server-side-tracking' ),
            __( 'When you visit this site, a script of The Social Tap receives the pages you view and the actions you take, with your IP address, browser details, the address of the page and of the page you came from, advertising click identifiers and cookies. It sets its own cookies for this, among them a visitor ID that is kept for 390 days. Email addresses, phone numbers and names you type into a form are sent to The Social Tap in hashed form, also when you refused marketing cookies; they are then not passed on to an advertising platform. Unless the script knows that you refused marketing cookies, it also loads the scripts of the advertising platforms we connected, takes a browser fingerprint and sends your email address and name in readable form to The Social Tap. Unless it knows that you refused statistics cookies, it loads Google Analytics if we connected it. The script knows your choice when this site passes it on or when it can read it from our cookie banner; when it cannot, it follows the default we set in The Social Tap. The Social Tap forwards the actions it receives to the advertising platforms we connected, unless it knows that you refused marketing cookies, and to Google Analytics if we connected it, unless you refused statistics cookies.', 'tapsignal-server-side-tracking' ),
            __( 'When you place an order, our server sends the order (number, value, items) together with your billing name, email address, phone number, city, postcode, state and country, your cookie choice, and the click identifiers, cookies, IP address and browser details captured at checkout to The Social Tap. The same happens for a refund, a cancellation and a subscription renewal of that order. When you send a form on this site, our server can send your email address, phone number and name with the same details of your visit. The Social Tap hashes your email address, phone number, name and address before it forwards a conversion to an advertising platform, except that Google can receive your country and postcode in readable form and, if we switched that on, LinkedIn your first and last name; your IP address, browser details, cookies, click identifiers and the address of the page are forwarded readable, or hashed where a platform asks for that. A server-side container or webhook we added ourselves receives the data whatever your cookie choice.', 'tapsignal-server-side-tracking' ),
            __( 'On this site the cookies, IP address, browser details and cookie choice captured at checkout are stored with your order. They can be exported and erased with the personal data tools of this site, except for an order in the trash; a refusal of cookies stays with the order, so it keeps being respected. Your cookie choice is kept with your order and with a form entry you send. For a form entry that waits to be sent, the cookies and page address of your visit are kept with the entry, normally for at most seven days. When our own code reports a conversion, such as a signup, what it sends (the details we pass, such as your email address and phone number, and the address, cookies, click identifiers, IP address and browser details of the request) is kept with the waiting task until it is sent, and normally up to 30 days after that in the log of the task queue; the personal data tools of this site do not cover it.', 'tapsignal-server-side-tracking' ),
            sprintf(
                /* translators: %s: the address of The Social Tap's privacy policy */
                __( 'The privacy policy of The Social Tap: %s', 'tapsignal-server-side-tracking' ),
                THESOCIALTAP_APP_URL . '/privacy'
            ),
        );
        return implode( "\n\n", $paragraphs );
    }

    public static function register_exporter( $exporters ) {
        if ( ! is_array( $exporters ) ) {
            $exporters = array();
        }
        $exporters['tapsignal-server-side-tracking'] = array(
            'exporter_friendly_name' => __( 'TapSignal order tracking data', 'tapsignal-server-side-tracking' ),
            'callback'               => array( __CLASS__, 'export' ),
        );
        return $exporters;
    }

    public static function register_eraser( $erasers ) {
        if ( ! is_array( $erasers ) ) {
            $erasers = array();
        }
        $erasers['tapsignal-server-side-tracking'] = array(
            'eraser_friendly_name' => __( 'TapSignal order tracking data', 'tapsignal-server-side-tracking' ),
            'callback'             => array( __CLASS__, 'erase' ),
        );
        return $erasers;
    }

    /**
     * One page of this person's orders: those with this billing email, and
     * those on the account that has this email address (under another billing
     * email). Empty without WooCommerce. `full` says whether another page can
     * follow.
     */
    private static function orders_of( $email_address, $page ) {
        $found = array( 'orders' => array(), 'full' => false );
        $email_address = (string) $email_address;
        if ( ! function_exists( 'wc_get_orders' ) || '' === $email_address ) {
            return $found;
        }
        $by_email = self::order_page( array( 'billing_email' => $email_address ), $page );
        $found['orders'] = $by_email;
        $found['full'] = count( $by_email ) >= self::PAGE_SIZE;
        $user = get_user_by( 'email', $email_address );
        // WooCommerce Subscriptions copies what is on the first order to the
        // subscription and from there to every renewal, so the subscriptions
        // are looked at as well, whatever their status; without them a renewal
        // would bring back what was just erased. Asked through Subscriptions'
        // own function: an order query does not return a subscription that is
        // active. Of the account with this email address, and of the accounts
        // the orders with this billing email belong to (a buyer whose billing
        // email differs from their account email). All of them on the first page.
        if ( 1 === max( 1, (int) $page ) && function_exists( 'wcs_get_users_subscriptions' ) ) {
            $account_ids = array();
            if ( $user ) {
                $account_ids[] = (int) $user->ID;
            }
            foreach ( $by_email as $order ) {
                $customer_id = method_exists( $order, 'get_customer_id' ) ? (int) $order->get_customer_id() : 0;
                if ( $customer_id > 0 ) {
                    $account_ids[] = $customer_id;
                }
            }
            foreach ( array_unique( $account_ids ) as $account_id ) {
                foreach ( (array) wcs_get_users_subscriptions( $account_id ) as $subscription ) {
                    if ( is_object( $subscription ) && method_exists( $subscription, 'get_meta' ) ) {
                        $found['orders'][] = $subscription;
                    }
                }
            }
        }
        if ( ! $user ) {
            return $found;
        }
        $by_account = self::order_page( array( 'customer_id' => (int) $user->ID ), $page );
        $found['full'] = $found['full'] || count( $by_account ) >= self::PAGE_SIZE;
        foreach ( $by_account as $order ) {
            // Already in the first list.
            if ( 0 === strcasecmp( (string) $order->get_billing_email(), $email_address ) ) {
                continue;
            }
            $found['orders'][] = $order;
        }
        return $found;
    }

    private static function order_page( $filter, $page ) {
        $orders = wc_get_orders( array_merge( $filter, array(
            'limit'   => self::PAGE_SIZE,
            'page'    => max( 1, (int) $page ),
            'orderby' => 'ID',
            'order'   => 'ASC',
        ) ) );
        if ( ! is_array( $orders ) ) {
            return array();
        }
        return $orders;
    }

    /** What is stored about the buyer on one order, as name and value rows. */
    private static function stored_rows( $order ) {
        $rows = array();
        $identity = json_decode( (string) $order->get_meta( TheSocialTap_Orders::META_IDENTITY ), true );
        if ( ! is_array( $identity ) ) {
            // An order captured by a version before 1.4.0.
            $identity = json_decode( (string) $order->get_meta( '_tst_identity' ), true );
        }
        if ( is_array( $identity ) ) {
            foreach ( $identity as $field => $value ) {
                if ( is_scalar( $value ) && '' !== (string) $value ) {
                    $rows[] = array( 'name' => (string) $field, 'value' => (string) $value );
                }
            }
        }
        $consent = (string) $order->get_meta( TheSocialTap_Orders::META_CONSENT );
        if ( '' !== $consent ) {
            $rows[] = array( 'name' => __( 'Cookie choice at checkout (analytics:marketing)', 'tapsignal-server-side-tracking' ), 'value' => $consent );
            $consent_at = (int) $order->get_meta( TheSocialTap_Orders::META_CONSENT_AT );
            if ( $consent_at > 0 ) {
                $rows[] = array( 'name' => __( 'Cookie choice read at', 'tapsignal-server-side-tracking' ), 'value' => gmdate( 'Y-m-d H:i:s', $consent_at ) . ' UTC' );
            }
        }
        return $rows;
    }

    public static function export( $email_address, $page = 1 ) {
        $found = self::orders_of( $email_address, $page );
        $items = array();
        foreach ( $found['orders'] as $order ) {
            $rows = self::stored_rows( $order );
            if ( empty( $rows ) ) {
                continue;
            }
            $items[] = array(
                'group_id'    => self::GROUP_ID,
                'group_label' => __( 'TapSignal order tracking data', 'tapsignal-server-side-tracking' ),
                'item_id'     => 'thesocialtap-order-' . (int) $order->get_id(),
                'data'        => array_merge(
                    array( array( 'name' => __( 'Order', 'tapsignal-server-side-tracking' ), 'value' => (string) $order->get_order_number() ) ),
                    $rows
                ),
            );
        }
        return array( 'data' => $items, 'done' => ! $found['full'] );
    }

    public static function erase( $email_address, $page = 1 ) {
        $found = self::orders_of( $email_address, $page );
        $removed = false;
        $refusal_kept = false;
        foreach ( $found['orders'] as $order ) {
            if ( self::forget_order( $order ) ) {
                $removed = true;
            }
            if ( '' !== (string) $order->get_meta( TheSocialTap_Orders::META_CONSENT ) ) {
                $refusal_kept = true;
            }
        }
        $messages = array();
        if ( $refusal_kept ) {
            $messages[] = __( 'TapSignal kept the refusal of marketing or statistics cookies on an order, so a later refund or renewal of that order is still treated as refused.', 'tapsignal-server-side-tracking' );
        }
        return array(
            'items_removed'  => $removed,
            'items_retained' => $refusal_kept,
            'messages'       => $messages,
            'done'           => ! $found['full'],
        );
    }
}

<?php
/**
 * The shop's own funnel, told by WooCommerce instead of guessed from the page.
 *
 * Without this, the tracking script works out the funnel by reading the
 * storefront: find a price on the page, find an add-to-cart button, hope the
 * theme puts the number somewhere recognisable. That is a heuristic, and a
 * block theme often has no element it knows, so product views arrive without
 * a value. A conversion without a value teaches an ad platform almost nothing.
 *
 * Here WooCommerce tells us the product, the price, the currency and the cart
 * total, and the event carries what it carries.
 *
 * Why this cannot double count: every event here goes out through
 * `trackEcommerce`, which takes the same first-wins claim the script's own
 * detectors share. Whoever is first sends; the others stand down.
 *
 * The events are pushed onto `TheSocialTapQ` (a name fixed by The Social Tap
 * tracking script), not called directly. They are replayed in the footer while
 * the script loads asynchronously from the head, so the queue is the only
 * order that is guaranteed.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Ecommerce {

    const HANDLE = 'thesocialtap-woocommerce-events';

    /** WooCommerce session key for add-to-cart events not yet printed. */
    const SESSION_KEY = 'thesocialtap_pending_add_to_cart';

    /** The global assets/woocommerce-events.js reads, set by wp_localize_script. */
    const CONFIG_OBJECT = 'TheSocialTapWooEvents';

    /**
     * Initialize the funnel hooks.
     *
     * Only when WooCommerce is actually there. The plugin is installed on plain
     * WordPress sites too, and a fatal on `WC()` would take their whole shop
     * front end down over a tracking feature.
     */
    public static function init() {
        add_action( 'plugins_loaded', array( __CLASS__, 'register' ), 20 );
    }

    public static function register() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_events' ) );
        add_action( 'wp_ajax_thesocialtap_cart_events', array( __CLASS__, 'ajax_cart_events' ) );
        add_action( 'wp_ajax_nopriv_thesocialtap_cart_events', array( __CLASS__, 'ajax_cart_events' ) );
        // Both add-to-cart routes. The classic form posts and reloads, the
        // block and AJAX themes do not, and a shop can use both on one page.
        add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'remember_add_to_cart' ), 10, 6 );
    }

    /**
     * Remember an add-to-cart so the next page render can report it.
     *
     * The hook fires during a POST or an AJAX request, where there is no page
     * to print into. WooCommerce's own session carries it to the render that
     * follows, which is the same trip the cart itself makes.
     */
    public static function remember_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
        if ( ! function_exists( 'WC' ) || ! WC()->session ) {
            return;
        }
        // Nothing is kept for a render that will never report it: a site that
        // is not connected, or one of the shop's own people.
        if ( ! get_option( 'thesocialtap_website_id', '' ) || TheSocialTap_Script::visitor_is_excluded() ) {
            return;
        }
        $product = wc_get_product( $variation_id ? $variation_id : $product_id );
        if ( ! $product ) {
            return;
        }
        $unit_price = (float) wc_get_price_to_display( $product );
        $event = array(
            'id'         => (string) $product->get_id(),
            // The product page it was added from, which for a variation is
            // its parent. page_events() needs it to recognise the reload.
            'product_id' => (string) $product_id,
            'claim_id'   => wp_generate_uuid4(),
            'quantity'   => (int) $quantity,
            'unit_price' => $unit_price,
            'value'      => $unit_price * (int) $quantity,
        );
        $queue = WC()->session->get( self::SESSION_KEY );
        if ( ! is_array( $queue ) ) {
            $queue = array();
        }
        $queue[] = $event;
        WC()->session->set( self::SESSION_KEY, $queue );
    }

    /**
     * Enqueue the add-to-cart listener and attach this page's events to it.
     *
     * Both travel in one localized object: the listener reads the AJAX
     * configuration and replays `pageEvents` onto the queue when it runs.
     */
    public static function enqueue_events() {
        if ( ! get_option( 'thesocialtap_website_id', '' ) || TheSocialTap_Script::visitor_is_excluded() ) {
            return;
        }
        wp_enqueue_script( self::HANDLE, THESOCIALTAP_PLUGIN_URL . 'assets/woocommerce-events.js',
            array(), THESOCIALTAP_VERSION, true );
        wp_localize_script( self::HANDLE, self::CONFIG_OBJECT, array(
            'url'        => admin_url( 'admin-ajax.php' ),
            'nonce'      => wp_create_nonce( 'thesocialtap_cart_events' ),
            // Nested, so wp_localize_script keeps the numbers as numbers. It
            // only casts top-level scalars to strings.
            'pageEvents' => self::page_events(),
        ) );
    }

    /**
     * Return the WooCommerce facts after a successful AJAX add.
     *
     * For reviewers, on the nonce: it is verified for a logged-in user only.
     * A guest's nonce is the same for every guest and comes from a page that a
     * full-page cache may have served for longer than a nonce lives, so for
     * guests it would only make this fail on cached shops, without protecting
     * anything. What protects a guest is the WooCommerce session: this
     * endpoint only reads, and then empties, the queue of products the caller
     * added to their own cart in their own session. It changes nothing else
     * and cannot reach another visitor's session.
     */
    public static function ajax_cart_events() {
        $nonce_refused = is_user_logged_in() && ! check_ajax_referer( 'thesocialtap_cart_events', 'nonce', false );
        if ( $nonce_refused || ! get_option( 'thesocialtap_website_id', '' ) || TheSocialTap_Script::visitor_is_excluded() ) {
            wp_send_json_error( array( 'message' => __( 'Unavailable', 'tapsignal-server-side-tracking' ) ), 403 );
        }
        $events = array();
        foreach ( self::take_pending_add_to_cart() as $pending ) {
            if ( ! self::valid_pending_add( $pending ) ) {
                continue;
            }
            $events[] = array(
                'name' => 'AddToCart',
                'params' => self::add_to_cart_params( $pending ),
                'actionId' => self::claim_id( $pending ),
            );
        }
        wp_send_json_success( array( 'events' => $events ) );
    }

    private static function claim_id( $pending ) {
        if ( isset( $pending['claim_id'] ) ) {
            return $pending['claim_id'];
        }
        return wp_generate_uuid4();
    }

    private static function valid_pending_add( $pending ) {
        return is_array( $pending ) && isset( $pending['id'], $pending['quantity'],
            $pending['unit_price'], $pending['value'] );
    }

    private static function add_to_cart_params( $pending ) {
        return array(
            'value'        => $pending['value'],
            'currency'     => get_woocommerce_currency(),
            'content_ids'  => $pending['id'],
            'content_type' => 'product',
            'num_items'    => $pending['quantity'],
            'contents'     => array( array(
                'id'         => $pending['id'],
                'quantity'   => $pending['quantity'],
                'item_price' => $pending['unit_price'],
            ) ),
        );
    }

    /**
     * The events this page render is entitled to, in queue order. Each one is
     * the argument list of a `trackEcommerce` call: name, params, action id.
     */
    public static function page_events() {
        $events = array();
        $added_products = array();

        foreach ( self::take_pending_add_to_cart() as $pending ) {
            if ( ! self::valid_pending_add( $pending ) ) {
                continue;
            }
            $events[] = array( 'AddToCart', self::add_to_cart_params( $pending ), self::claim_id( $pending ) );
            $added_products[] = (string) $pending['id'];
            if ( isset( $pending['product_id'] ) ) {
                $added_products[] = (string) $pending['product_id'];
            }
        }

        if ( function_exists( 'is_product' ) && is_product() ) {
            $product = wc_get_product( get_the_ID() );
            if ( $product && ! self::is_add_to_cart_reload( $product, $added_products ) ) {
                $events[] = array( 'ViewContent', array(
                    'value'        => (float) wc_get_price_to_display( $product ),
                    'currency'     => get_woocommerce_currency(),
                    'content_ids'  => (string) $product->get_id(),
                    'content_type' => 'product',
                    'content_name' => $product->get_name(),
                ), null );
            }
        }

        // The checkout page, but not the order-received page that lives at the
        // same route. That one is the purchase, and the purchase is sent
        // server-side with the real order behind it.
        if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
            $cart = self::cart_snapshot();
            if ( $cart ) {
                $events[] = array( 'InitiateCheckout', $cart, null );
            }
        }

        return $events;
    }

    /**
     * Whether this product page render is the add-to-cart itself, not a view.
     *
     * The classic add-to-cart form posts to the product page, and WooCommerce
     * renders that same page again as the answer (or redirects back to it).
     * The visitor saw the product once; a second ViewContent counted every
     * add as another product view (staging T3-X3, 7 November 2026). The
     * request still carries `add-to-cart` (WooCommerce's own field name), and
     * after a redirect the add this render reports names the product.
     */
    private static function is_add_to_cart_reload( $product, $added_products ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only: whether WooCommerce's own add-to-cart field is present decides if this render is the reload after an add. Nothing is stored or changed, and the value itself is not used.
        if ( isset( $_REQUEST['add-to-cart'] ) ) {
            return true;
        }
        return in_array( (string) $product->get_id(), $added_products, true );
    }

    /** The pending add-to-cart, read once and cleared. */
    private static function take_pending_add_to_cart() {
        if ( ! function_exists( 'WC' ) || ! WC()->session ) {
            return array();
        }
        $pending = WC()->session->get( self::SESSION_KEY );
        if ( empty( $pending ) || ! is_array( $pending ) ) {
            return array();
        }
        WC()->session->set( self::SESSION_KEY, null );
        return $pending;
    }

    /**
     * The cart as WooCommerce has it: the total the customer is about to pay,
     * the currency it is in, and how many items are in the basket.
     */
    private static function cart_snapshot() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
            return null;
        }
        $ids      = array();
        $contents = array();
        foreach ( WC()->cart->get_cart() as $item ) {
            $id    = ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'];
            $ids[] = (string) $id;
            $line_quantity = (int) $item['quantity'];
            $item_price    = 0.0;
            if ( $line_quantity > 0 ) {
                $item_price = round( (float) $item['line_total'] / $line_quantity, 2 );
            }
            $contents[]    = array(
                'id'         => (string) $id,
                'quantity'   => $line_quantity,
                'item_price' => $item_price,
            );
        }

        return array(
            'value'        => (float) WC()->cart->get_total( 'edit' ),
            'currency'     => get_woocommerce_currency(),
            'content_ids'  => implode( ',', array_slice( $ids, 0, 25 ) ),
            'content_type' => 'product',
            'num_items'    => (int) WC()->cart->get_cart_contents_count(),
            'contents'     => array_slice( $contents, 0, 25 ),
        );
    }
}

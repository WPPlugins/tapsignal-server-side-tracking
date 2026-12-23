<?php
/** Durable order notifications to our API; ad-platform delivery happens there. */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Delivery {
    const GROUP = 'the-social-tap';
    const PURCHASE_STATE = '_thesocialtap_purchase_delivery';
    const REFUND_STATE = '_thesocialtap_refund_delivery';
    const WEBSITE_ID = '_thesocialtap_delivery_website_id';
    const PURCHASE_HOOK = 'thesocialtap_deliver_purchase';
    const REFUND_HOOK = 'thesocialtap_deliver_refund';
    const CANCELLATION_STATE = '_thesocialtap_cancellation_delivery';
    const CANCELLATION_HOOK = 'thesocialtap_deliver_cancellation';

    /**
     * How often a refund waits for its purchase before it stops. A refund can
     * only be reported after the purchase it reverses; when that purchase is
     * never accepted the refund used to retry every six hours forever. Twelve
     * attempts is roughly two days of backoff.
     */
    const MAX_REFUND_WAIT_ATTEMPTS = 12;

    /** Page size when reading pending Action Scheduler actions. */
    const PENDING_PAGE = 200;

    /**
     * Orders queued in this request, to try once more at its end.
     *
     * Action Scheduler and WP-Cron only run when a request reaches PHP. On a
     * shop whose pages come from a full-page cache that can be hours: on
     * 11 December 2026 two paid orders of a live shop arrived 4.5 hours late,
     * together, in one batch. The queued task stays as the safety net and
     * owns every retry; this is one attempt at the end of the request that
     * queued the order (usually the payment provider's own callback).
     */
    private static $deliver_at_shutdown = array();

    /** Seconds the attempt at shutdown waits for the service; the queue retries anything slower. */
    const IMMEDIATE_TIMEOUT = 3;
    /** Seconds a queued delivery waits for the service. */
    const QUEUED_TIMEOUT = 5;

    public static function init() {
        add_action( 'thesocialtap_deliver_purchase', array( __CLASS__, 'deliver_purchase' ), 10, 2 );
        add_action( 'thesocialtap_deliver_refund', array( __CLASS__, 'deliver_refund' ), 10, 3 );
        add_action( self::CANCELLATION_HOOK, array( __CLASS__, 'deliver_cancellation' ), 10, 2 );
        add_action( 'thesocialtap_reconcile_orders', array( __CLASS__, 'reconcile' ) );
        add_action( 'init', array( __CLASS__, 'schedule_reconciliation' ) );
    }

    public static function schedule_reconciliation() {
        if ( get_option( 'thesocialtap_website_id', '' ) && ! get_option( 'thesocialtap_delivery_started_at', '' ) ) {
            // A site connected without a start date must not upload its
            // previous 30 days of paid orders. This is the earliest safe
            // reconciliation bound.
            update_option( 'thesocialtap_delivery_started_at', time() );
        }
        if ( ! wp_next_scheduled( 'thesocialtap_reconcile_orders' ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'thesocialtap_reconcile_orders' );
        }
    }

    /** When the next queued order report runs, as a Unix timestamp, or null. */
    public static function next_pending_at() {
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return null;
        }
        $actions = as_get_scheduled_actions( array(
            'group' => self::GROUP,
            'status' => 'pending',
            'per_page' => 1,
            'orderby' => 'date',
            'order' => 'ASC',
        ), 'OBJECT' );
        $action = reset( $actions );
        if ( ! $action || ! method_exists( $action, 'get_schedule' ) ) {
            return null;
        }
        $date = $action->get_schedule()->get_date();
        return $date ? (int) $date->getTimestamp() : null;
    }

    /** Queue a background task in this plugin's group. Also used by code rules. */
    public static function schedule( $hook, $args, $delay = 0 ) {
        if ( 0 === $delay && function_exists( 'as_enqueue_async_action' ) ) {
            return as_enqueue_async_action( $hook, $args, self::GROUP );
        }
        if ( function_exists( 'as_schedule_single_action' ) ) {
            return as_schedule_single_action( time() + max( 60, $delay ), $hook, $args, self::GROUP );
        }
        return wp_schedule_single_event( time() + max( 60, $delay ), $hook, $args );
    }

    public static function queue_purchase( $order ) {
        if ( $order->get_meta( TheSocialTap_Orders::META_SENT ) || $order->get_meta( self::PURCHASE_STATE ) ) {
            return;
        }
        TheSocialTap_Orders::pin_conversion_value( $order );
        $order->update_meta_data( self::WEBSITE_ID, (string) get_option( 'thesocialtap_website_id', '' ) );
        $order->update_meta_data( self::PURCHASE_STATE, 'queued' );
        $order->save();
        if ( ! self::schedule( 'thesocialtap_deliver_purchase', array( (int) $order->get_id(), 0 ) ) ) {
            $order->update_meta_data( self::PURCHASE_STATE, 'needs_attention' );
            $order->save();
        }
        self::deliver_at_shutdown( (int) $order->get_id() );
    }

    private static function deliver_at_shutdown( $order_id ) {
        if ( empty( self::$deliver_at_shutdown ) ) {
            add_action( 'shutdown', array( __CLASS__, 'deliver_queued_purchases_now' ), 20 );
        }
        self::$deliver_at_shutdown[ $order_id ] = true;
    }

    /**
     * Runs on shutdown of the request that queued the orders. The response
     * goes out first: that request is usually the payment provider's callback
     * or the buyer's thank-you page, and neither should wait for our service.
     */
    public static function deliver_queued_purchases_now() {
        $order_ids = array_keys( self::$deliver_at_shutdown );
        self::$deliver_at_shutdown = array();
        if ( empty( $order_ids ) ) {
            return;
        }
        TheSocialTap_Response::release();
        foreach ( $order_ids as $order_id ) {
            self::deliver_purchase_now( $order_id );
        }
    }

    /**
     * One attempt to report a queued purchase right away. Any failure is left
     * to the queued task, which retries with backoff; a second report of the
     * same order is harmless, the service keys a WooCommerce purchase on its
     * order id.
     */
    public static function deliver_purchase_now( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! TheSocialTap_Orders::eligible_purchase( $order ) || $order->get_meta( TheSocialTap_Orders::META_SENT ) ) {
            return;
        }
        if ( ! self::same_project( $order ) || ! get_option( 'thesocialtap_webhook_key', '' ) ) {
            return;
        }
        if ( 200 !== self::post( TheSocialTap_Orders::purchase_payload( $order ), self::IMMEDIATE_TIMEOUT ) ) {
            return;
        }
        $order->update_meta_data( TheSocialTap_Orders::META_SENT, current_time( 'mysql' ) );
        $order->update_meta_data( self::PURCHASE_STATE, 'received' );
        $order->save();
        update_option( 'thesocialtap_last_order_ack_at', current_time( 'mysql' ), false );
    }

    public static function queue_refund( $order, $refund ) {
        if ( $refund->get_meta( TheSocialTap_Orders::META_REFUND_SENT ) || $refund->get_meta( self::REFUND_STATE ) ) {
            return;
        }
        $refund->update_meta_data( self::REFUND_STATE, 'queued' );
        $refund->save();
        if ( ! self::schedule( 'thesocialtap_deliver_refund', array( (int) $order->get_id(), (int) $refund->get_id(), 0 ) ) ) {
            $refund->update_meta_data( self::REFUND_STATE, 'needs_attention' );
            $refund->save();
        }
    }

    public static function queue_cancellation( $order ) {
        if ( $order->get_meta( TheSocialTap_Cancellations::META_SENT ) || $order->get_meta( self::CANCELLATION_STATE ) ) {
            return;
        }
        TheSocialTap_Cancellations::remember_cancelled_at( $order );
        $order->update_meta_data( self::CANCELLATION_STATE, 'queued' );
        $order->save();
        if ( ! self::schedule( self::CANCELLATION_HOOK, array( (int) $order->get_id(), 0 ) ) ) {
            $order->update_meta_data( self::CANCELLATION_STATE, 'needs_attention' );
            $order->save();
        }
    }

    /**
     * Send one event through the signed WordPress door. Returns 200 when the
     * service accepted it, the HTTP status otherwise, 0 for no answer. Also
     * used by code rules, so the webhook key never travels in a URL.
     */
    public static function post( $event, $timeout = self::QUEUED_TIMEOUT ) {
        $key = (string) get_option( 'thesocialtap_webhook_key', '' );
        $website_id = (string) get_option( 'thesocialtap_website_id', '' );
        if ( '' === $key || '' === $website_id ) {
            return 0;
        }
        // The JSON field names are fixed by The Social Tap service.
        $body = wp_json_encode( array( 'websiteId' => $website_id, 'sentAt' => time(), 'event' => $event ) );
        if ( ! is_string( $body ) ) {
            return 0;
        }
        $response = wp_remote_post( THESOCIALTAP_API_URL . '/collect/hook/wordpress', array(
            'timeout' => (int) $timeout,
            'blocking' => true,
            'redirection' => 0,
            'headers' => array(
                'Content-Type' => 'application/json',
                // Header name fixed by The Social Tap service, which verifies it.
                'X-TST-Signature' => hash_hmac( 'sha256', $body, $key ),
            ),
            'body' => $body,
        ) );
        if ( is_wp_error( $response ) ) {
            return 0;
        }
        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 !== $status ) {
            return $status;
        }
        $result = json_decode( wp_remote_retrieve_body( $response ), true );
        return is_array( $result ) && ! empty( $result['success'] ) ? 200 : 0;
    }

    /**
     * How often a report is retried before it is given up. The waits grow to
     * six hours, so this is about 30 days: the same period the daily check
     * looks back.
     */
    const MAX_RETRIES = 130;

    /**
     * How long after it happened a report is still retried. The attempt count
     * alone did not hold that promise: the daily check queues an unsent order
     * again from attempt 0, so an order could be retried for up to 60 days.
     */
    const MAX_RETRY_AGE_DAYS = 30;

    /**
     * @param int $happened_at When what is reported happened (paid, refunded,
     *                         cancelled), as Unix seconds; 0 when unknown.
     */
    private static function retry( $object, $meta_key, $hook, $args, $attempt, $status, $happened_at = 0 ) {
        if ( $status >= 400 && $status < 500 && 429 !== $status ) {
            $object->update_meta_data( $meta_key, 'needs_attention' );
            $object->save();
            return;
        }
        // Not forever: a report that could not be delivered for about 30 days
        // is given up, so a buyer's details are not sent again every six
        // hours for as long as the site exists.
        $next = (int) $attempt + 1;
        if ( $next > self::MAX_RETRIES || self::too_old( $happened_at ) ) {
            $object->update_meta_data( $meta_key, 'needs_attention' );
            $object->save();
            return;
        }
        $object->update_meta_data( $meta_key, 'retrying' );
        $object->save();
        $delay = min( 300 * ( 2 ** min( $next, 12 ) ), 21600 );
        if ( ! self::schedule( $hook, array_merge( $args, array( $next ) ), $delay ) ) {
            // A failed scheduler leaves no future task. Do not claim that an
            // automatic retry exists when the order needs an operator's help.
            $object->update_meta_data( $meta_key, 'needs_attention' );
            $object->save();
        }
    }

    /** Whether what is reported happened longer ago than a report is still sent; never for an unknown moment. */
    private static function too_old( $happened_at ) {
        $happened_at = (int) $happened_at;
        return $happened_at > 0 && time() - $happened_at > self::MAX_RETRY_AGE_DAYS * DAY_IN_SECONDS;
    }

    /**
     * Give a report up before it is posted when it is too old. The age is
     * checked here, at the start of an attempt, and not only when the next
     * one is planned: a task planned on day 29 can run on day 31, and the
     * scheduler can be days late.
     *
     * @return bool Whether the report was given up.
     */
    private static function gave_up_for_age( $object, $meta_key, $happened_at ) {
        if ( ! self::too_old( $happened_at ) ) {
            return false;
        }
        $object->update_meta_data( $meta_key, 'needs_attention' );
        $object->save();
        return true;
    }

    public static function deliver_purchase( $order_id, $attempt = 0 ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! TheSocialTap_Orders::eligible_purchase( $order ) || $order->get_meta( TheSocialTap_Orders::META_SENT ) ) {
            return;
        }
        if ( ! self::same_project( $order ) ) {
            $order->update_meta_data( self::PURCHASE_STATE, 'paused' );
            $order->save();
            return;
        }
        if ( ! get_option( 'thesocialtap_webhook_key', '' ) ) {
            $order->update_meta_data( self::PURCHASE_STATE, 'paused' );
            $order->save();
            return;
        }
        if ( self::gave_up_for_age( $order, self::PURCHASE_STATE, TheSocialTap_Orders::paid_at( $order ) ) ) {
            return;
        }
        if ( TheSocialTap_Orders::pin_conversion_value( $order ) ) {
            $order->save();
        }
        $status = self::post( TheSocialTap_Orders::purchase_payload( $order ) );
        if ( 200 === $status ) {
            $order->update_meta_data( TheSocialTap_Orders::META_SENT, current_time( 'mysql' ) );
            $order->update_meta_data( self::PURCHASE_STATE, 'received' );
            $order->save();
            update_option( 'thesocialtap_last_order_ack_at', current_time( 'mysql' ), false );
            return;
        }
        self::retry( $order, self::PURCHASE_STATE, 'thesocialtap_deliver_purchase', array( (int) $order_id ), (int) $attempt, $status, TheSocialTap_Orders::paid_at( $order ) );
    }

    public static function deliver_refund( $order_id, $refund_id, $attempt = 0 ) {
        $order = wc_get_order( $order_id );
        $refund = wc_get_order( $refund_id );
        if ( ! $order || ! $refund
            || $refund->get_meta( TheSocialTap_Orders::META_REFUND_SENT ) ) {
            return;
        }
        // A task queued before the buyer's role was excluded stops here.
        if ( TheSocialTap_Exclusion::order_is_excluded( $order ) ) {
            return;
        }
        if ( ! self::same_project( $order ) ) {
            $refund->update_meta_data( self::REFUND_STATE, 'paused' );
            $refund->save();
            return;
        }
        if ( self::gave_up_for_age( $refund, self::REFUND_STATE, self::created_at( $refund ) ) ) {
            return;
        }
        if ( ! $order->get_meta( TheSocialTap_Orders::META_SENT ) ) {
            if ( (int) $attempt >= self::MAX_REFUND_WAIT_ATTEMPTS ) {
                // The purchase never got through, so this refund cannot either.
                // Stop and say so; the reconciliation queues it again once the
                // purchase is accepted.
                $refund->update_meta_data( self::REFUND_STATE, 'needs_attention' );
                $refund->save();
                return;
            }
            self::retry( $refund, self::REFUND_STATE, 'thesocialtap_deliver_refund', array( (int) $order_id, (int) $refund_id ), (int) $attempt, 0, self::created_at( $refund ) );
            return;
        }
        $status = self::post( TheSocialTap_Orders::refund_payload( $order, $refund ) );
        if ( 200 === $status ) {
            $refund->update_meta_data( TheSocialTap_Orders::META_REFUND_SENT, current_time( 'mysql' ) );
            $refund->update_meta_data( self::REFUND_STATE, 'received' );
            $refund->save();
            update_option( 'thesocialtap_last_order_ack_at', current_time( 'mysql' ), false );
            return;
        }
        self::retry( $refund, self::REFUND_STATE, 'thesocialtap_deliver_refund', array( (int) $order_id, (int) $refund_id ), (int) $attempt, $status, self::created_at( $refund ) );
    }

    /** The cancellation of a paid order, after its purchase, like a refund. */
    public static function deliver_cancellation( $order_id, $attempt = 0 ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! TheSocialTap_Cancellations::reverses_a_purchase( $order ) ) {
            return;
        }
        if ( ! self::same_project( $order ) ) {
            $order->update_meta_data( self::CANCELLATION_STATE, 'paused' );
            $order->save();
            return;
        }
        if ( self::gave_up_for_age( $order, self::CANCELLATION_STATE, (int) $order->get_meta( TheSocialTap_Cancellations::META_CANCELLED_AT ) ) ) {
            return;
        }
        if ( ! $order->get_meta( TheSocialTap_Orders::META_SENT ) ) {
            if ( (int) $attempt >= self::MAX_REFUND_WAIT_ATTEMPTS ) {
                $order->update_meta_data( self::CANCELLATION_STATE, 'needs_attention' );
                $order->save();
                return;
            }
            self::retry( $order, self::CANCELLATION_STATE, self::CANCELLATION_HOOK, array( (int) $order_id ), (int) $attempt, 0, (int) $order->get_meta( TheSocialTap_Cancellations::META_CANCELLED_AT ) );
            return;
        }
        if ( TheSocialTap_Cancellations::remember_cancelled_at( $order ) ) {
            $order->save();
        }
        $status = self::post( TheSocialTap_Cancellations::payload( $order ) );
        if ( 200 === $status ) {
            $order->update_meta_data( TheSocialTap_Cancellations::META_SENT, current_time( 'mysql' ) );
            $order->update_meta_data( self::CANCELLATION_STATE, 'received' );
            $order->save();
            update_option( 'thesocialtap_last_order_ack_at', current_time( 'mysql' ), false );
            return;
        }
        self::retry( $order, self::CANCELLATION_STATE, self::CANCELLATION_HOOK, array( (int) $order_id ), (int) $attempt, $status, (int) $order->get_meta( TheSocialTap_Cancellations::META_CANCELLED_AT ) );
    }

    public static function reconcile() {
        if ( ! get_option( 'thesocialtap_webhook_key', '' ) || ! function_exists( 'wc_get_orders' ) ) {
            return;
        }
        $started_at = (int) get_option( 'thesocialtap_delivery_started_at', 0 );
        if ( $started_at <= 0 ) {
            return;
        }
        $earliest = max( $started_at, time() - 30 * DAY_IN_SECONDS );
        // Tasks that already wait. Rescheduling those every day piled up
        // duplicate actions for the same order; only an order whose task got
        // lost (or never existed) is queued again.
        $pending = self::pending_task_keys();
        $page = 1;
        do {
            $result = wc_get_orders( array( 'limit' => 100, 'page' => $page++, 'paginate' => true,
                'type' => 'shop_order',
                'date_created' => '>' . $earliest,
                'status' => array_unique( array_merge( wc_get_is_paid_statuses(), array( 'refunded' ),
                    TheSocialTap_Cancellations::REVERSING_STATUSES ) ),
                'orderby' => 'date', 'order' => 'DESC' ) );
            foreach ( $result->orders as $order ) {
                // A store or extension may still return WC_Order_Refund rows
                // for a status query. A refund is handled through its parent
                // order below; it has no get_refunds() method of its own.
                if ( ! method_exists( $order, 'get_refunds' ) ) {
                    continue;
                }
                $pinned_site = (string) $order->get_meta( self::WEBSITE_ID );
                if ( $pinned_site && ! self::same_project( $order ) ) {
                    continue;
                }
                $order_id = (int) $order->get_id();
                if ( TheSocialTap_Orders::eligible_purchase( $order ) && ! $order->get_meta( TheSocialTap_Orders::META_SENT )
                    && ! isset( $pending[ self::task_key( self::PURCHASE_HOOK, array( $order_id ) ) ] ) ) {
                    if ( ! $pinned_site ) {
                        $order->update_meta_data( self::WEBSITE_ID, (string) get_option( 'thesocialtap_website_id', '' ) );
                        $order->save();
                    }
                    self::schedule( 'thesocialtap_deliver_purchase', array( $order_id, 0 ) );
                }
                if ( $order->get_meta( TheSocialTap_Orders::META_SENT )
                    && TheSocialTap_Cancellations::reverses_a_purchase( $order )
                    && ! isset( $pending[ self::task_key( self::CANCELLATION_HOOK, array( $order_id ) ) ] ) ) {
                    TheSocialTap_Cancellations::remember_cancelled_at( $order );
                    $order->update_meta_data( self::CANCELLATION_STATE, 'queued' );
                    $order->save();
                    self::schedule( self::CANCELLATION_HOOK, array( $order_id, 0 ) );
                }
                if ( $order->get_meta( TheSocialTap_Orders::META_SENT ) && ! TheSocialTap_Exclusion::order_is_excluded( $order ) ) {
                    foreach ( $order->get_refunds() as $refund ) {
                        $refund_id = (int) $refund->get_id();
                        if ( ! $refund->get_meta( TheSocialTap_Orders::META_REFUND_SENT )
                            && ! isset( $pending[ self::task_key( self::REFUND_HOOK, array( $order_id, $refund_id ) ) ] ) ) {
                            self::schedule( 'thesocialtap_deliver_refund', array( $order_id, $refund_id, 0 ) );
                        }
                    }
                }
            }
        } while ( $page <= $result->max_num_pages );
    }

    /**
     * One key per order task, whatever its attempt number: the attempt is the
     * last argument and changes on every retry, so exact-argument lookups
     * (as_has_scheduled_action, wp_next_scheduled) cannot find it.
     */
    private static function task_key( $hook, $args ) {
        $args = array_values( (array) $args );
        if ( self::PURCHASE_HOOK === $hook ) {
            return 'purchase:' . (int) ( isset( $args[0] ) ? $args[0] : 0 );
        }
        if ( self::CANCELLATION_HOOK === $hook ) {
            return 'cancellation:' . (int) ( isset( $args[0] ) ? $args[0] : 0 );
        }
        if ( self::REFUND_HOOK === $hook ) {
            return 'refund:' . (int) ( isset( $args[0] ) ? $args[0] : 0 ) . ':' . (int) ( isset( $args[1] ) ? $args[1] : 0 );
        }
        return '';
    }

    /** Keys of every order task that is already waiting to run. */
    private static function pending_task_keys() {
        $keys = array();
        if ( function_exists( 'as_get_scheduled_actions' ) ) {
            $offset = 0;
            do {
                $actions = as_get_scheduled_actions( array(
                    'group' => self::GROUP,
                    'status' => 'pending',
                    'per_page' => self::PENDING_PAGE,
                    'offset' => $offset,
                ), 'OBJECT' );
                foreach ( $actions as $action ) {
                    if ( method_exists( $action, 'get_hook' ) && method_exists( $action, 'get_args' ) ) {
                        $keys[ self::task_key( $action->get_hook(), $action->get_args() ) ] = true;
                    }
                }
                $offset += self::PENDING_PAGE;
            } while ( count( $actions ) === self::PENDING_PAGE );
        }
        $crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
        foreach ( (array) $crons as $hooks ) {
            foreach ( (array) $hooks as $hook => $events ) {
                foreach ( (array) $events as $event ) {
                    $keys[ self::task_key( $hook, isset( $event['args'] ) ? $event['args'] : array() ) ] = true;
                }
            }
        }
        unset( $keys[''] );
        return $keys;
    }

    /** When an order or refund was created, as Unix seconds, or 0. */
    private static function created_at( $object ) {
        if ( ! method_exists( $object, 'get_date_created' ) ) {
            return 0;
        }
        $date = $object->get_date_created();
        if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) ) {
            return (int) $date->getTimestamp();
        }
        return 0;
    }

    private static function same_project( $order ) {
        $pinned = (string) $order->get_meta( self::WEBSITE_ID );
        return '' !== $pinned && $pinned === (string) get_option( 'thesocialtap_website_id', '' );
    }
}

<?php
/**
 * Plugin Name:       TapSignal Server-Side Tracking for WooCommerce
 * Description:       Server-side conversion tracking for WordPress and WooCommerce. Connects your site to The Social Tap service: tracks website events and, with WooCommerce, paid orders from the server.
 * Version:           1.7.16
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            The Social Tap LLC
 * Author URI:        https://thesocialtap.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tapsignal-server-side-tracking
 * WC requires at least: 7.2
 * WC tested up to:   11.3
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'THESOCIALTAP_VERSION', '1.7.16' );
define( 'THESOCIALTAP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'THESOCIALTAP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'THESOCIALTAP_APP_URL' ) ) {
    define( 'THESOCIALTAP_APP_URL', 'https://thesocialtap.app' );
}
if ( ! defined( 'THESOCIALTAP_API_URL' ) ) {
    define( 'THESOCIALTAP_API_URL', 'https://api.thesocialtap.app' );
}

/**
 * Tell WooCommerce we are safe with High-Performance Order Storage.
 *
 * We only ever touch orders through the CRUD API, so we are compatible. But a
 * plugin that declares nothing is treated as incompatible, and WooCommerce then
 * refuses to let the merchant switch HPOS on at all. Silence is not neutral
 * here; it takes a feature away from their shop.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-exclusion.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-settings.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-connect.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-connect-exchange.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-connect-rest.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-script.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-referrer-policy.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-orders.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-order-value.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-cancellations.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-pixel-manager.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-tracking-plugins.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-consent-plugins.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-onboarding-card.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-ecommerce.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-status.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-response.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-delivery.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-lifecycle.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-code-rules.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-form-sources.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-banner-consent.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-gravity.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-form-outbox.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-gravity-card.php';
require_once THESOCIALTAP_PLUGIN_DIR . 'includes/class-thesocialtap-privacy.php';

// Initialize plugin components.
TheSocialTap_Settings::init();
TheSocialTap_Script::init();
TheSocialTap_Referrer_Policy::init();
TheSocialTap_Orders::init();
TheSocialTap_Cancellations::init();
TheSocialTap_Pixel_Manager::init();
TheSocialTap_Ecommerce::init();
TheSocialTap_Status::init();
TheSocialTap_Consent_Plugins::init();
TheSocialTap_Delivery::init();
TheSocialTap_Lifecycle::init( __FILE__ );
TheSocialTap_Code_Rules::init();
TheSocialTap_Form_Sources::init();
TheSocialTap_Gravity::init();
TheSocialTap_Form_Outbox::init();
TheSocialTap_Gravity_Card::init();
TheSocialTap_Privacy::init();
TheSocialTap_Connect_Rest::init();

/**
 * Exchange the browser's one-use code for the site's private order credential.
 * The credential is returned only to WordPress over a server-to-server request.
 *
 * The query args `tst_code` and `_tstnonce` are fixed by The Social Tap
 * service: the app appends `tst_code` to the return URL and checks that the
 * return URL carries `_tstnonce`.
 */
function thesocialtap_handle_connect_callback() {
    if ( ! isset( $_GET['tst_code'] ) || ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $error_url = admin_url( 'admin.php?page=the-social-tap&thesocialtap_connect_error=1' );
    $nonce = isset( $_GET['_tstnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_tstnonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, 'thesocialtap_connect' ) ) {
        // To the plugin's error notice, so the one-use code leaves the address
        // bar and the browser history instead of staying on the page.
        wp_safe_redirect( $error_url );
        exit;
    }
    $code = sanitize_text_field( wp_unslash( $_GET['tst_code'] ) );
    if ( ! preg_match( '/^[A-Za-z0-9_-]{32,64}$/', $code ) ) {
        wp_safe_redirect( $error_url );
        exit;
    }
    if ( true !== TheSocialTap_Connect_Exchange::exchange( $code ) ) {
        wp_safe_redirect( $error_url );
        exit;
    }
    wp_safe_redirect( admin_url( 'admin.php?page=the-social-tap&thesocialtap_connected=1' ) );
    exit;
}
add_action( 'admin_init', 'thesocialtap_handle_connect_callback' );

/**
 * Keep the script origin current, twice over.
 *
 * A customer switches first-party tracking on weeks after installing the
 * plugin, or it gets torn down when a plan lapses. Reading the origin once at
 * connect time would freeze that decision forever: correct on the day, quietly
 * wrong afterwards, and invisible because tracking keeps working from the
 * shared domain.
 *
 * Twice over on purpose. The hourly schedule is the one that matters, but WP-Cron
 * only runs when the site gets traffic, and a shop that is being set up has
 * none. So an administrator opening the settings screen also triggers a check.
 *
 * Hourly since 1.5.7, not daily: an own domain that went live switched the
 * shop over only up to a day later, while the dashboard said it had switched.
 * An existing daily event is replaced, or older installs would keep waiting.
 */
function thesocialtap_schedule_origin_refresh() {
    $hook = 'thesocialtap_refresh_script_origin';
    $current = wp_get_schedule( $hook );
    if ( false !== $current && 'hourly' !== $current ) {
        wp_clear_scheduled_hook( $hook );
    }
    if ( ! wp_next_scheduled( $hook ) ) {
        wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', $hook );
    }
}
add_action( 'init', 'thesocialtap_schedule_origin_refresh' );

function thesocialtap_refresh_origin_on_settings_page() {
    if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check, changes nothing
    if ( 'the-social-tap' !== $page ) {
        return;
    }
    TheSocialTap_Script::refresh_script_origin_if_stale();
    // A pending change is reported by the lifecycle handler later in this
    // request; reporting here as well would send the same report twice.
    if ( ! get_option( TheSocialTap_Lifecycle::STATUS_DIRTY_OPTION ) ) {
        TheSocialTap_Status::report_if_stale();
    }
}
add_action( 'admin_init', 'thesocialtap_refresh_origin_on_settings_page', 20 );

/** Recurring WP-Cron hooks. They are recreated on `init` when missing. */
function thesocialtap_recurring_cron_hooks() {
    return array(
        'thesocialtap_refresh_script_origin',
        'thesocialtap_report_status',
        'thesocialtap_reconcile_orders',
        TheSocialTap_Form_Outbox::SWEEP_HOOK,
    );
}

/** One-off delivery hooks, used when Action Scheduler is not available. */
function thesocialtap_delivery_cron_hooks() {
    return array(
        'thesocialtap_deliver_purchase',
        'thesocialtap_deliver_refund',
        'thesocialtap_deliver_cancellation',
        'thesocialtap_deliver_code_rule',
    );
}

/** Remove every queued background task this plugin owns. */
function thesocialtap_clear_scheduled_tasks() {
    // wp_unschedule_hook removes every event of a hook, whatever its args.
    foreach ( array_merge( thesocialtap_recurring_cron_hooks(), thesocialtap_delivery_cron_hooks() ) as $hook ) {
        wp_unschedule_hook( $hook );
    }
    if ( function_exists( 'as_unschedule_all_actions' ) ) {
        as_unschedule_all_actions( '', array(), TheSocialTap_Delivery::GROUP );
    }
}

/**
 * Remove this plugin's finished, failed and cancelled tasks from Action
 * Scheduler's own records.
 *
 * A conversion from the site's own code travels as the argument of its task
 * (an email address, a phone number, an IP address), and Action Scheduler
 * keeps a finished task for a month. Only possible while Action Scheduler is
 * loaded; without it those records belong to a plugin that is gone, and it
 * removes them itself when it runs again.
 */
/** Rounds of 100 records: two million records, far past what a month of a busy shop leaves behind. */
function thesocialtap_task_cleanup_rounds() {
    return 20000;
}

function thesocialtap_delete_task_records() {
    if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) ) {
        return;
    }
    $store = ActionScheduler::store();
    // Bounded, and a record that cannot be deleted (it vanished in between, or
    // the store refuses) never stops the rest or the caller: this runs inside
    // a deactivation and an uninstall, where a fatal would leave both half done.
    $rounds = 0;
    do {
        $ids = (array) as_get_scheduled_actions( array( 'group' => TheSocialTap_Delivery::GROUP, 'status' => '', 'per_page' => 100 ), 'ids' );
        $deleted = 0;
        foreach ( $ids as $id ) {
            try {
                $store->delete_action( $id );
                $deleted++;
            } catch ( \Throwable $error ) {
                continue;
            }
        }
        $rounds++;
    } while ( $deleted > 0 && $rounds < thesocialtap_task_cleanup_rounds() );
}

/**
 * Stop background work while the plugin is inactive.
 *
 * Nothing is lost: the recurring events are scheduled again on `init` after
 * reactivation, and the daily reconciliation queues every paid order from the
 * last 30 days that was not reported yet.
 */
function thesocialtap_deactivate( $network_wide = false ) {
    if ( $network_wide && is_multisite() ) {
        foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
            switch_to_blog( (int) $site_id );
            thesocialtap_deactivate_site();
            restore_current_blog();
        }
        return;
    }
    thesocialtap_deactivate_site();
}

/** What deactivation does on one site. */
function thesocialtap_deactivate_site() {
    thesocialtap_clear_scheduled_tasks();
    // Form entries that come in while the plugin is inactive are not picked
    // up when it is activated again. The moment is moved now, for the entries
    // that were waiting, and once more when the plugin runs again
    // (thesocialtap_resume_after_inactivity), for the ones that come in
    // between: this marker is what tells the plugin it was away.
    TheSocialTap_Form_Sources::restart_from_now();
    update_option( 'thesocialtap_inactive_since', time(), false );
    // The hourly sweep that removes a visitor's cookies and page address from
    // a waiting form entry stops with the plugin, so they go now.
    thesocialtap_delete_form_entry_meta( array(
        TheSocialTap_Gravity::META_CONTEXT,
        TheSocialTap_Gravity::LEGACY_META_KEYS[ TheSocialTap_Gravity::META_CONTEXT ],
    ) );
    // A cancelled task still holds its arguments in Action Scheduler's
    // records, and a conversion from the site's own code travels as one.
    thesocialtap_delete_task_records();
}

/**
 * The first load after a deactivation: everything that came in while the
 * plugin was away stays out. On `init`, not on the activation hook, which
 * does not run per site when a plugin is activated for a whole network.
 */
function thesocialtap_resume_after_inactivity() {
    if ( false === get_option( 'thesocialtap_inactive_since', false ) ) {
        return;
    }
    TheSocialTap_Form_Sources::restart_from_now();
    delete_option( 'thesocialtap_inactive_since' );
}
add_action( 'init', 'thesocialtap_resume_after_inactivity', 4 );
register_deactivation_hook( __FILE__, 'thesocialtap_deactivate' );

/** Every meta key this plugin writes on WooCommerce orders and refunds. */
function thesocialtap_order_meta_keys() {
    return array(
        TheSocialTap_Orders::META_SENT,
        TheSocialTap_Orders::META_REFUND_SENT,
        TheSocialTap_Orders::META_IDENTITY,
        TheSocialTap_Orders::META_CONSENT,
        TheSocialTap_Orders::META_CONSENT_AT,
        TheSocialTap_Orders::META_CONVERSION_VALUE,
        TheSocialTap_Orders::META_CONVERSION_GROSS,
        TheSocialTap_Orders::META_CONVERSION_BASIS,
        TheSocialTap_Delivery::PURCHASE_STATE,
        TheSocialTap_Delivery::REFUND_STATE,
        TheSocialTap_Delivery::CANCELLATION_STATE,
        TheSocialTap_Delivery::WEBSITE_ID,
        TheSocialTap_Cancellations::META_SENT,
        TheSocialTap_Cancellations::META_CANCELLED_AT,
        TheSocialTap_Exclusion::META_PLACED_BY_EXCLUDED,
    );
}

/**
 * The names versions before 1.4.0 used. They were renamed without a
 * migration, so a shop that ran one of those versions can still hold them:
 * the old order meta (cookies, IP address and user agent among them) and the
 * old settings. Nothing reads them any more; they are only here to be removed.
 */
function thesocialtap_legacy_order_meta_keys() {
    return array(
        '_tst_identity',
        '_tst_consent_snapshot',
        '_tst_conversion_value',
        '_tst_conversion_gross_total',
        '_tst_conversion_basis',
        '_tst_delivery_website_id',
        '_tst_purchase_delivery',
        '_tst_purchase_sent',
        '_tst_refund_delivery',
        '_tst_refund_sent',
    );
}

function thesocialtap_legacy_option_names() {
    return array(
        'tst_website_id',
        'tst_website_name',
        'tst_webhook_key',
        'tst_delivery_started_at',
        'tst_excluded_roles',
        'tst_identify_logged_in',
        'tst_last_order_ack_at',
        'tst_meta_browser_source',
        'tst_meta_browser_source_effective',
        'tst_browser_source',
        'tst_order_total',
        'tst_script_origin',
        'tst_script_origin_checked',
        'tst_status_dirty',
        'tst_status_last_sent',
        'tst_status_last_version',
        'tst_activation_redirect',
        'tst_settings',
    );
}

function thesocialtap_legacy_cron_hooks() {
    return array( 'tst_deliver_purchase', 'tst_deliver_refund', 'tst_reconcile_orders', 'tst_refresh_script_origin', 'tst_report_status' );
}

/**
 * Remove this plugin's order meta from both WooCommerce order stores.
 *
 * Direct deletes by meta key, because WooCommerce may already be inactive
 * when the plugin is uninstalled, so its order API cannot be relied on. The
 * legacy store is post meta; High-Performance Order Storage keeps its own
 * meta table, which only exists when WooCommerce created it.
 */
function thesocialtap_delete_order_meta() {
    global $wpdb;
    $keys = array_merge( thesocialtap_order_meta_keys(), thesocialtap_legacy_order_meta_keys() );
    foreach ( $keys as $key ) {
        delete_metadata( 'post', 0, $key, '', true );
    }

    $table = $wpdb->prefix . 'wc_orders_meta';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time existence check during uninstall
    $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    if ( $found !== $table ) {
        return;
    }
    foreach ( $keys as $key ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time cleanup during uninstall
        $wpdb->delete( $table, array( 'meta_key' => $key ), array( '%s' ) );
    }
}

/** Every meta key this plugin writes, or wrote under an older name, on Gravity Forms entries. */
function thesocialtap_form_entry_meta_keys() {
    return array_merge(
        array_keys( TheSocialTap_Gravity::LEGACY_META_KEYS ),
        array_values( TheSocialTap_Gravity::LEGACY_META_KEYS ),
        array( TheSocialTap_Gravity::META_CONSENT )
    );
}

/** The Gravity Forms entry meta table, or an empty string when Gravity Forms never created it. */
function thesocialtap_form_entry_meta_table() {
    global $wpdb;
    $table = $wpdb->prefix . 'gf_entry_meta';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an existence check, run only on update, deactivation and uninstall
    $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    if ( $found !== $table ) {
        return '';
    }
    return $table;
}

/** The data layout this version expects. Raised when stored names or their storage change. */
define( 'THESOCIALTAP_DATA_VERSION', 4 );

/**
 * Options only the admin screens, the background tasks and the status report
 * read. Since 1.7.15 they are stored without autoload, so they are not loaded
 * on every public page; the update below changes rows written before that.
 * The script origin and the effective Meta browser source stay autoloaded:
 * the front end reads them.
 */
function thesocialtap_admin_only_options() {
    return array(
        'thesocialtap_connection',
        'thesocialtap_website_name',
        'thesocialtap_onboarding_complete',
        'thesocialtap_status_last_sent',
        'thesocialtap_status_last_version',
        'thesocialtap_status_last_order_total',
        'thesocialtap_last_order_ack_at',
        'thesocialtap_script_origin_checked',
        'thesocialtap_browser_consent_default',
        'thesocialtap_consent_banner',
    );
}

/**
 * Bring stored data up to this version's layout, once per data version.
 *
 * Give the entry meta of 1.6.0 and earlier its current names, once.
 *
 * Those four keys started with `tst_`, which is too short a prefix for a
 * name stored in another plugin's table. A direct update by meta key: the
 * rows are found by their old name, which Gravity's own API cannot query for.
 */
function thesocialtap_migrate_data() {
    if ( (int) get_option( 'thesocialtap_data_version', 1 ) >= THESOCIALTAP_DATA_VERSION ) {
        return;
    }
    global $wpdb;
    $table = thesocialtap_form_entry_meta_table();
    if ( '' !== $table ) {
        foreach ( TheSocialTap_Gravity::LEGACY_META_KEYS as $current => $legacy ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time rename on update
            $wpdb->update( $table, array( 'meta_key' => $current ), array( 'meta_key' => $legacy ), array( '%s' ), array( '%s' ) );
        }
    }
    // Versions before 1.7.1 did not know from which moment form entries are
    // taken. Without it an entry from a period in which the feature was off
    // could still be picked up, so the moment starts at this update.
    if ( 0 === (int) get_option( TheSocialTap_Form_Sources::FROM_OPTION, 0 ) ) {
        TheSocialTap_Form_Sources::restart_from_now();
    }
    // Since WordPress 6.4. On an older WordPress an existing row keeps its
    // autoload until its value changes, which update_option then applies.
    if ( function_exists( 'wp_set_option_autoload_values' ) ) {
        wp_set_option_autoload_values( array_fill_keys( thesocialtap_admin_only_options(), false ) );
    }
    update_option( 'thesocialtap_data_version', THESOCIALTAP_DATA_VERSION, true );
}
add_action( 'init', 'thesocialtap_migrate_data', 5 );

/**
 * Remove this plugin's meta from Gravity Forms entries.
 *
 * A direct delete by meta key, like the order meta above: Gravity Forms may
 * already be inactive when this plugin is uninstalled. Its entry meta table
 * only exists when Gravity Forms created it.
 */
function thesocialtap_delete_form_entry_meta( $keys = null ) {
    global $wpdb;
    $table = thesocialtap_form_entry_meta_table();
    if ( '' === $table ) {
        return;
    }
    if ( ! is_array( $keys ) ) {
        $keys = thesocialtap_form_entry_meta_keys();
    }
    foreach ( $keys as $key ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- cleanup on deactivation and uninstall
        $wpdb->delete( $table, array( 'meta_key' => $key ), array( '%s' ) );
    }
}

/**
 * Remove every option, every order and form entry meta key and every
 * scheduled task on plugin uninstall, on each site of a network.
 */
function thesocialtap_uninstall() {
    if ( ! is_multisite() ) {
        thesocialtap_uninstall_site();
        return;
    }
    foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
        switch_to_blog( (int) $site_id );
        thesocialtap_uninstall_site();
        restore_current_blog();
    }
}

/** Everything this plugin keeps on one site. */
function thesocialtap_uninstall_site() {
    $options = array(
        'thesocialtap_website_id',
        'thesocialtap_website_name',
        'thesocialtap_connection',
        'thesocialtap_previous_connection',
        'thesocialtap_webhook_key',
        'thesocialtap_script_origin',
        'thesocialtap_script_origin_checked',
        'thesocialtap_status_last_sent',
        'thesocialtap_status_last_version',
        'thesocialtap_status_last_order_total',
        'thesocialtap_status_dirty',
        'thesocialtap_status_version_attempted',
        'thesocialtap_last_order_ack_at',
        'thesocialtap_meta_browser_source',
        'thesocialtap_meta_browser_source_effective',
        'thesocialtap_delivery_started_at',
        'thesocialtap_excluded_roles',
        'thesocialtap_order_total',
        'thesocialtap_onboarding_complete',
        'thesocialtap_browser_consent_default',
        'thesocialtap_consent_banner',
        'thesocialtap_code_rule_attention',
        'thesocialtap_data_version',
        TheSocialTap_Form_Sources::OPTION,
        TheSocialTap_Form_Sources::LOCAL_OPTION,
        TheSocialTap_Form_Outbox::PAUSE_OPTION,
        TheSocialTap_Form_Outbox::PAUSE_REASON_OPTION,
        TheSocialTap_Form_Outbox::HIGH_WATER_OPTION,
        TheSocialTap_Form_Sources::FROM_OPTION,
        'thesocialtap_inactive_since',
        TheSocialTap_Form_Outbox::LOCK_OPTION,
        TheSocialTap_Form_Outbox::LAST_SENT_OPTION,
        TheSocialTap_Form_Outbox::EXPIRED_COUNT_OPTION,
    );
    foreach ( $options as $option ) {
        delete_option( $option );
    }
    foreach ( thesocialtap_legacy_option_names() as $option ) {
        delete_option( $option );
    }
    foreach ( thesocialtap_legacy_cron_hooks() as $hook ) {
        wp_unschedule_hook( $hook );
    }
    delete_transient( TheSocialTap_Form_Outbox::ADMIN_SWEEP_TRANSIENT );
    thesocialtap_delete_order_meta();
    thesocialtap_delete_form_entry_meta();
    thesocialtap_clear_scheduled_tasks();
    thesocialtap_delete_task_records();
    thesocialtap_delete_task_group();
}

/**
 * The plugin's empty group row in Action Scheduler's own table: the records
 * are gone by now, and the row would be the last trace of the plugin.
 */
function thesocialtap_delete_task_group() {
    global $wpdb;
    $table = $wpdb->prefix . 'actionscheduler_groups';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time existence check during uninstall
    $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    if ( $found !== $table ) {
        return;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup during uninstall
    $wpdb->delete( $table, array( 'slug' => TheSocialTap_Delivery::GROUP ), array( '%s' ) );
}
// No register_uninstall_hook: uninstall.php runs the cleanup, also on a network
// where the plugin was only active on sub-sites, and a registered hook would
// write itself back into WordPress' list while the plugin is being deleted.

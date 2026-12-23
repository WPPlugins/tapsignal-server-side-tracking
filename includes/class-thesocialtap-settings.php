<?php
/**
 * Admin screen for the TapSignal plugin, the WordPress connector of The Social Tap service: connection, a link to the app, and
 * the few settings only WordPress can answer.
 *
 * Platform configuration deliberately stays in The Social Tap app: two screens
 * that configure the same thing produce two truths and a customer who does not
 * know which one counts.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Settings {

    /** The admin page slug. The Social Tap service checks it in the connect return URL. */
    const PAGE_SLUG = 'the-social-tap';

    const SETTINGS_GROUP = 'thesocialtap_settings';

    /** The hook suffix of our admin page, set when the menu is registered. */
    private static $page_hook = '';

    /**
     * Initialize settings hooks.
     */
    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
        add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
        add_action( 'admin_init', array( __CLASS__, 'handle_disconnect' ), 5 );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
    }

    /** Keep one predictable menu location on every WordPress site. */
    public static function add_settings_page() {
        $hook = add_menu_page(
            __( 'TapSignal Server-Side Tracking', 'tapsignal-server-side-tracking' ),
            __( 'TapSignal', 'tapsignal-server-side-tracking' ),
            'manage_options',
            self::PAGE_SLUG,
            array( __CLASS__, 'render_settings_page' ),
            'dashicons-chart-area',
            80
        );
        self::$page_hook = is_string( $hook ) ? $hook : '';
    }

    /** Load the screen's own script and styles on this screen only. */
    public static function enqueue_assets( $hook_suffix ) {
        if ( '' === self::$page_hook || $hook_suffix !== self::$page_hook ) {
            return;
        }
        wp_enqueue_style( 'thesocialtap-admin', THESOCIALTAP_PLUGIN_URL . 'assets/admin.css',
            array(), THESOCIALTAP_VERSION );
        wp_enqueue_script( 'thesocialtap-admin', THESOCIALTAP_PLUGIN_URL . 'assets/admin.js',
            array(), THESOCIALTAP_VERSION, true );
    }

    /**
     * Register the settings.
     *
     * One group, and the form always posts every field in it (as a hidden
     * field when the control does not apply), so saving never resets a
     * setting that was not on screen.
     */
    public static function register_settings() {
        register_setting( self::SETTINGS_GROUP, 'thesocialtap_meta_browser_source', array(
            'type' => 'string',
            'sanitize_callback' => array( __CLASS__, 'sanitize_meta_browser_source' ),
            'default' => 'tst',
        ) );

        /*
         * Roles whose own people are not measured.
         *
         * A merchant views their own shop all day: every product page they open
         * is a product view in their report and every test order a conversion
         * a platform starts bidding on.
         *
         * Empty by default. Someone who silently sees fewer events after an
         * update goes looking for an outage that does not exist; this is a
         * choice the merchant makes.
         */
        register_setting( self::SETTINGS_GROUP, 'thesocialtap_excluded_roles', array(
            'type'              => 'array',
            'sanitize_callback' => array( __CLASS__, 'sanitize_roles' ),
            'default'           => array(),
        ) );

        /*
         * Which order total is the conversion value.
         *
         * The full amount is what the customer paid, and that is the default.
         * An advertiser who steers on margin wants tax and shipping left out.
         */
        register_setting( self::SETTINGS_GROUP, 'thesocialtap_order_total', array(
            'type'              => 'string',
            'sanitize_callback' => array( __CLASS__, 'sanitize_order_total' ),
            'default'           => 'total',
        ) );
    }

    /** The allowed choices for the order total, with their explanation. */
    public static function order_total_choices() {
        return array(
            'total'             => __( 'Everything the customer paid (including tax and shipping)', 'tapsignal-server-side-tracking' ),
            'excl_shipping'     => __( 'Without shipping', 'tapsignal-server-side-tracking' ),
            'excl_tax'          => __( 'Without tax', 'tapsignal-server-side-tracking' ),
            'excl_tax_shipping' => __( 'Without tax and without shipping', 'tapsignal-server-side-tracking' ),
        );
    }

    /** Only roles that really exist on this WordPress site. */
    public static function sanitize_roles( $value ) {
        if ( ! is_array( $value ) ) {
            return array();
        }
        $known = array_keys( wp_roles()->get_names() );
        return array_values( array_intersect( array_map( 'sanitize_key', $value ), $known ) );
    }

    /** A choice from the list, or the default. Never anything else. */
    public static function sanitize_order_total( $value ) {
        $choices = array_keys( self::order_total_choices() );
        if ( in_array( $value, $choices, true ) ) {
            return $value;
        }
        return 'total';
    }

    /** The values `tst` and `pmw` are fixed by The Social Tap service. */
    public static function sanitize_meta_browser_source( $value ) {
        if ( 'pmw' === $value ) {
            return 'pmw';
        }
        return 'tst';
    }

    /** A read-only `1` flag in the admin URL, set by our own redirects. */
    private static function query_flag( $name ) {
        if ( ! isset( $_GET[ $name ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, changes nothing
            return false;
        }
        return '1' === sanitize_key( wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, changes nothing
    }

    /**
     * The URL that starts the connection in The Social Tap app.
     *
     * The return URL carries a nonce, which the callback verifies before it
     * stores anything. Without it, one link an admin clicks would be enough to
     * point this shop at somebody else's account: WordPress sends its auth
     * cookie on a top-level GET, and the callback runs on every admin page
     * load. The query arg name `_tstnonce` is fixed by The Social Tap service,
     * which checks that the return URL carries it.
     */
    private static function connect_url() {
        $return_url = add_query_arg(
            '_tstnonce',
            wp_create_nonce( 'thesocialtap_connect' ),
            admin_url( 'admin.php?page=' . self::PAGE_SLUG )
        );
        $url = add_query_arg( 'return_url', rawurlencode( $return_url ), THESOCIALTAP_APP_URL . '/connect' );
        // The project this site is (or was last) connected to, so the connect
        // page can recognise an account that cannot see it. An unguessable id,
        // never an email address. The query arg name `project` is fixed by The
        // Social Tap service.
        $project = self::known_project_id();
        if ( '' !== $project ) {
            $url = add_query_arg( 'project', rawurlencode( $project ), $url );
        }
        return $url;
    }

    /** The connected project, else the one before the last disconnect, else empty. */
    private static function known_project_id() {
        $current = (string) get_option( 'thesocialtap_website_id', '' );
        if ( '' !== $current ) {
            return $current;
        }
        $previous = TheSocialTap_Connect::previous();
        if ( null === $previous ) {
            return '';
        }
        return (string) $previous['website_id'];
    }

    /** The WooCommerce order list, on whichever order storage the shop uses. */
    private static function orders_url() {
        $order_util = 'Automattic\WooCommerce\Utilities\OrderUtil';
        if ( class_exists( $order_util ) && $order_util::custom_orders_table_usage_is_enabled() ) {
            return admin_url( 'admin.php?page=wc-orders' );
        }
        return admin_url( 'edit.php?post_type=shop_order' );
    }

    /** A date and time in the site's own format and time zone. */
    private static function format_timestamp( $timestamp ) {
        return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
    }

    /**
     * Render the settings page.
     */
    public static function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $website_id   = (string) get_option( 'thesocialtap_website_id', '' );
        $is_connected = '' !== $website_id;
        ?>
        <div class="wrap thesocialtap-wrap">
            <h1><?php esc_html_e( 'TapSignal Server-Side Tracking', 'tapsignal-server-side-tracking' ); ?></h1>

            <?php settings_errors(); ?>

            <?php if ( self::query_flag( 'thesocialtap_connected' ) ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><strong><?php esc_html_e( 'Connected successfully!', 'tapsignal-server-side-tracking' ); ?></strong>
                    <?php esc_html_e( 'The tracking script is now active on your website.', 'tapsignal-server-side-tracking' ); ?></p>
                </div>
            <?php endif; ?>

            <?php if ( self::query_flag( 'thesocialtap_connect_error' ) ) : ?>
                <div class="notice notice-error">
                    <p><?php esc_html_e( 'The connection could not be completed. Try connecting again; no order credentials were changed.', 'tapsignal-server-side-tracking' ); ?></p>
                </div>
            <?php endif; ?>

            <?php
            if ( $is_connected ) {
                self::render_connected( $website_id );
            } else {
                self::render_not_connected();
            }
            ?>
        </div>
        <?php
    }

    private static function render_not_connected() {
        ?>
        <div class="card">
            <h2><?php esc_html_e( 'Connect your site', 'tapsignal-server-side-tracking' ); ?></h2>
            <p><?php esc_html_e( 'Connect your WordPress site to The Social Tap to automatically add the tracking script.', 'tapsignal-server-side-tracking' ); ?></p>
            <p class="description">
                <?php esc_html_e( 'This plugin works with The Social Tap service and needs an account at thesocialtap.app. Nothing is sent to The Social Tap until you connect.', 'tapsignal-server-side-tracking' ); ?>
                <a href="<?php echo esc_url( THESOCIALTAP_APP_URL . '/privacy' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'tapsignal-server-side-tracking' ); ?></a>
            </p>
            <?php self::render_previous(); ?>
            <p>
                <a href="<?php echo esc_url( self::connect_url() ); ?>" class="button button-primary button-hero">
                    <?php esc_html_e( 'Connect to The Social Tap', 'tapsignal-server-side-tracking' ); ?>
                </a>
            </p>
        </div>
        <?php self::render_woocommerce_card(); ?>
        <?php
    }

    private static function render_connected( $website_id ) {
        $website_name = (string) get_option( 'thesocialtap_website_name', '' );
        if ( '' === $website_name ) {
            $website_name = $website_id;
        }
        $app_url = add_query_arg( 'website', rawurlencode( $website_id ), THESOCIALTAP_APP_URL . '/dashboard' );
        ?>
        <?php TheSocialTap_Onboarding_Card::render( $website_id ); ?>
        <div class="card">
            <h2><?php esc_html_e( 'Connection', 'tapsignal-server-side-tracking' ); ?></h2>
            <p>
                <span class="dashicons dashicons-yes-alt thesocialtap-connected-icon" aria-hidden="true"></span>
                <?php esc_html_e( 'Connected project:', 'tapsignal-server-side-tracking' ); ?>
                <strong><?php echo esc_html( $website_name ); ?></strong>
            </p>
            <?php self::render_identity(); ?>
            <?php self::render_order_reporting(); ?>
            <p class="thesocialtap-actions">
                <?php if ( TheSocialTap_Onboarding_Card::dashboard_link_visible() ) : ?>
                    <a href="<?php echo esc_url( $app_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e( 'Open The Social Tap', 'tapsignal-server-side-tracking' ); ?>
                        <span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'tapsignal-server-side-tracking' ); ?></span>
                    </a>
                <?php endif; ?>
                <a href="<?php echo esc_url( self::connect_url() ); ?>" class="button">
                    <?php esc_html_e( 'Change project', 'tapsignal-server-side-tracking' ); ?>
                </a>
                <button type="button" id="thesocialtap-disconnect" class="button thesocialtap-button-danger">
                    <?php esc_html_e( 'Disconnect', 'tapsignal-server-side-tracking' ); ?>
                </button>
            </p>

            <div id="thesocialtap-disconnect-confirm" class="notice notice-warning inline" hidden>
                <p><strong><?php esc_html_e( 'Are you sure you want to disconnect?', 'tapsignal-server-side-tracking' ); ?></strong>
                <?php esc_html_e( 'This will remove the tracking script from your website.', 'tapsignal-server-side-tracking' ); ?></p>
                <form method="post" action="">
                    <?php wp_nonce_field( 'thesocialtap_disconnect', 'thesocialtap_disconnect_nonce' ); ?>
                    <input type="hidden" name="thesocialtap_action" value="disconnect" />
                    <p>
                        <button type="submit" class="button thesocialtap-button-danger">
                            <?php esc_html_e( 'Yes, disconnect', 'tapsignal-server-side-tracking' ); ?>
                        </button>
                        <button type="button" id="thesocialtap-disconnect-cancel" class="button">
                            <?php esc_html_e( 'Cancel', 'tapsignal-server-side-tracking' ); ?>
                        </button>
                    </p>
                </form>
            </div>
        </div>

        <?php self::render_woocommerce_card(); ?>
        <?php TheSocialTap_Gravity_Card::render(); ?>
        <?php self::render_settings_form(); ?>
        <?php
    }

    /**
     * Which account and workspace the project lives in.
     *
     * Someone with several logins or workspaces cannot change the project or
     * the connection without knowing where it is. Connections made before
     * The Social Tap recorded who connected show the workspace owner, and
     * say so. Until the first report after an update nothing is known, and
     * then nothing is claimed.
     */
    private static function render_identity( $identity = null, $with_project = false ) {
        if ( null === $identity ) {
            $identity = TheSocialTap_Connect::identity();
        }
        if ( '' === $identity['workspace'] ) {
            return;
        }
        $account_label = __( 'Connected by:', 'tapsignal-server-side-tracking' );
        if ( 'connected_by' !== $identity['account_role'] ) {
            $account_label = __( 'Workspace owner:', 'tapsignal-server-side-tracking' );
        }
        ?>
        <table class="thesocialtap-identity" role="presentation">
            <?php if ( $with_project && '' !== $identity['project'] ) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Project:', 'tapsignal-server-side-tracking' ); ?></th>
                    <td><?php echo esc_html( $identity['project'] ); ?></td>
                </tr>
            <?php endif; ?>
            <?php if ( '' !== $identity['account'] ) : ?>
                <tr>
                    <th scope="row"><?php echo esc_html( $account_label ); ?></th>
                    <td><?php echo esc_html( $identity['account'] ); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <th scope="row"><?php esc_html_e( 'Workspace:', 'tapsignal-server-side-tracking' ); ?></th>
                <td><?php echo esc_html( $identity['workspace'] ); ?></td>
            </tr>
            <?php if ( '' !== $identity['domain'] ) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Project domain:', 'tapsignal-server-side-tracking' ); ?></th>
                    <td><?php echo esc_html( $identity['domain'] ); ?></td>
                </tr>
            <?php endif; ?>
            <?php if ( '' !== $identity['connected_at'] && false !== strtotime( $identity['connected_at'] ) ) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Connected on:', 'tapsignal-server-side-tracking' ); ?></th>
                    <td><?php echo esc_html( self::format_timestamp( strtotime( $identity['connected_at'] ) ) ); ?></td>
                </tr>
            <?php endif; ?>
        </table>
        <p class="description">
            <?php esc_html_e( 'To change the project or the connection, sign in to The Social Tap with an account that is a member of this workspace.', 'tapsignal-server-side-tracking' ); ?>
        </p>
        <?php
    }

    /**
     * Where this site was connected before the last disconnect. Without it a
     * person who disconnected to switch projects no longer knows which
     * account to sign in with.
     */
    private static function render_previous() {
        $previous = TheSocialTap_Connect::previous();
        if ( null === $previous || '' === $previous['workspace'] ) {
            return;
        }
        ?>
        <h3 class="thesocialtap-previous-title"><?php esc_html_e( 'Last connected to', 'tapsignal-server-side-tracking' ); ?></h3>
        <?php self::render_identity( $previous, true ); ?>
        <?php
    }

    /** What happened to the most recent orders, for a shop. */
    private static function render_order_reporting() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        $last_ack = (string) get_option( 'thesocialtap_last_order_ack_at', '' );
        $next_report = TheSocialTap_Delivery::next_pending_at();
        ?>
        <?php if ( '' !== $last_ack ) : ?>
            <p>
                <?php esc_html_e( 'Last order report accepted by The Social Tap:', 'tapsignal-server-side-tracking' ); ?>
                <strong><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_ack ) ); ?></strong>
            </p>
        <?php else : ?>
            <p class="description">
                <?php esc_html_e( 'No paid order has been acknowledged yet. Place a test order, while logged out or with a role you did not exclude, before considering setup complete.', 'tapsignal-server-side-tracking' ); ?>
            </p>
        <?php endif; ?>
        <?php if ( $next_report ) : ?>
            <p>
                <?php esc_html_e( 'Next queued report:', 'tapsignal-server-side-tracking' ); ?>
                <strong><?php echo esc_html( self::format_timestamp( $next_report ) ); ?></strong>
            </p>
        <?php endif; ?>
        <?php
    }

    private static function render_woocommerce_card() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return;
        }
        ?>
        <div class="card">
            <h2>
                <span class="dashicons dashicons-cart" aria-hidden="true"></span>
                <?php esc_html_e( 'WooCommerce detected', 'tapsignal-server-side-tracking' ); ?>
            </h2>
            <p><?php esc_html_e( 'WooCommerce supplies product events and paid order reports when this plugin is connected to a project.', 'tapsignal-server-side-tracking' ); ?></p>
            <p>
                <a class="button" href="<?php echo esc_url( self::orders_url() ); ?>">
                    <?php esc_html_e( 'Open WooCommerce orders', 'tapsignal-server-side-tracking' ); ?>
                </a>
            </p>
        </div>
        <?php
    }

    private static function render_settings_form() {
        $shop_is_active = class_exists( 'WooCommerce' );
        $pixel_manager_active = $shop_is_active && TheSocialTap_Pixel_Manager::version();
        $excluded_roles = (array) get_option( 'thesocialtap_excluded_roles', array() );
        $order_total = (string) get_option( 'thesocialtap_order_total', 'total' );
        $meta_source = (string) get_option( 'thesocialtap_meta_browser_source', 'tst' );
        $meta_source_effective = (string) get_option( 'thesocialtap_meta_browser_source_effective', 'tst' );
        ?>
        <h2 class="thesocialtap-settings-title"><?php esc_html_e( 'Settings', 'tapsignal-server-side-tracking' ); ?></h2>
        <form method="post" action="options.php">
            <?php settings_fields( self::SETTINGS_GROUP ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Do not measure these roles', 'tapsignal-server-side-tracking' ); ?></th>
                    <td>
                        <fieldset>
                            <legend class="screen-reader-text"><?php esc_html_e( 'Do not measure these roles', 'tapsignal-server-side-tracking' ); ?></legend>
                            <?php foreach ( wp_roles()->get_names() as $role_key => $role_name ) : ?>
                                <label class="thesocialtap-role">
                                    <input type="checkbox" name="thesocialtap_excluded_roles[]"
                                        value="<?php echo esc_attr( $role_key ); ?>"
                                        <?php checked( in_array( $role_key, $excluded_roles, true ) ); ?> />
                                    <?php echo esc_html( translate_user_role( $role_name ) ); ?>
                                </label>
                            <?php endforeach; ?>
                            <p class="description">
                                <?php esc_html_e( 'You browse your own site all day. Without this, every page you open is counted and every test order is a conversion an ad platform starts bidding on.', 'tapsignal-server-side-tracking' ); ?>
                            </p>
                            <p class="description">
                                <?php esc_html_e( 'This applies to people who are logged in with one of these roles: their visits, the orders they place or that are on their account (also a later refund, cancellation or renewal of such an order), their form entries, and conversions your own code reports while they are logged in or for their account (user_id) are not reported. A conversion that already waits is dropped when the account logged in at that moment, or the one passed as user_id, has one of these roles by the time it is sent. A form test you start from the rule wizard is still announced (form, entry reference, time and status, no field values), so you can test while logged in; the entry itself is only sent when The Social Tap confirms that this test is open. What is still sent: a conversion your own code reports outside the person\'s own visit, such as in a payment webhook, without passing their user_id.', 'tapsignal-server-side-tracking' ); ?>
                            </p>
                        </fieldset>
                    </td>
                </tr>

                <?php if ( $shop_is_active ) : ?>
                    <tr>
                        <th scope="row"><label for="thesocialtap-order-total"><?php esc_html_e( 'Report an order as', 'tapsignal-server-side-tracking' ); ?></label></th>
                        <td>
                            <select id="thesocialtap-order-total" name="thesocialtap_order_total">
                                <?php foreach ( self::order_total_choices() as $choice_key => $choice_label ) : ?>
                                    <option value="<?php echo esc_attr( $choice_key ); ?>" <?php selected( $order_total, $choice_key ); ?>>
                                        <?php echo esc_html( $choice_label ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">
                                <?php esc_html_e( 'The full amount is what the customer paid, and that is the default. An advertiser who steers on margin leaves tax and shipping out: those are not what the shop earns, and a platform bidding on them is bidding on air.', 'tapsignal-server-side-tracking' ); ?>
                            </p>
                        </td>
                    </tr>
                <?php endif; ?>

                <?php if ( $pixel_manager_active ) : ?>
                    <tr>
                        <th scope="row"><label for="thesocialtap-meta-source"><?php esc_html_e( 'Meta browser event source', 'tapsignal-server-side-tracking' ); ?></label></th>
                        <td>
                            <select id="thesocialtap-meta-source" name="thesocialtap_meta_browser_source">
                                <option value="tst" <?php selected( $meta_source, 'tst' ); ?>><?php esc_html_e( 'The Social Tap browser pixel', 'tapsignal-server-side-tracking' ); ?></option>
                                <option value="pmw" <?php selected( $meta_source, 'pmw' ); ?>><?php esc_html_e( 'Pixel Manager browser pixel', 'tapsignal-server-side-tracking' ); ?></option>
                            </select>
                            <p class="description">
                                <?php esc_html_e( 'Pixel Manager is active. Choose one browser sender for WooCommerce events. Pixel Manager mode keeps its Meta browser pixel; The Social Tap reports paid orders from its servers. Check the same dataset and order value in both plugins, including tax and shipping, and turn off any second Conversions API sender.', 'tapsignal-server-side-tracking' ); ?>
                            </p>
                            <?php if ( $meta_source !== $meta_source_effective ) : ?>
                                <p class="thesocialtap-pending">
                                    <?php esc_html_e( 'The change is waiting for confirmation from The Social Tap. The previous browser source remains active; reopen this page to retry.', 'tapsignal-server-side-tracking' ); ?>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endif; ?>
            </table>
            <?php
            // Settings that do not apply on this site are still posted with
            // their current value, so saving the form never resets them.
            ?>
            <?php if ( ! $shop_is_active ) : ?>
                <input type="hidden" name="thesocialtap_order_total" value="<?php echo esc_attr( $order_total ); ?>" />
            <?php endif; ?>
            <?php if ( ! $pixel_manager_active ) : ?>
                <input type="hidden" name="thesocialtap_meta_browser_source" value="<?php echo esc_attr( $meta_source ); ?>" />
            <?php endif; ?>
            <?php submit_button( __( 'Save settings', 'tapsignal-server-side-tracking' ) ); ?>
        </form>
        <?php
    }

    /**
     * Handle the disconnect form submission.
     */
    public static function handle_disconnect() {
        $action = isset( $_POST['thesocialtap_action'] ) ? sanitize_key( wp_unslash( $_POST['thesocialtap_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified below, before anything changes
        if ( 'disconnect' !== $action ) {
            return;
        }

        check_admin_referer( 'thesocialtap_disconnect', 'thesocialtap_disconnect_nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        TheSocialTap_Connect::remember_as_previous( (string) get_option( 'thesocialtap_website_id', '' ) );
        delete_option( 'thesocialtap_website_id' );
        delete_option( 'thesocialtap_website_name' );
        delete_option( TheSocialTap_Connect::IDENTITY_OPTION );
        // The key too. It gates the server-side order reporting on its own, so
        // leaving it behind would keep posting every buyer's details on every
        // order after the settings page says the site is disconnected.
        delete_option( 'thesocialtap_webhook_key' );
        delete_option( 'thesocialtap_meta_browser_source_effective' );
        delete_option( 'thesocialtap_delivery_started_at' );
        delete_option( 'thesocialtap_status_last_version' );
        delete_option( TheSocialTap_Status::ONBOARDING_COMPLETE_OPTION );
        // And the cached script origin, which belongs to that website and to no
        // other. A shop that disconnects and later connects a different website
        // would otherwise keep loading from the first one's first-party
        // subdomain, which answers for a workspace this shop no longer
        // belongs to.
        delete_option( 'thesocialtap_script_origin' );
        delete_option( 'thesocialtap_script_origin_checked' );
        // And what the service said about form entries: it said so for that
        // project. Left behind, every new entry would still get a reference
        // on a site that is no longer connected.
        delete_option( TheSocialTap_Form_Sources::OPTION );
        // The warning about a silent browser script belongs to that project.
        delete_option( TheSocialTap_Consent_Plugins::CONSENT_DEFAULT_OPTION );
        TheSocialTap_Form_Sources::restart_from_now();
        // What was kept about a visitor on a waiting form entry was kept for
        // that project, so it goes now. The entry itself is dropped when the
        // site is connected again (TheSocialTap_Form_Sources::taken_since).
        thesocialtap_delete_form_entry_meta( array(
            TheSocialTap_Gravity::META_CONTEXT,
            TheSocialTap_Gravity::LEGACY_META_KEYS[ TheSocialTap_Gravity::META_CONTEXT ],
        ) );
        // And the conversions from the site's own code that still wait to be
        // sent: each carries a visitor's details as its argument.
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            // By hook alone: with a group as well, Action Scheduler only matches tasks without arguments.
            as_unschedule_all_actions( TheSocialTap_Code_Rules::DELIVER_HOOK );
        }
        wp_unschedule_hook( TheSocialTap_Code_Rules::DELIVER_HOOK );
        thesocialtap_delete_task_records();

        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
        exit;
    }
}

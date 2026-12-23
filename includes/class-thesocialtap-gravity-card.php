<?php
/**
 * The Gravity Forms card on the plugin screen: whether form entries are
 * counted from this server, and where the outbox stands. Its own file because
 * the settings screen class is long enough.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Gravity_Card {

    /** Its own settings group, so saving this one switch never touches the other settings. */
    const SETTINGS_GROUP = 'thesocialtap_form_settings';

    public static function init() {
        add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
        // The form list in the status report follows the switch.
        add_action( 'add_option_' . TheSocialTap_Form_Sources::LOCAL_OPTION, array( 'TheSocialTap_Lifecycle', 'mark_status_dirty' ), 10, 0 );
        add_action( 'update_option_' . TheSocialTap_Form_Sources::LOCAL_OPTION, array( 'TheSocialTap_Lifecycle', 'mark_status_dirty' ), 10, 0 );
    }

    public static function register_setting() {
        register_setting( self::SETTINGS_GROUP, TheSocialTap_Form_Sources::LOCAL_OPTION, array(
            'type'              => 'string',
            'sanitize_callback' => array( __CLASS__, 'sanitize_switch' ),
            'default'           => '1',
        ) );
    }

    /** `1` or `0`, never anything else. */
    public static function sanitize_switch( $value ) {
        if ( '0' === (string) $value ) {
            return '0';
        }
        return '1';
    }

    private static function render_switch() {
        ?>
        <form method="post" action="options.php">
            <?php settings_fields( self::SETTINGS_GROUP ); ?>
            <input type="hidden" name="<?php echo esc_attr( TheSocialTap_Form_Sources::LOCAL_OPTION ); ?>" value="0" />
            <label>
                <input type="checkbox" name="<?php echo esc_attr( TheSocialTap_Form_Sources::LOCAL_OPTION ); ?>" value="1"
                    <?php checked( TheSocialTap_Form_Sources::allowed_by_site() ); ?> />
                <?php esc_html_e( 'Send Gravity Forms entries to The Social Tap', 'tapsignal-server-side-tracking' ); ?>
            </label>
            <p class="description"><?php esc_html_e( 'With this off, your server stores nothing new about your forms or their entries for The Social Tap and sends nothing about them, and entries that come in while it is off are not sent later either. The tracking script in the browser is not changed by this switch. What was already kept on a waiting entry is removed when the entry is seven days old.', 'tapsignal-server-side-tracking' ); ?></p>
            <?php submit_button( __( 'Save', 'tapsignal-server-side-tracking' ), 'secondary', 'submit', false ); ?>
        </form>
        <?php
    }

    private static function format_timestamp( $timestamp ) {
        return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
    }

    public static function render() {
        if ( ! TheSocialTap_Form_Sources::gravity_ready() ) {
            return;
        }
        $summary = TheSocialTap_Form_Outbox::summary();
        ?>
        <div class="card">
            <h2>
                <span class="dashicons dashicons-feedback" aria-hidden="true"></span>
                <?php esc_html_e( 'Gravity Forms detected', 'tapsignal-server-side-tracking' ); ?>
            </h2>
            <?php self::render_switch(); ?>
            <?php if ( ! TheSocialTap_Form_Sources::allowed_by_site() ) : ?>
                <?php // The switch above already says what off means. ?>
            <?php elseif ( ! TheSocialTap_Form_Sources::enabled() ) : ?>
                <p><?php esc_html_e( 'The Social Tap can count a form entry the moment Gravity Forms saves it, instead of in the visitor\'s browser. This starts once this site is connected and The Social Tap has confirmed it, with Gravity Forms 3.2 or newer. Until then no entry is reported. Per form its name, its ID, whether it is active, whether it has an email field and how many entries it got in the last 30 days are already sent with the status report of a connected site.', 'tapsignal-server-side-tracking' ); ?></p>
            <?php else : ?>
                <p><?php esc_html_e( 'Every new complete entry is reported to The Social Tap with its form, its entry number, its time, its status and the test code from the page address if there is one, without any of its field values. Only when The Social Tap asks for the entry (for a form you made a tracking rule for, and for a test that is open in The Social Tap) is the entry itself sent: the email address, phone number and name in it, with the address of the page the form was on, the visitor\'s consent choice, click IDs, cookies, IP address and user agent.', 'tapsignal-server-side-tracking' ); ?></p>
                <p>
                    <?php esc_html_e( 'Entries waiting to be sent:', 'tapsignal-server-side-tracking' ); ?>
                    <strong><?php echo esc_html( (string) $summary['pending'] ); ?></strong>
                </p>
                <?php if ( $summary['lastSentAt'] > 0 ) : ?>
                    <p>
                        <?php esc_html_e( 'Last entry accepted by The Social Tap:', 'tapsignal-server-side-tracking' ); ?>
                        <strong><?php echo esc_html( self::format_timestamp( $summary['lastSentAt'] ) ); ?></strong>
                    </p>
                <?php endif; ?>
                <?php if ( $summary['pausedUntil'] > 0 ) : ?>
                    <p class="description">
                        <?php
                        printf(
                            /* translators: 1: date and time, 2: a short technical reason such as http_401 */
                            esc_html__( 'Sending is paused until %1$s (%2$s). Waiting entries are kept and sent afterwards, unless they are then older than seven days.', 'tapsignal-server-side-tracking' ),
                            esc_html( self::format_timestamp( $summary['pausedUntil'] ) ),
                            esc_html( $summary['pauseReason'] )
                        );
                        ?>
                    </p>
                <?php endif; ?>
                <?php if ( $summary['expiredCount'] > 0 ) : ?>
                    <p class="description">
                        <?php
                        printf(
                            /* translators: %d: a number of form entries */
                            esc_html__( 'Entries that were given up, because they could not be sent within seven days or were still waiting when sending stopped (disconnect, deactivation or the switch): %d.', 'tapsignal-server-side-tracking' ),
                            (int) $summary['expiredCount']
                        );
                        ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }
}

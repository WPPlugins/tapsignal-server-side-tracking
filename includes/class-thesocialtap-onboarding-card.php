<?php
/**
 * The "Continue onboarding" card on the settings screen.
 *
 * Connecting the plugin is one step of the onboarding in The Social Tap; Meta,
 * Google and the conversion rules follow in the app. A merchant who lands back
 * in WordPress after connecting needs the way back, so this card shows until
 * The Social Tap says the onboarding is finished. Then the plain "Open The
 * Social Tap" button in the connection card takes over.
 *
 * Whether it is finished comes with every status report answer. Until an
 * answer has said so (an older API, or no accepted report yet) the card shows
 * and the dashboard button stays too, so nobody loses a way into the app.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TheSocialTap_Onboarding_Card {
    /** The card shows unless the onboarding is known to be finished. */
    public static function visible() {
        return 'yes' !== TheSocialTap_Status::onboarding_complete();
    }

    /** The dashboard button shows unless the card is known to replace it. */
    public static function dashboard_link_visible() {
        return 'no' !== TheSocialTap_Status::onboarding_complete();
    }

    /** The onboarding of this project in The Social Tap app. */
    public static function url( $website_id ) {
        return add_query_arg( 'website', rawurlencode( (string) $website_id ), THESOCIALTAP_APP_URL . '/get-started' );
    }

    public static function render( $website_id ) {
        if ( ! self::visible() ) {
            return;
        }
        ?>
        <div class="card thesocialtap-next-step">
            <div class="thesocialtap-next-step-text">
                <p class="thesocialtap-next-step-label"><?php esc_html_e( 'Next step', 'tapsignal-server-side-tracking' ); ?></p>
                <h2><?php esc_html_e( 'Go back to The Social Tap to finish setup', 'tapsignal-server-side-tracking' ); ?></h2>
                <p><?php esc_html_e( 'The plugin is connected. Your onboarding continues with Meta, Google and your conversion rules, right where you left it.', 'tapsignal-server-side-tracking' ); ?></p>
            </div>
            <a href="<?php echo esc_url( self::url( $website_id ) ); ?>" class="button button-primary button-hero thesocialtap-next-step-button">
                <?php esc_html_e( 'Continue onboarding', 'tapsignal-server-side-tracking' ); ?>
            </a>
        </div>
        <?php
    }
}

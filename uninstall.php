<?php
/**
 * Runs when the plugin is deleted.
 *
 * WordPress prefers this file over a registered uninstall hook, and it also
 * runs when the plugin was only ever active on sub-sites of a network: a
 * registered hook is remembered per site, so deleting the plugin from the
 * network screen would otherwise clean nothing. The cleanup itself lives in
 * the main file (thesocialtap_uninstall), which walks every site.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// The plugin's code can already be loaded in this request, for two different
// reasons. A second copy of the plugin, in another folder, is active: its
// settings, order data and tasks are the same ones this copy would remove, so
// deleting this copy removes nothing. Or this very copy was active when the
// request started and is deactivated and deleted in one go (WP-CLI and
// management tools do that): then the cleanup must run. The folder the loaded
// code lives in tells the two apart.
if ( function_exists( 'thesocialtap_uninstall' ) ) {
    $thesocialtap_loaded_from = defined( 'THESOCIALTAP_PLUGIN_DIR' ) ? wp_normalize_path( untrailingslashit( THESOCIALTAP_PLUGIN_DIR ) ) : '';
    if ( wp_normalize_path( untrailingslashit( __DIR__ ) ) === $thesocialtap_loaded_from ) {
        thesocialtap_uninstall();
    }
    return;
}

// A copy older than 1.4.0 runs under the old `tst_` names and has no
// thesocialtap_uninstall(); its settings are among the old names this cleanup
// removes. While it runs, deleting this copy leaves its data alone too.
if ( defined( 'TST_VERSION' ) || function_exists( 'tst_uninstall' ) ) {
    return;
}

require_once __DIR__ . '/the-social-tap.php';

thesocialtap_uninstall();

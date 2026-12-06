<?php
/**
 * Uninstall cleanup for ListingRVA AI.
 * Runs when the plugin is deleted from the WordPress admin. Removes the plugin's
 * local option. (Account data lives on ListingRVA; unlink there separately.)
 */

// Only ever run in WordPress's uninstall context.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'listingrva_connected' ); // legacy flag (pre-0.2.0)
delete_option( 'listingrva_token' );
delete_option( 'listingrva_claim' );

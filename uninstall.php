<?php
// Remove stored data when the plugin is deleted.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'wkcd_neighbourhoods_data' );
delete_option( 'wkcd_status' );
delete_option( 'wkcd_permits_live_data' );
delete_option( 'wkcd_permit_stats_data' );
delete_option( 'wkcd_permit_pdf_cache' );
delete_option( 'wkcd_update_error' );
delete_option( 'wkcd_version' );
delete_option( 'wkcd_ocp_data' );
delete_option( 'wkcd_ocp_addresses' );
delete_option( 'wkcd_refresh_lock' );
wp_clear_scheduled_hook( 'wkcd_daily_refresh' );

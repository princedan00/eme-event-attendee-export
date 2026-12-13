<?php
/**
 * Uninstall: remove all plugin options and clear the scheduled cleanup
 * cron event so deleting the plugin leaves nothing behind.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'emea_cleanup_settings' );
delete_option( 'emea_archived_booking_counts' );
delete_option( 'emea_cleanup_log' );

wp_clear_scheduled_hook( 'emea_daily_attendee_cleanup' );

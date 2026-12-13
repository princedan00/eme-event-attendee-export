<?php
/**
 * Plugin Name: EME Event Attendee Export
 * Plugin URI: https://www.onlinemarketing.design
 * Description: Export Events Made Easy attendees to Excel workbooks and automatically clean up attendee details for past events older than a configured retention period while keeping events intact.
 * Version: 1.2.0
 * Requires at least: 6.0
 * Requires PHP: 8.2
 * Author: Online Marketing Design
 * Author URI: https://www.onlinemarketing.design
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: eme-event-attendee-export
 *
 * It reads Event Made Easy tables directly (wp_eme_events, wp_eme_bookings,
 * wp_eme_people, wp_eme_answers, wp_eme_formfields) and reuses EME's own
 * helpers — eme_get_bookings_for(), eme_get_person(), eme_answer2readable()
 * — whenever they are available. Workbooks are written natively with
 * ZipArchive + SpreadsheetML (no spreadsheet library): every cell is an
 * inline string, so spreadsheet apps never evaluate values as formulas.
 *
 * Scheduled cleanup removes bookings, custom answers, attendance records,
 * and orphaned people records for past events while retaining the events
 * themselves and optional anonymized booking summary counts. All plugin
 * options and scheduled cron hooks are removed on uninstall (see uninstall.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EMEA_EXPORT_VERSION', '1.2.0' );
define( 'EMEA_EXPORT_FILE', __FILE__ );
define( 'EMEA_EXPORT_DIR', plugin_dir_path( __FILE__ ) );
define( 'EMEA_EXPORT_URL', plugin_dir_url( __FILE__ ) );

require_once EMEA_EXPORT_DIR . 'includes/class-exporter.php';
require_once EMEA_EXPORT_DIR . 'includes/class-cleanup.php';
require_once EMEA_EXPORT_DIR . 'admin/class-admin.php';

register_deactivation_hook( __FILE__, 'emea_export_deactivate' );

add_action( 'plugins_loaded', 'emea_export_init' );

/**
 * Wire up the admin page and scheduled cleanup hook once plugins are loaded.
 */
function emea_export_init() {
	EMEA_Cleanup::init();
	EMEA_Export_Admin::init();
}

/**
 * Clear the scheduled cleanup cron hook on deactivation.
 */
function emea_export_deactivate() {
	EMEA_Cleanup::unschedule();
}

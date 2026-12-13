<?php
/**
 * Admin page: Events Made Easy → Attendee Export.
 *
 * v1.0.0 — New. One-off tool. Registers a submenu page under the Events
 *   Made Easy menu when EME is active; when EME is not active the page
 *   registers under Tools instead and shows a clear notice that EME is
 *   required — nothing fatals. All actions require manage_options and a
 *   valid nonce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EMEA_Export_Admin {

	const PAGE_SLUG  = 'eme-attendee-export';
	const CAPABILITY = 'manage_options';

	/**
	 * Whether Event Made Easy is active.
	 *
	 * EME's own functions are the test: if eme_get_event() exists, EME
	 * is loaded. This does not depend on the EME plugin folder name,
	 * which differs between the wordpress.org install and the GitHub
	 * release (events-made-easy-main).
	 *
	 * @return bool
	 */
	public static function eme_active() {
		return function_exists( 'eme_get_event' );
	}

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_show_eme_missing_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_download' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_cleanup_actions' ) );
	}

	/**
	 * Register the export page.
	 *
	 * Under the EME menu when EME is active; under Tools when it is
	 * not, so the "EME is required" notice is still reachable.
	 */
	public static function register_menu() {
		$parent = self::eme_active() ? 'eme-manager' : 'tools.php';
		$hook   = add_submenu_page(
			$parent,
			__( 'Event Attendee Export', 'eme-event-attendee-export' ),
			__( 'Attendee Export', 'eme-event-attendee-export' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'enqueue_assets' ) );
		}
	}

	/**
	 * Tell the admin EME is missing, on our page only.
	 */
	public static function maybe_show_eme_missing_notice() {
		if ( ! isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( self::PAGE_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( self::eme_active() ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Event Made Easy is not active, so there are no events to export. Activate Event Made Easy and come back here.', 'eme-event-attendee-export' ) . '</p></div>';
	}

	/**
	 * Enqueue the list CSS/JS on this page only.
	 */
	public static function enqueue_assets() {
		wp_enqueue_style(
			'emea-export',
			EMEA_EXPORT_URL . 'assets/css/export.css',
			array(),
			EMEA_EXPORT_VERSION
		);
		wp_enqueue_script(
			'emea-export',
			EMEA_EXPORT_URL . 'assets/js/export.js',
			array( 'jquery' ),
			EMEA_EXPORT_VERSION,
			true
		);
	}

	/**
	 * Handle downloads: bulk ZIP via POST or individual XLSX via GET.
	 *
	 * Runs on admin_init so the download headers go out before any
	 * admin output. On failure it redirects back to the page with a
	 * notice code instead of streaming.
	 */
	public static function handle_download() {
		// Single event export via GET action.
		if ( isset( $_GET['action'], $_GET['event_id'] ) && 'emea_export_single' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			if ( ! current_user_can( self::CAPABILITY ) ) {
				wp_die( esc_html__( 'You do not have permission to export attendees.', 'eme-event-attendee-export' ) );
			}
			$event_id = intval( $_GET['event_id'] );
			check_admin_referer( 'emea_export_single_' . $event_id );

			$error = EMEA_Exporter::stream_xlsx( $event_id );
			if ( is_wp_error( $error ) ) {
				self::redirect_with_notice( 'failed', $error->get_error_code() );
			}
		}

		if ( ! isset( $_POST['emea_export_download'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export attendees.', 'eme-event-attendee-export' ) );
		}
		check_admin_referer( 'emea_export_download' );

		$range = EMEA_Exporter::parse_date_range(
			isset( $_POST['emea_from'] ) ? wp_unslash( $_POST['emea_from'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			isset( $_POST['emea_to'] ) ? wp_unslash( $_POST['emea_to'] ) : '' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);
		if ( is_wp_error( $range ) ) {
			self::redirect_with_notice( 'invalid', $range->get_error_code() );
		}

		$event_ids = EMEA_Exporter::parse_event_ids(
			isset( $_POST['emea_event_ids'] ) ? wp_unslash( $_POST['emea_event_ids'] ) : null // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);
		if ( empty( $event_ids ) ) {
			self::redirect_with_notice( 'none_selected', '' );
		}

		$error = EMEA_Exporter::stream_zip( $range['from'], $range['to'], $event_ids );
		if ( is_wp_error( $error ) ) {
			self::redirect_with_notice( 'failed', $error->get_error_code() );
		}
	}

	/**
	 * Handle Scheduled Cleanup settings save and manual run requests.
	 */
	public static function handle_cleanup_actions() {
		// Save cleanup settings.
		if ( isset( $_POST['emea_save_cleanup_settings'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! current_user_can( self::CAPABILITY ) ) {
				wp_die( esc_html__( 'You do not have permission to change cleanup settings.', 'eme-event-attendee-export' ) );
			}
			check_admin_referer( 'emea_save_cleanup_settings' );

			$raw = array(
				'enabled'         => ! empty( $_POST['emea_cleanup_enabled'] ),
				'retention_value' => isset( $_POST['emea_retention_value'] ) ? intval( wp_unslash( $_POST['emea_retention_value'] ) ) : 3,
				'retention_unit'  => isset( $_POST['emea_retention_unit'] ) ? sanitize_key( wp_unslash( $_POST['emea_retention_unit'] ) ) : 'months',
				'delete_people'   => ! empty( $_POST['emea_delete_people'] ),
				'retain_summary'  => ! empty( $_POST['emea_retain_summary'] ),
			);

			EMEA_Cleanup::save_settings( $raw );
			self::redirect_to_cleanup( 'saved' );
		}

		// Run cleanup now (manual trigger).
		if ( isset( $_POST['emea_run_cleanup_now'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! current_user_can( self::CAPABILITY ) ) {
				wp_die( esc_html__( 'You do not have permission to run attendee cleanup.', 'eme-event-attendee-export' ) );
			}
			check_admin_referer( 'emea_run_cleanup_now' );

			if ( ! self::eme_active() ) {
				self::redirect_to_cleanup( 'eme_missing' );
			}

			$result = EMEA_Cleanup::run( null, 'manual' );
			self::redirect_to_cleanup(
				'ran',
				array(
					'events'   => $result['events_cleaned'],
					'bookings' => $result['bookings_deleted'],
					'answers'  => $result['answers_deleted'],
					'people'   => $result['people_deleted'],
				)
			);
		}
	}

	/**
	 * Redirect back to the Scheduled Cleanup tab with a notice state.
	 *
	 * @param string $state Notice state ('saved', 'ran', 'eme_missing').
	 * @param array  $extra Optional extra query parameters.
	 */
	private static function redirect_to_cleanup( $state, $extra = array() ) {
		$args = array_merge(
			array(
				'page'         => self::PAGE_SLUG,
				'tab'          => 'cleanup',
				'emea_cleanup' => $state,
			),
			$extra
		);
		$url  = add_query_arg( $args, admin_url( 'admin.php' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Redirect back to the page with a notice state.
	 *
	 * @param string $state  Notice state.
	 * @param string $reason Error code, when the state needs one.
	 */
	private static function redirect_with_notice( $state, $reason ) {
		$url = add_query_arg(
			array(
				'page'        => self::PAGE_SLUG,
				'emea_export' => $state,
				'emea_reason' => $reason,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render the export / scheduled cleanup admin page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'eme-event-attendee-export' ) );
		}
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'export'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'cleanup' === $active_tab ) {
			require EMEA_EXPORT_DIR . 'admin/views/cleanup.php';
		} else {
			require EMEA_EXPORT_DIR . 'admin/views/export.php';
		}
	}
}

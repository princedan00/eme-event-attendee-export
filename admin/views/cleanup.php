<?php
/**
 * Scheduled Attendee Cleanup — settings, dry-run preview, manual run, and log.
 *
 * v1.2.0 — New. Lets the admin configure a daily WP-Cron job that removes
 *   bookings, custom form answers, attendance check-ins, and orphaned people
 *   records for past events older than the configured retention period
 *   (default: 3 months, measured from event end date falling back to start
 *   date) while keeping the events themselves intact.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$emea_eme_active   = EMEA_Export_Admin::eme_active();
$emea_settings     = EMEA_Cleanup::get_settings();
$emea_next_run     = wp_next_scheduled( EMEA_Cleanup::CRON_HOOK );
$emea_preview      = $emea_eme_active ? EMEA_Cleanup::preview( $emea_settings ) : null;
$emea_log          = EMEA_Cleanup::get_log();
$emea_cleanup_msg  = isset( $_GET['emea_cleanup'] ) ? sanitize_key( wp_unslash( $_GET['emea_cleanup'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$emea_export_url   = admin_url( 'admin.php?page=' . EMEA_Export_Admin::PAGE_SLUG );
$emea_cleanup_url  = admin_url( 'admin.php?page=' . EMEA_Export_Admin::PAGE_SLUG . '&tab=cleanup' );
$emea_date_format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
?>
<div class="wrap emea-wrap">
	<h1><?php esc_html_e( 'Event Attendee Export & Cleanup', 'eme-event-attendee-export' ); ?></h1>

	<nav class="nav-tab-wrapper emea-nav-tabs" aria-label="<?php esc_attr_e( 'Plugin sections', 'eme-event-attendee-export' ); ?>">
		<a href="<?php echo esc_url( $emea_export_url ); ?>" class="nav-tab">
			<?php esc_html_e( 'Export Attendees', 'eme-event-attendee-export' ); ?>
		</a>
		<a href="<?php echo esc_url( $emea_cleanup_url ); ?>" class="nav-tab nav-tab-active">
			<?php esc_html_e( 'Scheduled Cleanup', 'eme-event-attendee-export' ); ?>
		</a>
	</nav>

	<p class="description">
		<?php esc_html_e( 'Automatically keep your online database lean by removing attendee bookings, custom form answers, attendance records, and orphaned person profiles for past events older than your retention window. The events themselves (title, description, dates, location, etc.) are always retained.', 'eme-event-attendee-export' ); ?>
	</p>

	<?php if ( ! $emea_eme_active ) : ?>
		<div class="notice notice-error emea-notice"><p><?php esc_html_e( 'Event Made Easy is not active. Activate Event Made Easy to preview or run attendee cleanup.', 'eme-event-attendee-export' ); ?></p></div>
	<?php endif; ?>

	<?php if ( 'saved' === $emea_cleanup_msg ) : ?>
		<div class="notice notice-success is-dismissible emea-notice"><p><?php esc_html_e( 'Cleanup settings saved.', 'eme-event-attendee-export' ); ?></p></div>
	<?php elseif ( 'ran' === $emea_cleanup_msg ) : ?>
		<?php
		$emea_r_events   = isset( $_GET['events'] ) ? intval( $_GET['events'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$emea_r_bookings = isset( $_GET['bookings'] ) ? intval( $_GET['bookings'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$emea_r_answers  = isset( $_GET['answers'] ) ? intval( $_GET['answers'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$emea_r_people   = isset( $_GET['people'] ) ? intval( $_GET['people'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="notice notice-success is-dismissible emea-notice">
			<p>
				<?php
				printf(
					/* translators: 1: events cleaned, 2: bookings deleted, 3: answers deleted, 4: people deleted. */
					esc_html__( 'Cleanup complete: %1$d event(s) cleaned — removed %2$d booking(s), %3$d custom answer(s), and %4$d orphaned person record(s). All events were retained.', 'eme-event-attendee-export' ),
					$emea_r_events,
					$emea_r_bookings,
					$emea_r_answers,
					$emea_r_people
				);
				?>
			</p>
		</div>
	<?php elseif ( 'eme_missing' === $emea_cleanup_msg ) : ?>
		<div class="notice notice-error is-dismissible emea-notice"><p><?php esc_html_e( 'Cannot run cleanup while Event Made Easy is inactive.', 'eme-event-attendee-export' ); ?></p></div>
	<?php endif; ?>

	<div class="emea-cleanup-grid">
		<div class="emea-card">
			<h2><?php esc_html_e( 'Retention & Schedule Settings', 'eme-event-attendee-export' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $emea_cleanup_url ); ?>">
				<?php wp_nonce_field( 'emea_save_cleanup_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic daily cleanup', 'eme-event-attendee-export' ); ?></th>
						<td>
							<label for="emea-cleanup-enabled">
								<input type="checkbox" id="emea-cleanup-enabled" name="emea_cleanup_enabled" value="1" <?php checked( ! empty( $emea_settings['enabled'] ) ); ?> />
								<?php esc_html_e( 'Enable daily scheduled cleanup via WP-Cron', 'eme-event-attendee-export' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Runs once per day in the background. Export any past events you want to archive before enabling.', 'eme-event-attendee-export' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="emea-retention-value"><?php esc_html_e( 'Remove attendees for events older than', 'eme-event-attendee-export' ); ?></label>
						</th>
						<td>
							<div class="emea-inline-field">
								<input type="number" id="emea-retention-value" name="emea_retention_value" min="1" max="3650" value="<?php echo esc_attr( $emea_settings['retention_value'] ); ?>" class="small-text" />
								<select name="emea_retention_unit" aria-label="<?php esc_attr_e( 'Retention unit', 'eme-event-attendee-export' ); ?>">
									<option value="months" <?php selected( $emea_settings['retention_unit'], 'months' ); ?>><?php esc_html_e( 'Month(s)', 'eme-event-attendee-export' ); ?></option>
									<option value="days" <?php selected( $emea_settings['retention_unit'], 'days' ); ?>><?php esc_html_e( 'Day(s)', 'eme-event-attendee-export' ); ?></option>
								</select>
							</div>
							<p class="description">
								<?php esc_html_e( 'Measured from each event’s end date (falling back to start date if no end date is set). Only past events older than this threshold are affected.', 'eme-event-attendee-export' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'People records', 'eme-event-attendee-export' ); ?></th>
						<td>
							<label for="emea-delete-people">
								<input type="checkbox" id="emea-delete-people" name="emea_delete_people" value="1" <?php checked( ! empty( $emea_settings['delete_people'] ) ); ?> />
								<?php esc_html_e( 'Also delete orphaned people records and their person-level custom answers', 'eme-event-attendee-export' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Safe check: a person is only removed if they have zero remaining bookings (any booking in a recent or upcoming event keeps their profile intact), zero memberships, zero group assignments, and zero task signups.', 'eme-event-attendee-export' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Booking summary count', 'eme-event-attendee-export' ); ?></th>
						<td>
							<label for="emea-retain-summary">
								<input type="checkbox" id="emea-retain-summary" name="emea_retain_summary" value="1" <?php checked( ! empty( $emea_settings['retain_summary'] ) ); ?> />
								<?php esc_html_e( 'Retain anonymized booking & seat totals per event', 'eme-event-attendee-export' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Saves only numeric totals (bookings, approved count, seats — zero personal data) so historical counts remain visible in the Export Attendees list.', 'eme-event-attendee-export' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" name="emea_save_cleanup_settings" value="1" class="button button-primary">
						<?php esc_html_e( 'Save Cleanup Settings', 'eme-event-attendee-export' ); ?>
					</button>
				</p>
			</form>
		</div>

		<div class="emea-card">
			<h2><?php esc_html_e( 'Schedule Status', 'eme-event-attendee-export' ); ?></h2>
			<ul class="emea-status-list">
				<li>
					<span class="emea-status-label"><?php esc_html_e( 'Automatic cleanup:', 'eme-event-attendee-export' ); ?></span>
					<?php if ( ! empty( $emea_settings['enabled'] ) ) : ?>
						<span class="emea-badge emea-badge-active"><?php esc_html_e( 'Enabled (Daily)', 'eme-event-attendee-export' ); ?></span>
					<?php else : ?>
						<span class="emea-badge emea-badge-muted"><?php esc_html_e( 'Disabled', 'eme-event-attendee-export' ); ?></span>
					<?php endif; ?>
				</li>
				<li>
					<span class="emea-status-label"><?php esc_html_e( 'Next scheduled run:', 'eme-event-attendee-export' ); ?></span>
					<span>
						<?php
						if ( $emea_next_run ) {
							echo esc_html( wp_date( $emea_date_format, $emea_next_run ) );
						} else {
							esc_html_e( 'Not scheduled', 'eme-event-attendee-export' );
						}
						?>
					</span>
				</li>
				<?php if ( null !== $emea_preview ) : ?>
					<li>
						<span class="emea-status-label"><?php esc_html_e( 'Current cutoff date:', 'eme-event-attendee-export' ); ?></span>
						<code><?php echo esc_html( $emea_preview['cutoff'] ); ?></code>
					</li>
				<?php endif; ?>
				<li>
					<span class="emea-status-label"><?php esc_html_e( 'Last cleanup run:', 'eme-event-attendee-export' ); ?></span>
					<span>
						<?php
						if ( ! empty( $emea_log ) ) {
							$emea_last = $emea_log[0];
							printf(
								/* translators: 1: timestamp, 2: trigger type. */
								esc_html__( '%1$s (%2$s)', 'eme-event-attendee-export' ),
								esc_html( $emea_last['run_at'] ),
								esc_html( $emea_last['trigger'] )
							);
						} else {
							esc_html_e( 'Never', 'eme-event-attendee-export' );
						}
						?>
					</span>
				</li>
			</ul>

			<?php if ( $emea_eme_active && null !== $emea_preview ) : ?>
				<hr />
				<h3><?php esc_html_e( 'Dry-Run Preview (Current Queue)', 'eme-event-attendee-export' ); ?></h3>
				<div class="emea-stat-pills">
					<div class="emea-stat-pill">
						<strong><?php echo esc_html( number_format_i18n( $emea_preview['events_cleaned'] ) ); ?></strong>
						<span><?php esc_html_e( 'Events', 'eme-event-attendee-export' ); ?></span>
					</div>
					<div class="emea-stat-pill">
						<strong><?php echo esc_html( number_format_i18n( $emea_preview['bookings_deleted'] ) ); ?></strong>
						<span><?php esc_html_e( 'Bookings', 'eme-event-attendee-export' ); ?></span>
					</div>
					<div class="emea-stat-pill">
						<strong><?php echo esc_html( number_format_i18n( $emea_preview['answers_deleted'] ) ); ?></strong>
						<span><?php esc_html_e( 'Custom Answers', 'eme-event-attendee-export' ); ?></span>
					</div>
					<div class="emea-stat-pill">
						<strong><?php echo esc_html( number_format_i18n( $emea_preview['people_deleted'] ) ); ?></strong>
						<span><?php esc_html_e( 'Orphaned People', 'eme-event-attendee-export' ); ?></span>
					</div>
				</div>

				<form method="post" action="<?php echo esc_url( $emea_cleanup_url ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Permanently delete all bookings, custom answers, and eligible orphaned people for events older than the cutoff date? The events themselves will be kept. Make sure you have exported any data you want to keep first.', 'eme-event-attendee-export' ) ); ?>');">
					<?php wp_nonce_field( 'emea_run_cleanup_now' ); ?>
					<button type="submit" name="emea_run_cleanup_now" value="1" class="button emea-button-danger" <?php disabled( 0 === $emea_preview['events_cleaned'] ); ?>>
						<?php esc_html_e( 'Run Cleanup Now', 'eme-event-attendee-export' ); ?>
					</button>
					<?php if ( 0 === $emea_preview['events_cleaned'] ) : ?>
						<span class="description" style="margin-left:8px;"><?php esc_html_e( 'Nothing to clean up right now.', 'eme-event-attendee-export' ); ?></span>
					<?php endif; ?>
				</form>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( $emea_eme_active && null !== $emea_preview && ! empty( $emea_preview['events'] ) ) : ?>
		<h2>
			<?php
			printf(
				/* translators: %d: number of qualifying events. */
				esc_html__( 'Events Qualifying for Cleanup (%d)', 'eme-event-attendee-export' ),
				count( $emea_preview['events'] )
			);
			?>
		</h2>
		<p class="description">
			<?php esc_html_e( 'These past events have bookings that will be removed on the next cleanup run. The events themselves will remain in Events Made Easy.', 'eme-event-attendee-export' ); ?>
		</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Event', 'eme-event-attendee-export' ); ?></th>
					<th class="emea-export-date"><?php esc_html_e( 'Event end (or start)', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Active bookings', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Total rows (incl. trash)', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Seats', 'eme-event-attendee-export' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $emea_preview['events'] as $emea_ev ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $emea_ev['name'] ); ?></strong></td>
						<td class="emea-export-date"><?php echo esc_html( $emea_ev['effective_end'] ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $emea_ev['active_bookings'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $emea_ev['total_bookings'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $emea_ev['seats'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( ! empty( $emea_log ) ) : ?>
		<h2 style="margin-top:24px;"><?php esc_html_e( 'Recent Cleanup History', 'eme-event-attendee-export' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Run at', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Trigger', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Cutoff date', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Events cleaned', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Bookings deleted', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'Answers deleted', 'eme-event-attendee-export' ); ?></th>
					<th><?php esc_html_e( 'People deleted', 'eme-event-attendee-export' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $emea_log as $emea_entry ) : ?>
					<tr>
						<td class="emea-export-date"><?php echo esc_html( $emea_entry['run_at'] ); ?></td>
						<td><?php echo esc_html( ucfirst( $emea_entry['trigger'] ) ); ?></td>
						<td class="emea-export-date"><code><?php echo esc_html( $emea_entry['cutoff'] ); ?></code></td>
						<td><?php echo esc_html( number_format_i18n( $emea_entry['events_cleaned'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $emea_entry['bookings_deleted'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $emea_entry['answers_deleted'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $emea_entry['people_deleted'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>

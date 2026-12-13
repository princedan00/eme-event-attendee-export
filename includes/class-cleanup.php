<?php
/**
 * Scheduled attendee & booking cleanup for Events Made Easy.
 *
 * v1.2.0 — New. Automatically (via daily WP-Cron) or manually purges
 *   all bookings, custom booking-form answers, attendance records, and
 *   orphaned person records for events whose end date (falling back to
 *   start date) is older than the configured retention period (default:
 *   3 months), while keeping the events themselves completely intact.
 *
 *   Safety guarantees:
 *   - Events in wp_eme_events are never deleted or modified.
 *   - A person in wp_eme_people is ONLY deleted when they have zero
 *     remaining bookings (so anyone who booked a recent or upcoming
 *     event is always preserved), zero memberships in wp_eme_members,
 *     zero group assignments in wp_eme_usergroups, and zero task
 *     signups in wp_eme_task_signups.
 *   - Optional anonymized summary counts (total bookings, seats,
 *     approved count, cleaned timestamp — zero PII) are saved per
 *     event_id so historical attendance totals remain visible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EMEA_Cleanup {

	const CRON_HOOK        = 'emea_daily_attendee_cleanup';
	const OPTION_SETTINGS  = 'emea_cleanup_settings';
	const OPTION_ARCHIVED  = 'emea_archived_booking_counts';
	const OPTION_LOG       = 'emea_cleanup_log';
	const MAX_LOG_ENTRIES  = 10;
	const BATCH_SIZE       = 200;

	/**
	 * Table prefix for the EME tables.
	 *
	 * @return string
	 */
	private static function eme_prefix() {
		global $wpdb;
		if ( defined( 'EME_DB_PREFIX' ) ) {
			return EME_DB_PREFIX;
		}
		return $wpdb->prefix;
	}

	/**
	 * Default cleanup settings.
	 *
	 * Automatic cleanup is disabled by default so activating or
	 * updating the plugin never deletes data before the admin
	 * explicitly enables it.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'enabled'         => false,
			'retention_value' => 3,
			'retention_unit'  => 'months',
			'delete_people'   => true,
			'retain_summary'  => true,
		);
	}

	/**
	 * Return the saved cleanup settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return self::sanitize_settings( wp_parse_args( $saved, self::default_settings() ) );
	}

	/**
	 * Validate and normalize settings input.
	 *
	 * @param array $raw Raw settings array.
	 * @return array Sanitized settings array.
	 */
	public static function sanitize_settings( $raw ) {
		$defaults = self::default_settings();
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		$unit = isset( $raw['retention_unit'] ) ? strtolower( (string) $raw['retention_unit'] ) : $defaults['retention_unit'];
		if ( ! in_array( $unit, array( 'days', 'months' ), true ) ) {
			$unit = $defaults['retention_unit'];
		}

		$value = isset( $raw['retention_value'] ) ? intval( $raw['retention_value'] ) : $defaults['retention_value'];
		if ( $value < 1 ) {
			$value = 1;
		}
		$max = ( 'days' === $unit ) ? 3650 : 120;
		if ( $value > $max ) {
			$value = $max;
		}

		return array(
			'enabled'         => ! empty( $raw['enabled'] ),
			'retention_value' => $value,
			'retention_unit'  => $unit,
			'delete_people'   => ! empty( $raw['delete_people'] ),
			'retain_summary'  => ! empty( $raw['retain_summary'] ),
		);
	}

	/**
	 * Save settings and sync the WP-Cron schedule accordingly.
	 *
	 * @param array $raw Raw settings array.
	 * @return array Saved sanitized settings.
	 */
	public static function save_settings( $raw ) {
		$settings = self::sanitize_settings( $raw );
		update_option( self::OPTION_SETTINGS, $settings, false );
		self::sync_schedule( $settings );
		return $settings;
	}

	/**
	 * Register the WP-Cron callback and ensure the schedule matches settings.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled' ) );
	}

	/**
	 * Ensure the WP-Cron event is scheduled if enabled, or cleared if disabled.
	 *
	 * @param array|null $settings Optional settings array.
	 */
	public static function sync_schedule( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}

		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( ! empty( $settings['enabled'] ) ) {
			if ( ! $next ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
			}
		} elseif ( $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Clear the scheduled cron event (used on deactivation and uninstall).
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Compute the cutoff datetime string (Y-m-d H:i:s) for a retention window.
	 *
	 * Events whose effective end date (event_end if valid, otherwise
	 * event_start) is strictly before this cutoff qualify for cleanup.
	 *
	 * @param int         $value Retention value (>= 1).
	 * @param string      $unit  'months' or 'days'.
	 * @param string|null $now   Optional reference datetime ('Y-m-d H:i:s') for testing.
	 * @return string Cutoff datetime in 'Y-m-d H:i:s' format.
	 */
	public static function calculate_cutoff( $value, $unit, $now = null ) {
		$value = max( 1, intval( $value ) );
		$unit  = ( 'days' === $unit ) ? 'days' : 'months';

		if ( null === $now ) {
			$now = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
		}

		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		try {
			$dt = new DateTimeImmutable( $now, $tz );
		} catch ( Exception $e ) {
			$dt = new DateTimeImmutable( 'now', $tz );
		}

		return $dt->modify( '-' . $value . ' ' . $unit )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Return all archived anonymized booking counts keyed by event_id.
	 *
	 * @return array<int, array{bookings:int, seats:int, approved:int, cleaned_at:string}>
	 */
	public static function get_archived_counts() {
		$counts = get_option( self::OPTION_ARCHIVED, array() );
		return is_array( $counts ) ? $counts : array();
	}

	/**
	 * Return the archived summary for a single event, or null if none.
	 *
	 * @param int $event_id Event ID.
	 * @return array|null
	 */
	public static function get_archived_count_for_event( $event_id ) {
		$counts   = self::get_archived_counts();
		$event_id = intval( $event_id );
		return isset( $counts[ $event_id ] ) ? $counts[ $event_id ] : null;
	}

	/**
	 * Return the recent cleanup execution log (newest first).
	 *
	 * @return array
	 */
	public static function get_log() {
		$log = get_option( self::OPTION_LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Append a cleanup run result to the log option.
	 *
	 * @param array  $result  Result array returned by run().
	 * @param string $trigger 'scheduled' or 'manual'.
	 */
	private static function record_log( $result, $trigger ) {
		$log = self::get_log();
		array_unshift(
			$log,
			array(
				'run_at'              => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
				'trigger'             => $trigger,
				'cutoff'              => $result['cutoff'],
				'events_cleaned'      => $result['events_cleaned'],
				'bookings_deleted'    => $result['bookings_deleted'],
				'answers_deleted'     => $result['answers_deleted'],
				'attendances_deleted' => $result['attendances_deleted'],
				'people_deleted'      => $result['people_deleted'],
			)
		);
		$log = array_slice( $log, 0, self::MAX_LOG_ENTRIES );
		update_option( self::OPTION_LOG, $log, false );
	}

	/**
	 * Check whether a table exists in the database.
	 *
	 * @param string $table_name Full table name.
	 * @return bool
	 */
	private static function table_exists( $table_name ) {
		global $wpdb;
		// Allow SQLite test harness to report table existence cleanly.
		if ( method_exists( $wpdb, 'emea_table_exists' ) ) {
			return (bool) $wpdb->emea_table_exists( $table_name );
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
		return $found === $table_name;
	}

	/**
	 * SQL expression for an event's effective end date: event_end when
	 * present and non-zero, otherwise event_start.
	 *
	 * @param string $alias Table alias (e.g. 'e').
	 * @return string
	 */
	private static function effective_end_sql( $alias = 'e' ) {
		return "CASE
			WHEN {$alias}.event_end IS NOT NULL
				AND {$alias}.event_end <> ''
				AND {$alias}.event_end <> '0000-00-00 00:00:00'
			THEN {$alias}.event_end
			ELSE {$alias}.event_start
		END";
	}

	/**
	 * Find all events older than $cutoff that currently have at least
	 * one booking (any status) or attendance record to clean up.
	 *
	 * @param string $cutoff Datetime string 'Y-m-d H:i:s'.
	 * @return array List of qualifying event rows with booking counts.
	 */
	public static function find_qualifying_events( $cutoff ) {
		global $wpdb;

		$prefix         = self::eme_prefix();
		$events_table   = esc_sql( $prefix . 'eme_events' );
		$bookings_table = esc_sql( $prefix . 'eme_bookings' );

		if ( ! self::table_exists( $events_table ) || ! self::table_exists( $bookings_table ) ) {
			return array();
		}

		$effective_end = self::effective_end_sql( 'e' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.event_id,
					e.event_name,
					e.event_start,
					e.event_end,
					{$effective_end} AS effective_end,
					COUNT(b.booking_id) AS total_bookings,
					SUM(CASE WHEN b.status IN (1, 2, 3) THEN 1 ELSE 0 END) AS active_bookings,
					SUM(CASE WHEN b.status = 1 THEN 1 ELSE 0 END) AS approved_bookings,
					COALESCE(SUM(CASE WHEN b.status IN (1, 2, 3) THEN b.booking_seats ELSE 0 END), 0) AS active_seats
				FROM `{$events_table}` e
				INNER JOIN `{$bookings_table}` b ON b.event_id = e.event_id
				WHERE {$effective_end} IS NOT NULL
					AND {$effective_end} <> ''
					AND {$effective_end} <> '0000-00-00 00:00:00'
					AND {$effective_end} < %s
				GROUP BY e.event_id, e.event_name, e.event_start, e.event_end
				ORDER BY effective_end DESC, e.event_id DESC",
				$cutoff
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Preview what a cleanup run would remove without modifying any data.
	 *
	 * @param array|null  $settings Optional settings override.
	 * @param string|null $now      Optional reference datetime for testing.
	 * @return array Preview summary + list of qualifying events.
	 */
	public static function preview( $settings = null, $now = null ) {
		return self::execute( $settings, true, $now );
	}

	/**
	 * Run the cleanup and permanently remove qualifying attendee data.
	 *
	 * @param array|null  $settings Optional settings override.
	 * @param string      $trigger  'manual' or 'scheduled'.
	 * @param string|null $now      Optional reference datetime for testing.
	 * @return array Execution result summary.
	 */
	public static function run( $settings = null, $trigger = 'manual', $now = null ) {
		$result = self::execute( $settings, false, $now );
		self::record_log( $result, $trigger );
		return $result;
	}

	/**
	 * WP-Cron callback for daily scheduled cleanup.
	 */
	public static function run_scheduled() {
		if ( ! function_exists( 'eme_get_event' ) ) {
			return;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}
		self::run( $settings, 'scheduled' );
	}

	/**
	 * Core cleanup engine (supports both dry-run preview and live deletion).
	 *
	 * @param array|null  $settings Optional settings override.
	 * @param bool        $dry_run  True to inspect only; false to delete.
	 * @param string|null $now      Optional reference datetime for testing.
	 * @return array Summary of affected records.
	 */
	private static function execute( $settings, $dry_run, $now = null ) {
		global $wpdb;

		if ( null === $settings ) {
			$settings = self::get_settings();
		} else {
			$settings = self::sanitize_settings( $settings );
		}

		$cutoff = self::calculate_cutoff(
			$settings['retention_value'],
			$settings['retention_unit'],
			$now
		);

		$result = array(
			'dry_run'             => (bool) $dry_run,
			'cutoff'              => $cutoff,
			'events_cleaned'      => 0,
			'bookings_deleted'    => 0,
			'answers_deleted'     => 0,
			'attendances_deleted' => 0,
			'people_deleted'      => 0,
			'events'              => array(),
		);

		$events = self::find_qualifying_events( $cutoff );
		if ( empty( $events ) ) {
			return $result;
		}

		$prefix            = self::eme_prefix();
		$bookings_table    = esc_sql( $prefix . 'eme_bookings' );
		$answers_table     = esc_sql( $prefix . 'eme_answers' );
		$attendances_table = esc_sql( $prefix . 'eme_attendances' );
		$people_table      = esc_sql( $prefix . 'eme_people' );
		$members_table     = esc_sql( $prefix . 'eme_members' );
		$usergroups_table  = esc_sql( $prefix . 'eme_usergroups' );
		$tasks_table       = esc_sql( $prefix . 'eme_task_signups' );

		$has_answers     = self::table_exists( $answers_table );
		$has_attendances = self::table_exists( $attendances_table );
		$has_people      = self::table_exists( $people_table );
		$has_members     = self::table_exists( $members_table );
		$has_usergroups  = self::table_exists( $usergroups_table );
		$has_tasks       = self::table_exists( $tasks_table );

		$event_ids = array();
		foreach ( $events as $ev ) {
			$event_ids[]        = intval( $ev['event_id'] );
			$result['events'][] = array(
				'id'             => intval( $ev['event_id'] ),
				'name'           => (string) $ev['event_name'],
				'start'          => (string) $ev['event_start'],
				'end'            => (string) $ev['event_end'],
				'effective_end'  => (string) $ev['effective_end'],
				'total_bookings' => intval( $ev['total_bookings'] ),
				'active_bookings' => intval( $ev['active_bookings'] ),
				'approved'       => intval( $ev['approved_bookings'] ),
				'seats'          => intval( $ev['active_seats'] ),
			);
		}
		$result['events_cleaned'] = count( $event_ids );

		// Gather all booking IDs and candidate person IDs belonging to qualifying events.
		$booking_ids = array();
		$person_ids  = array();
		foreach ( array_chunk( $event_ids, self::BATCH_SIZE ) as $event_chunk ) {
			$in_sql = implode( ',', array_map( 'intval', $event_chunk ) );
			$b_rows = $wpdb->get_results(
				"SELECT booking_id, person_id
				FROM `{$bookings_table}`
				WHERE event_id IN ({$in_sql})",
				ARRAY_A
			);
			if ( is_array( $b_rows ) ) {
				foreach ( $b_rows as $b_row ) {
					$booking_ids[] = intval( $b_row['booking_id'] );
					$pid           = intval( $b_row['person_id'] );
					if ( $pid > 0 ) {
						$person_ids[ $pid ] = $pid;
					}
				}
			}
		}

		$booking_ids = array_values( array_unique( $booking_ids ) );
		$person_ids  = array_values( $person_ids );

		$result['bookings_deleted'] = count( $booking_ids );

		// 1. Archive anonymized booking summary counts before deleting anything.
		if ( ! $dry_run && ! empty( $settings['retain_summary'] ) ) {
			$archived   = self::get_archived_counts();
			$cleaned_at = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
			foreach ( $result['events'] as $ev ) {
				$eid = $ev['id'];
				if ( isset( $archived[ $eid ] ) ) {
					$archived[ $eid ]['bookings']   += $ev['active_bookings'];
					$archived[ $eid ]['seats']      += $ev['seats'];
					$archived[ $eid ]['approved']   += $ev['approved'];
					$archived[ $eid ]['cleaned_at']  = $cleaned_at;
				} else {
					$archived[ $eid ] = array(
						'bookings'   => $ev['active_bookings'],
						'seats'      => $ev['seats'],
						'approved'   => $ev['approved'],
						'cleaned_at' => $cleaned_at,
					);
				}
			}
			update_option( self::OPTION_ARCHIVED, $archived, false );
		}

		// 2. Booking custom-form answers (wp_eme_answers where type = 'booking').
		if ( $has_answers && ! empty( $booking_ids ) ) {
			foreach ( array_chunk( $booking_ids, self::BATCH_SIZE ) as $b_chunk ) {
				$in_sql = implode( ',', array_map( 'intval', $b_chunk ) );
				if ( $dry_run ) {
					$result['answers_deleted'] += intval(
						$wpdb->get_var(
							"SELECT COUNT(*)
							FROM `{$answers_table}`
							WHERE type = 'booking' AND related_id IN ({$in_sql})"
						)
					);
				} else {
					$deleted = $wpdb->query(
						"DELETE FROM `{$answers_table}`
						WHERE type = 'booking' AND related_id IN ({$in_sql})"
					);
					if ( is_numeric( $deleted ) ) {
						$result['answers_deleted'] += intval( $deleted );
					}
				}
			}
		}

		// 3. Attendance check-in records (wp_eme_attendances) for these events.
		if ( $has_attendances && ! empty( $event_ids ) ) {
			foreach ( array_chunk( $event_ids, self::BATCH_SIZE ) as $e_chunk ) {
				$in_sql = implode( ',', array_map( 'intval', $e_chunk ) );
				if ( $dry_run ) {
					$result['attendances_deleted'] += intval(
						$wpdb->get_var(
							"SELECT COUNT(*)
							FROM `{$attendances_table}`
							WHERE type = 'event' AND related_id IN ({$in_sql})"
						)
					);
				} else {
					$deleted = $wpdb->query(
						"DELETE FROM `{$attendances_table}`
						WHERE type = 'event' AND related_id IN ({$in_sql})"
					);
					if ( is_numeric( $deleted ) ) {
						$result['attendances_deleted'] += intval( $deleted );
					}
				}
			}
		}

		// 4. Delete the bookings themselves (events in wp_eme_events stay untouched).
		if ( ! $dry_run && ! empty( $booking_ids ) ) {
			foreach ( array_chunk( $booking_ids, self::BATCH_SIZE ) as $b_chunk ) {
				$in_sql = implode( ',', array_map( 'intval', $b_chunk ) );
				$wpdb->query(
					"DELETE FROM `{$bookings_table}`
					WHERE booking_id IN ({$in_sql})"
				);
			}
		}

		// 5. Orphaned people records (only those with NO remaining bookings,
		//    NO memberships, NO group assignments, and NO task signups).
		if ( ! empty( $settings['delete_people'] ) && $has_people && ! empty( $person_ids ) ) {
			$orphan_ids = self::filter_orphan_person_ids(
				$person_ids,
				$event_ids,
				$dry_run,
				$bookings_table,
				$has_members ? $members_table : null,
				$has_usergroups ? $usergroups_table : null,
				$has_tasks ? $tasks_table : null
			);

			$result['people_deleted'] = count( $orphan_ids );

			if ( ! empty( $orphan_ids ) ) {
				// Delete person-level custom answers (wp_eme_answers where type = 'person').
				if ( $has_answers ) {
					foreach ( array_chunk( $orphan_ids, self::BATCH_SIZE ) as $p_chunk ) {
						$in_sql = implode( ',', array_map( 'intval', $p_chunk ) );
						if ( $dry_run ) {
							$result['answers_deleted'] += intval(
								$wpdb->get_var(
									"SELECT COUNT(*)
									FROM `{$answers_table}`
									WHERE type = 'person' AND related_id IN ({$in_sql})"
								)
							);
						} else {
							$deleted = $wpdb->query(
								"DELETE FROM `{$answers_table}`
								WHERE type = 'person' AND related_id IN ({$in_sql})"
							);
							if ( is_numeric( $deleted ) ) {
								$result['answers_deleted'] += intval( $deleted );
							}
						}
					}
				}

				// Delete the orphaned people rows.
				if ( ! $dry_run ) {
					foreach ( array_chunk( $orphan_ids, self::BATCH_SIZE ) as $p_chunk ) {
						$in_sql = implode( ',', array_map( 'intval', $p_chunk ) );
						$wpdb->query(
							"DELETE FROM `{$people_table}`
							WHERE person_id IN ({$in_sql})"
						);
					}
				}
			}
		}

		return $result;
	}

	/**
	 * Filter candidate person IDs down to strictly orphaned people who
	 * have no remaining bookings (in any retained/recent/future event),
	 * no memberships, no group assignments, and no task signups.
	 *
	 * During a dry run, bookings for $qualifying_event_ids haven't been
	 * deleted yet, so we check whether the person has any booking for an
	 * event NOT in $qualifying_event_ids. During a live run, those
	 * bookings are already deleted, so we check for ANY remaining row
	 * in wp_eme_bookings.
	 *
	 * @param int[]       $person_ids           Candidate person IDs.
	 * @param int[]       $qualifying_event_ids Event IDs being cleaned.
	 * @param bool        $dry_run              Whether this is a preview.
	 * @param string      $bookings_table       Escaped bookings table name.
	 * @param string|null $members_table        Escaped members table name or null.
	 * @param string|null $usergroups_table     Escaped usergroups table name or null.
	 * @param string|null $tasks_table          Escaped task_signups table name or null.
	 * @return int[] Person IDs safe to delete.
	 */
	private static function filter_orphan_person_ids(
		$person_ids,
		$qualifying_event_ids,
		$dry_run,
		$bookings_table,
		$members_table,
		$usergroups_table,
		$tasks_table
	) {
		global $wpdb;

		$protected   = array();
		$event_in    = implode( ',', array_map( 'intval', $qualifying_event_ids ) );

		foreach ( array_chunk( $person_ids, self::BATCH_SIZE ) as $p_chunk ) {
			$p_in = implode( ',', array_map( 'intval', $p_chunk ) );

			// 1. Any booking in a retained (recent or future) event.
			if ( $dry_run && '' !== $event_in ) {
				$booked = $wpdb->get_col(
					"SELECT DISTINCT person_id
					FROM `{$bookings_table}`
					WHERE person_id IN ({$p_in})
						AND event_id NOT IN ({$event_in})"
				);
			} else {
				$booked = $wpdb->get_col(
					"SELECT DISTINCT person_id
					FROM `{$bookings_table}`
					WHERE person_id IN ({$p_in})"
				);
			}
			if ( is_array( $booked ) ) {
				foreach ( $booked as $pid ) {
					$protected[ intval( $pid ) ] = true;
				}
			}

			// 2. Any membership record.
			if ( null !== $members_table ) {
				$members = $wpdb->get_col(
					"SELECT DISTINCT person_id
					FROM `{$members_table}`
					WHERE person_id IN ({$p_in})"
				);
				if ( is_array( $members ) ) {
					foreach ( $members as $pid ) {
						$protected[ intval( $pid ) ] = true;
					}
				}
			}

			// 3. Any group assignment.
			if ( null !== $usergroups_table ) {
				$grouped = $wpdb->get_col(
					"SELECT DISTINCT person_id
					FROM `{$usergroups_table}`
					WHERE person_id IN ({$p_in})"
				);
				if ( is_array( $grouped ) ) {
					foreach ( $grouped as $pid ) {
						$protected[ intval( $pid ) ] = true;
					}
				}
			}

			// 4. Any task signup.
			if ( null !== $tasks_table ) {
				$tasked = $wpdb->get_col(
					"SELECT DISTINCT person_id
					FROM `{$tasks_table}`
					WHERE person_id IN ({$p_in})"
				);
				if ( is_array( $tasked ) ) {
					foreach ( $tasked as $pid ) {
						$protected[ intval( $pid ) ] = true;
					}
				}
			}
		}

		$orphans = array();
		foreach ( $person_ids as $pid ) {
			$pid = intval( $pid );
			if ( $pid > 0 && empty( $protected[ $pid ] ) ) {
				$orphans[] = $pid;
			}
		}

		return $orphans;
	}
}

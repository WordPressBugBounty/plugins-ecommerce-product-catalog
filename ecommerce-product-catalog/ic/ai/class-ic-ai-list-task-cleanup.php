<?php
/**
 * Removes the stored rows of finished AI list runs (bulk Enhance, refine and the bulk check).
 *
 * @package impleCode\IC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IC_AI_List_Task_Cleanup', false ) ) {
	/**
	 * Deletes the state option, stop marker and lock of list runs nobody needs any more.
	 *
	 * Never removes a queued, running, stopping (waiting or resumable) run, a finished run with
	 * accepted jobs, a run an active-task pointer names, or a run whose summary its owner hasn't
	 * dismissed. Runs at most every 12 hours per site (10 minutes while rows are left over),
	 * removing at most DELETE_LIMIT runs each time.
	 */
	class IC_AI_List_Task_Cleanup {
		/**
		 * Throttle transient.
		 */
		const THROTTLE = 'ic_ai_list_task_cleanup';

		/**
		 * Time between runs.
		 */
		const INTERVAL = 12 * HOUR_IN_SECONDS;

		/**
		 * Time to the next run when the last one reached its limit.
		 */
		const RETRY = 10 * MINUTE_IN_SECONDS;

		/**
		 * State rows looked at per run.
		 */
		const SCAN_LIMIT = 500;

		/**
		 * Runs removed per run.
		 */
		const DELETE_LIMIT = 100;

		/**
		 * Orphan stop markers and locks removed per run (each).
		 */
		const ORPHAN_LIMIT = 100;

		/**
		 * A finished run is kept at least this long after its last update.
		 */
		const GRACE = HOUR_IN_SECONDS;

		/**
		 * Runs the cleanup unless it ran recently.
		 *
		 * @return int Runs removed.
		 */
		public static function maybe_run() {
			if ( false !== get_transient( self::THROTTLE ) ) {
				return 0;
			}
			$removed = self::run();
			set_transient( self::THROTTLE, 1, $removed >= self::DELETE_LIMIT ? self::RETRY : self::INTERVAL );
			return $removed;
		}

		/**
		 * Removes finished runs and orphan markers and locks now.
		 *
		 * @param int|null $now Current time.
		 * @return int Runs removed.
		 */
		public static function run( $now = null ) {
			global $wpdb;
			$now       = null === $now ? time() : (int) $now;
			$protected = array();
			foreach ( array( 'ic_ai_list_active_', 'ic_ai_list_summary_' ) as $prefix ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Option names by prefix; the values are read, never cached.
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ) as $task_id ) {
					$protected[ sanitize_key( (string) $task_id ) ] = true;
				}
			}
			$state_prefix = 'ic_ai_list_task_';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Option names by prefix, oldest first.
			$names   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( $state_prefix ) . '%', $wpdb->esc_like( $state_prefix . 'stop_' ) . '%', $wpdb->esc_like( $state_prefix . 'lock_' ) . '%', self::SCAN_LIMIT ) );
			$removed = 0;
			foreach ( $names as $name ) {
				$task_id = substr( (string) $name, strlen( $state_prefix ) );
				if ( $removed >= self::DELETE_LIMIT || '' === $task_id || sanitize_key( $task_id ) !== $task_id || isset( $protected[ $task_id ] ) ) {
					continue;
				}
				if ( ! self::removable( get_option( $name, null ), $now ) ) {
					continue;
				}
				delete_option( $name );
				delete_option( $state_prefix . 'stop_' . $task_id );
				delete_transient( $state_prefix . 'lock_' . $task_id );
				++$removed;
			}
			self::remove_orphans( $state_prefix );
			return $removed;
		}

		/**
		 * Whether a stored run may be removed.
		 *
		 * @param mixed $state Stored value.
		 * @param int   $now   Current time.
		 * @return bool
		 */
		private static function removable( $state, $now ) {
			if ( ! is_array( $state ) ) {
				return true;
			}
			$status = isset( $state['status'] ) ? (string) $state['status'] : '';
			if ( ! in_array( $status, array( 'completed', 'failed', 'stopped' ), true ) || ! empty( $state['pending_jobs'] ) ) {
				return false;
			}
			$updated = isset( $state['updated_at'] ) && is_string( $state['updated_at'] ) ? strtotime( $state['updated_at'] ) : false;
			return false === $updated || $updated <= $now - self::GRACE;
		}

		/**
		 * Removes stop markers and locks whose run is gone.
		 *
		 * @param string $state_prefix State option prefix.
		 * @return void
		 */
		private static function remove_orphans( $state_prefix ) {
			global $wpdb;
			foreach ( array(
				'stop_' => $state_prefix . 'stop_',
				'lock_' => '_transient_' . $state_prefix . 'lock_',
			) as $kind => $prefix ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Option names by prefix.
				$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( $prefix ) . '%', self::ORPHAN_LIMIT ) );
				foreach ( $names as $name ) {
					$task_id = substr( (string) $name, strlen( $prefix ) );
					if ( '' === $task_id || sanitize_key( $task_id ) !== $task_id || false !== get_option( $state_prefix . $task_id, false ) ) {
						continue;
					}
					if ( 'stop_' === $kind ) {
						delete_option( $name );
					} else {
						delete_transient( $state_prefix . 'lock_' . $task_id );
					}
				}
			}
		}
	}
}

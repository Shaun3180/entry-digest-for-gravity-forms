<?php
defined( 'ABSPATH' ) || exit;

// Plugin version that last checked the schedule after an update.
define( 'EDFGF_SCHEDULE_VERSION_KEY', 'edfgf_schedule_version' );
define( 'EDFGF_MONTHLY_SCHEDULE', 'edfgf_monthly' );
define( 'EDFGF_RETRY_HOOK', 'edfgf_retry_digest' );

// ── Scheduling helpers ───────────────────────────────────────────
/**
 * Timestamp for the next occurrence of $day at $time (site timezone).
 */
function edfgf_next_weekly_timestamp( string $day, string $time ): int {
	$tz  = wp_timezone();
	$now = new DateTime( 'now', $tz );
	if ( strtolower( $now->format( 'l' ) ) === strtolower( $day ) ) {
		$today_target = new DateTime( 'today ' . $time, $tz );
		if ( $now < $today_target ) {
			return $today_target->getTimestamp();
		}
	}
	return ( new DateTime( 'next ' . $day . ' ' . $time, $tz ) )->getTimestamp();
}

/**
 * Timestamp for the next occurrence of $time today/tomorrow (site timezone).
 */
function edfgf_next_daily_timestamp( string $time ): int {
	$tz    = wp_timezone();
	$now   = new DateTime( 'now', $tz );
	$today = new DateTime( 'today ' . $time, $tz );
	return ( $now < $today )
		? $today->getTimestamp()
		: ( new DateTime( 'tomorrow ' . $time, $tz ) )->getTimestamp();
}

/**
 * Timestamp for a one-time send stored as 'Y-m-d H:i' in the site timezone.
 * Returns 0 when unset or unparseable.
 */
function edfgf_onetime_timestamp( string $onetime_at ): int {
	$onetime_at = trim( $onetime_at );
	if ( '' === $onetime_at ) {
		return 0;
	}
	$dt = DateTime::createFromFormat( 'Y-m-d H:i', $onetime_at, wp_timezone() );
	return $dt ? $dt->getTimestamp() : 0;
}

/**
 * A digest's send time in the month that is $offset months from now.
 *
 * A date the month doesn't have (the 31st in June, say) becomes its last day.
 */
function edfgf_monthly_timestamp( int $date, string $time, int $offset ): int {
	$month = ( new DateTime( 'now', wp_timezone() ) )
		->modify( 'first day of this month' )
		->modify( sprintf( '%+d months', $offset ) );
	$month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), min( $date, (int) $month->format( 't' ) ) );
	return $month->modify( $time )->getTimestamp();
}

/**
 * Timestamp for the next $date of a month at $time (site timezone).
 */
function edfgf_next_monthly_timestamp( int $date, string $time ): int {
	$this_month = edfgf_monthly_timestamp( $date, $time, 0 );
	return ( $this_month > time() ) ? $this_month : edfgf_monthly_timestamp( $date, $time, 1 );
}

/**
 * Compute the next recurring run timestamp + WP recurrence slug for a digest.
 * Only meaningful when the digest has a recurring frequency.
 *
 * @return array{0:int,1:string} [ timestamp, recurrence ]
 */
function edfgf_next_run( array $d ): array {
	switch ( $d['frequency'] ?? 'weekly' ) {
		case 'daily':
			return [ edfgf_next_daily_timestamp( $d['send_time'] ), 'daily' ];
		case 'monthly':
			return [ edfgf_next_monthly_timestamp( (int) $d['send_date'], $d['send_time'] ), EDFGF_MONTHLY_SCHEDULE ];
		default:
			return [ edfgf_next_weekly_timestamp( $d['send_day'], $d['send_time'] ), 'weekly' ];
	}
}

/**
 * WordPress needs a fixed interval to repeat an event. Months vary, so this one is
 * only a stand-in: every run puts the next one on the right date (see
 * edfgf_correct_next_run()).
 */
function edfgf_add_monthly_schedule( $schedules ) {
	$schedules[ EDFGF_MONTHLY_SCHEDULE ] = [
		'interval' => 30 * DAY_IN_SECONDS,
		'display'  => 'Monthly (Entry Digest)', // Not translated: this can run before translations load.
	];
	return $schedules;
}
add_filter( 'cron_schedules', 'edfgf_add_monthly_schedule' ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval

/**
 * Remove every scheduled instance of our cron hook, regardless of args.
 */
function edfgf_unschedule_all(): void {
	$crons = _get_cron_array();
	if ( empty( $crons ) ) {
		return;
	}
	foreach ( $crons as $ts => $hooks ) {
		if ( isset( $hooks[ EDFGF_CRON_HOOK ] ) ) {
			foreach ( $hooks[ EDFGF_CRON_HOOK ] as $event ) {
				wp_unschedule_event( $ts, EDFGF_CRON_HOOK, $event['args'] );
			}
		}
	}
}

/**
 * Re-sync all cron events. Each active digest may have up to two events:
 *   • a recurring event (unless it is one-time only), args [ id ]
 *   • a one-time event (when onetime_at is set and still in the future),
 *     args [ id, 'once' ] so the handler can tell them apart.
 */
function edfgf_reschedule_all(): void {
	edfgf_unschedule_all();
	edfgf_sync_progress();
	edfgf_sync_failures();
	foreach ( edfgf_active_digests() as $id => $d ) {
		$id = (string) $id;

		// Recurring schedule.
		if ( edfgf_is_recurring( $d ) ) {
			[ $ts, $recurrence ] = edfgf_next_run( $d );
			wp_schedule_event( $ts, $recurrence, EDFGF_CRON_HOOK, [ $id ] );
		}

		// One-time schedule (only if it hasn't already passed).
		$once_ts = edfgf_onetime_timestamp( (string) ( $d['onetime_at'] ?? '' ) );
		if ( $once_ts > time() ) {
			wp_schedule_single_event( $once_ts, EDFGF_CRON_HOOK, [ $id, 'once' ] );
		}
	}
}

/**
 * Put a digest's next recurring event back on its chosen local time.
 *
 * WordPress repeats an event a fixed number of seconds later, so when the clocks
 * change every send after that would be an hour off. Called on each run, this
 * corrects the very next one.
 */
function edfgf_correct_next_run( string $digest_id ): void {
	$d    = edfgf_active_digests()[ $digest_id ] ?? null;
	$next = wp_next_scheduled( EDFGF_CRON_HOOK, [ $digest_id ] );
	// An event that is already due is left to run; the run then corrects the next.
	if ( ! $d || ! $next || $next <= time() || ! edfgf_is_recurring( $d ) ) {
		return;
	}
	[ $ts, $recurrence ] = edfgf_next_run( $d );

	// If this period's digest just went out early, the chosen time is still to
	// come today. Skip it, so people don't get a second digest an hour later.
	if ( $ts - time() < 3 * HOUR_IN_SECONDS && $next - $ts > edfgf_period_length( $d ) / 2 ) {
		$ts = edfgf_period_end( $d, $ts );
	}

	if ( $ts !== $next ) {
		wp_clear_scheduled_hook( EDFGF_CRON_HOOK, [ $digest_id ] );
		wp_schedule_event( $ts, $recurrence, EDFGF_CRON_HOOK, [ $digest_id ] );
	}
}

/**
 * Once after each update, correct digests that an older version left an hour off.
 */
function edfgf_correct_after_update(): void {
	if ( EDFGF_VERSION === get_option( EDFGF_SCHEDULE_VERSION_KEY ) ) {
		return;
	}
	update_option( EDFGF_SCHEDULE_VERSION_KEY, EDFGF_VERSION );
	foreach ( array_keys( edfgf_active_digests() ) as $digest_id ) {
		edfgf_correct_next_run( (string) $digest_id );
	}
}
add_action( 'init', 'edfgf_correct_after_update' );

// Send times are local, so follow the site when its timezone setting changes.
add_action( 'update_option_timezone_string', 'edfgf_reschedule_all', 10, 0 );
add_action( 'update_option_gmt_offset', 'edfgf_reschedule_all', 10, 0 );

// ── Wire cron hook ───────────────────────────────────────────────
add_action( EDFGF_CRON_HOOK, 'edfgf_cron_handler', 10, 2 );

/**
 * Cron entry point. Legacy (no-arg) events run every active digest; per-digest
 * recurring events run just their digest; one-time events ($mode === 'once')
 * run their digest with the one-time window and then clear the stored date so
 * the send doesn't repeat.
 */
function edfgf_cron_handler( $digest_id = null, $mode = 'recurring' ): void {
	if ( null === $digest_id || '' === $digest_id ) {
		edfgf_run_all_active();
		return;
	}

	$digest_id = (string) $digest_id;
	$mode      = ( 'once' === $mode ) ? 'once' : 'recurring';

	// Before sending, so it still happens if the send is cut off.
	if ( 'recurring' === $mode ) {
		edfgf_correct_next_run( $digest_id );
	}

	edfgf_run_digest( $digest_id, $mode );

	// After a one-time send, clear the date (saving re-syncs cron). Any
	// recurring schedule on the same digest is left untouched.
	if ( 'once' === $mode ) {
		edfgf_clear_onetime( $digest_id );
	}
}

add_action( EDFGF_RETRY_HOOK, 'edfgf_retry_digest' );

/**
 * When the current period of a monthly digest ended: its latest scheduled send
 * time. 0 for other digests.
 */
function edfgf_monthly_due( array $d ): int {
	$next = (int) wp_next_scheduled( EDFGF_CRON_HOOK, [ (string) $d['id'] ] );
	return ( $next && 'monthly' === $d['frequency'] ) ? edfgf_period_start( $d, $next ) : 0;
}

/**
 * Try a failed monthly digest again tomorrow, for up to a week. Daily and weekly
 * digests just catch up next time, but a month is too long to wait.
 */
function edfgf_schedule_retry( string $digest_id ): void {
	$d   = edfgf_active_digests()[ $digest_id ] ?? null;
	$due = $d ? edfgf_monthly_due( $d ) : 0;
	if ( $due && time() - $due < 6.5 * DAY_IN_SECONDS ) {
		wp_clear_scheduled_hook( EDFGF_RETRY_HOOK, [ $digest_id ] );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, EDFGF_RETRY_HOOK, [ $digest_id ] );
	}
}

/**
 * Cron: send last month's digest to whoever still hasn't received it.
 */
function edfgf_retry_digest( $digest_id ): void {
	$digest_id = (string) $digest_id;
	$d         = edfgf_active_digests()[ $digest_id ] ?? null;
	if ( $d && edfgf_monthly_due( $d ) ) {
		edfgf_run_digest( $digest_id, 'recurring', [ 'is_retry' => true ] );
	}
}

/**
 * Clear a digest's one-time date and re-sync the schedule.
 */
function edfgf_clear_onetime( string $digest_id ): void {
	$digests = edfgf_get_digests();
	if ( ! isset( $digests[ $digest_id ] ) ) {
		return;
	}
	if ( '' === ( $digests[ $digest_id ]['onetime_at'] ?? '' ) ) {
		return; // Nothing to clear.
	}
	$digests[ $digest_id ]['onetime_at'] = '';
	edfgf_save_digests( $digests );
}

<?php
defined( 'ABSPATH' ) || exit;

// ════════════════════════════════════════════════════════════════
//  Progress - where each digest's next scheduled period begins
// ════════════════════════════════════════════════════════════════
/**
 * Every scheduled digest starts where the last successful one ended. A run that
 * fires late, fails to send, or has nobody to send to does not move the marker,
 * so the next run covers its entries too.
 *
 * This is the marker for the digest as a whole. includes/delivery.php also keeps
 * one per recipient, so only the people whose copy failed are caught up.
 *
 * Markers live in their own option, keyed by digest id, so saving a digest in
 * the editor can never overwrite one. Each is the Unix time of the first second
 * that has not been reported yet.
 *
 * Only scheduled daily, weekly and monthly sends use or move the marker. Send Now, test
 * sends and one-time sends keep their own windows and leave it alone.
 */

define( 'EDFGF_PROGRESS_OPTION_KEY', 'edfgf_progress' );

/**
 * All markers.
 *
 * @return array<string,int> Digest id => Unix timestamp.
 */
function edfgf_get_progress(): array {
	$progress = get_option( EDFGF_PROGRESS_OPTION_KEY, [] );
	return is_array( $progress ) ? array_map( 'intval', $progress ) : [];
}

/**
 * Move one digest's marker.
 */
function edfgf_set_progress( string $digest_id, int $timestamp ): void {
	$progress               = edfgf_get_progress();
	$progress[ $digest_id ] = $timestamp;
	update_option( EDFGF_PROGRESS_OPTION_KEY, $progress, false );
}

/**
 * Whether a digest has a repeating schedule.
 */
function edfgf_is_recurring( array $d ): bool {
	return 'none' !== ( $d['frequency'] ?? 'weekly' );
}

/**
 * Length of a digest's normal period, in seconds. For a monthly digest this is
 * the 30 days that Send Now, tests and previews cover; scheduled sends go by the
 * calendar.
 */
function edfgf_period_length( array $d ): int {
	$lengths = [ 'daily' => DAY_IN_SECONDS, 'monthly' => 30 * DAY_IN_SECONDS ];
	return $lengths[ $d['frequency'] ?? 'weekly' ] ?? WEEK_IN_SECONDS;
}

/**
 * The scheduled send before the one at $ts.
 */
function edfgf_period_start( array $d, int $ts ): int {
	return ( 'monthly' === ( $d['frequency'] ?? 'weekly' ) )
		? edfgf_shift_month( $d, $ts, -1 )
		: $ts - edfgf_period_length( $d );
}

/**
 * The scheduled send after the one at $ts, at the same local time.
 */
function edfgf_period_end( array $d, int $ts ): int {
	if ( 'monthly' === ( $d['frequency'] ?? 'weekly' ) ) {
		return edfgf_shift_month( $d, $ts, 1 );
	}
	return ( new DateTime( '@' . $ts ) )
		->setTimezone( wp_timezone() )
		->modify( 'daily' === $d['frequency'] ? '+1 day' : '+7 days' )
		->getTimestamp();
}

/**
 * A monthly digest's send time in the month $offset months from the one $ts is in.
 */
function edfgf_shift_month( array $d, int $ts, int $offset ): int {
	$tz     = wp_timezone();
	$from   = ( new DateTime( '@' . $ts ) )->setTimezone( $tz );
	$now    = new DateTime( 'now', $tz );
	$months = 12 * ( (int) $from->format( 'Y' ) - (int) $now->format( 'Y' ) ) + (int) $from->format( 'n' ) - (int) $now->format( 'n' );
	return edfgf_monthly_timestamp( (int) $d['send_date'], $d['send_time'], $months + $offset );
}

/**
 * Start of the period for a scheduled run happening at $now.
 *
 * With no usable marker (the first run after updating from an older version),
 * use one normal period, measured from the time the run was due rather than the
 * time it fired, so a late first run doesn't leave a gap either.
 */
function edfgf_scheduled_start( string $digest_id, array $d, int $now ): int {
	$marker = edfgf_get_progress()[ $digest_id ] ?? 0;
	if ( $marker > 0 && $marker < $now ) {
		return $marker;
	}

	// WordPress schedules the next event before running this one, so the slot
	// this run belongs to is one period before the next event.
	$next = (int) wp_next_scheduled( EDFGF_CRON_HOOK, [ $digest_id ] );
	$due  = $next ? min( $now, edfgf_period_start( $d, $next ) ) : $now;
	return edfgf_period_start( $d, $due );
}

/**
 * Keep markers in step with the saved digests. Called whenever the schedule is
 * rebuilt.
 *
 *   • A digest that starts (or resumes) a schedule gets a marker one normal
 *     period before its first send.
 *   • A paused, deleted or one-time-only digest loses its marker, so resuming
 *     after a long pause sends a normal digest, not months of old entries.
 */
function edfgf_sync_progress(): void {
	$old = edfgf_get_progress();
	$new = [];
	foreach ( edfgf_active_digests() as $id => $d ) {
		$id = (string) $id;
		if ( ! edfgf_is_recurring( $d ) ) {
			continue;
		}
		$new[ $id ] = $old[ $id ] ?? edfgf_period_start( $d, edfgf_next_run( $d )[0] );
	}
	if ( $new !== $old ) {
		update_option( EDFGF_PROGRESS_OPTION_KEY, $new, false );
	}

	// Per-recipient markers only make sense alongside the digest's own.
	$received = edfgf_get_received();
	$kept     = array_intersect_key( $received, array_intersect_key( $old, $new ) );
	if ( $kept !== $received ) {
		update_option( EDFGF_RECEIVED_OPTION_KEY, $kept, false );
	}
}

/**
 * Whether a period is clearly longer than the digest's normal one, meaning it
 * also covers one or more earlier sends that didn't go out.
 *
 * @param string $start_date UTC 'Y-m-d H:i:s'.
 * @param string $end_date   UTC 'Y-m-d H:i:s'.
 */
function edfgf_is_catch_up( array $d, string $start_date, string $end_date ): bool {
	$seconds = strtotime( $end_date . ' UTC' ) - strtotime( $start_date . ' UTC' );
	return $seconds > 1.5 * edfgf_period_length( $d );
}

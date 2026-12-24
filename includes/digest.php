<?php
defined( 'ABSPATH' ) || exit;

// ════════════════════════════════════════════════════════════════
//  Field map - shared by the digest builder and the admin field picker
// ════════════════════════════════════════════════════════════════
/**
 * Build an ordered [ key => label ] map of exportable fields for a form.
 */
function edfgf_build_field_map( array $form ): array {
	$single_value_types = [ 'date', 'time', 'list', 'fileupload', 'post_image', 'signature' ];
	$field_map          = [];

	foreach ( $form['fields'] as $field ) {
		if ( in_array( $field->type, [ 'html', 'section', 'page', 'captcha' ], true ) ) {
			continue;
		}
		if ( ! empty( $field->inputs ) && ! in_array( $field->type, $single_value_types, true ) ) {
			foreach ( $field->inputs as $input ) {
				if ( ! empty( $input['isHidden'] ) ) {
					continue;
				}
				$field_map[ (string) $input['id'] ] = trim( $field->label . ' - ' . $input['label'] );
			}
		} else {
			$field_map[ (string) $field->id ] = (string) $field->label;
		}
	}
	return $field_map;
}

/**
 * Whole days since the oldest of the given forms was created, per Gravity
 * Forms' own date_created (stored in UTC). Used to prefill a sensible default
 * lookback window for one-time sends. Returns 0 when it can't be determined.
 *
 * @param int[] $form_ids
 */
function edfgf_forms_age_days( array $form_ids ): int {
	if ( ! class_exists( 'GFAPI' ) ) {
		return 0;
	}
	$oldest = 0; // Unix timestamp of the earliest creation date seen.
	foreach ( $form_ids as $fid ) {
		$created = '';
		$form    = GFAPI::get_form( (int) $fid );
		if ( is_array( $form ) && ! empty( $form['date_created'] ) ) {
			$created = (string) $form['date_created'];
		} elseif ( class_exists( 'GFFormsModel' ) && method_exists( 'GFFormsModel', 'get_form' ) ) {
			$row = GFFormsModel::get_form( (int) $fid );
			if ( $row && ! empty( $row->date_created ) ) {
				$created = (string) $row->date_created;
			}
		}
		if ( '' === $created ) {
			continue;
		}
		$ts = strtotime( $created . ' UTC' );
		if ( $ts && ( 0 === $oldest || $ts < $oldest ) ) {
			$oldest = $ts;
		}
	}
	if ( 0 === $oldest ) {
		return 0;
	}
	return max( 0, (int) floor( ( time() - $oldest ) / DAY_IN_SECONDS ) );
}

/**
 * Filter a field map down to the selected keys (empty selection = all).
 */
function edfgf_filter_field_map( array $field_map, array $include_fields ): array {
	if ( empty( $include_fields ) ) {
		return $field_map;
	}
	// Iterate the include list (not the native field map) so the resulting column
	// order follows the saved selection order. With no add-on reordering this is
	// identical to native order, because selections are stored in field order.
	$filtered = [];
	foreach ( $include_fields as $key ) {
		$key = (string) $key;
		if ( isset( $field_map[ $key ] ) ) {
			$filtered[ $key ] = $field_map[ $key ];
		}
	}
	return $filtered ?: $field_map;
}
// ════════════════════════════════════════════════════════════════
//  Recipient routing
// ════════════════════════════════════════════════════════════════
/**
 * Resolve the final recipient list for a digest from its explicit email
 * addresses.
 *
 * Add-ons can append more recipients (for example, everyone in a chosen WP role)
 * via the 'edfgf_recipients' filter. The list returned here is always
 * de-duplicated and validated.
 *
 * @return string[] De-duplicated, validated email addresses.
 */
function edfgf_resolve_recipients( array $d ): array {
	$emails = array_map( 'trim', explode( ',', (string) ( $d['to_email'] ?? '' ) ) );

	/**
	 * Filter the recipient email list for a digest before validation.
	 *
	 * @param string[] $emails Recipient email addresses gathered so far.
	 * @param array    $d      The digest configuration.
	 */
	$emails = (array) apply_filters( 'edfgf_recipients', $emails, $d );

	$emails = array_values( array_unique( array_filter(
		array_map( 'trim', $emails ),
		static fn( $e ) => is_email( $e )
	) ) );

	return $emails;
}
// ════════════════════════════════════════════════════════════════
//  Filter rules saved by an add-on
// ════════════════════════════════════════════════════════════════
/**
 * Whether a digest has filter rules that nothing is applying right now.
 *
 * Rules are created and applied by the Pro add-on, but saved with the digest. If
 * the add-on is turned off the rules are still there, and sending anyway would
 * email people entries the rules were meant to leave out. Such a digest is held
 * until the add-on is back or the rules are removed in the editor.
 *
 * @param array $d The digest configuration.
 */
function edfgf_has_unapplied_rules( array $d ): bool {
	$has_rules = false;
	foreach ( (array) ( $d['form_ids'] ?? [] ) as $fid ) {
		if ( ! empty( $d['filters'][ (string) $fid ]['rules'] ) ) {
			$has_rules = true;
			break;
		}
	}
	if ( ! $has_rules ) {
		return false;
	}

	/**
	 * Filter whether something is applying saved filter rules on this site. Return
	 * true if your own code applies them through 'edfgf_run_entries'.
	 *
	 * @param bool  $applied Default: whether the Pro add-on's filter is in place.
	 * @param array $d       The digest configuration.
	 */
	return ! apply_filters( 'edfgf_rules_applied', false !== has_filter( 'edfgf_run_entries', 'edfgfp_filter_run_entries' ), $d );
}
// ════════════════════════════════════════════════════════════════
//  Gravity Forms date criteria
// ════════════════════════════════════════════════════════════════
/**
 * Convert a UTC datetime string to the format Gravity Forms expects in the
 * 'start_date' / 'end_date' search criteria.
 *
 * GFAPI reads those two values in the SITE timezone and converts them to UTC
 * itself before comparing them with the stored (UTC) date_created. Passing a UTC
 * string would shift the window by the site's UTC offset, so entries near its
 * edges would be missed or reported late. The digest keeps its window in UTC
 * everywhere else and converts only at the point of the query.
 *
 * @param string $utc UTC 'Y-m-d H:i:s'.
 * @return string The same moment as 'Y-m-d H:i:s' in the site timezone.
 */
function edfgf_gf_search_date( string $utc ): string {
	return get_date_from_gmt( $utc, 'Y-m-d H:i:s' );
}
/**
 * Fetch a form's entries for a search, a page at a time.
 *
 * @param int   $form_id     Gravity Forms form ID.
 * @param array $search      GFAPI search criteria.
 * @param int   $max_entries Stop after this many, to protect the site's memory.
 *                           The newest entries are kept.
 * @return array|WP_Error Entries, newest first, or the error Gravity Forms gave.
 */
function edfgf_fetch_entries( int $form_id, array $search, int $max_entries ) {
	$entries = [];
	$offset  = 0;
	do {
		$size  = min( 2000, $max_entries - $offset );
		$batch = GFAPI::get_entries( $form_id, $search, null, [ 'offset' => $offset, 'page_size' => $size ] );
		if ( is_wp_error( $batch ) ) {
			return $batch;
		}
		$batch   = is_array( $batch ) ? $batch : [];
		$entries = array_merge( $entries, $batch );
		$offset += $size;
	} while ( count( $batch ) === $size && $offset < $max_entries );
	return $entries;
}
// ════════════════════════════════════════════════════════════════
//  Main run
// ════════════════════════════════════════════════════════════════
function edfgf_run_all_active(): void {
	foreach ( array_keys( edfgf_active_digests() ) as $id ) {
		edfgf_run_digest( (string) $id );
	}
}

/**
 * Build and send one digest.
 *
 * @param string $digest_id Digest id.
 * @param string $mode      'recurring' (a scheduled send starts where
 *                          the last successful one ended; Send Now and test sends
 *                          use a rolling window) or 'once'
 *                          (the digest's configured one-time lookback window).
 * @param array  $args      Optional. {
 *     @type string[] $override_to Recipient address(es) to use instead of the
 *                                 digest's configured list - a test/preview send
 *                                 that never contacts the real recipients.
 *     @type string   $context     Log context: 'scheduled' | 'one-time' |
 *                                 'manual' | 'test'. Defaults based on $mode.
 *     @type bool     $is_retry    A second try at a monthly digest: only for people
 *                                 who haven't received it yet.
 * }
 * @return array{status:string,error:string,sent:int,total:int} Status is the log
 *               status ('sent', 'failed', 'skipped' or 'no_recipients'), or
 *               'sending' if WP-Cron will send the rest of a long list.
 */
function edfgf_run_digest( string $digest_id, string $mode = 'recurring', array $args = [] ): array {
	$d = edfgf_get_digest( $digest_id );
	if ( ! $d ) {
		return [ 'status' => 'failed', 'error' => __( 'Digest not found.', 'entry-digest-for-gravity-forms' ), 'sent' => 0, 'total' => 0 ];
	}

	// A test send overrides the recipient list and always delivers (so the tester
	// sees the result even during a quiet period).
	$is_test = ! empty( $args['override_to'] );
	$context = (string) ( $args['context'] ?? ( 'once' === $mode ? 'one-time' : 'scheduled' ) );

	// Everything needed to send this digest, or to carry on with it later.
	$run = [
		'digest_id'    => $digest_id,
		'mode'         => $mode,
		'context'      => $context,
		'is_test'      => $is_test,
		'label'        => (string) ( $d['label'] ?? '' ),
		// Whether this run uses and moves the digest's progress marker.
		'tracks'       => ( 'recurring' === $mode && 'scheduled' === $context && ! $is_test && edfgf_is_recurring( $d ) ),
		'end_date'     => '',    // UTC 'Y-m-d H:i:s'.
		'next_start'   => 0,     // Where the next scheduled run should start.
		'todo'         => [],    // Email => start of that person's period (Unix time).
		'failed'       => [],    // Emails that could not be sent.
		'to'           => '',    // Everyone, for the log.
		'total'        => 0,     // How many people that is.
		'sent'         => 0,
		'count'        => 0,     // Entries, for the log.
		'error'        => '',
		'query_failed' => false,
		'query_error'  => '',
		'started'      => false,
		'stalls'       => 0,     // Times it was picked up without sending anything.
	];

	$problem = edfgf_blocking_problem( $d );
	if ( '' !== $problem ) {
		return edfgf_finish_run( $run, 'failed', $problem );
	}

	// Clicking Send Now again shouldn't send second copies. If the last one is still
	// going, say so; if it was left unfinished today, carry on with it.
	$unfinished = edfgf_get_runs()[ edfgf_run_key( $run ) ] ?? null;
	if ( 'manual' === $context && $unfinished && time() - strtotime( $unfinished['end_date'] . ' UTC' ) < DAY_IN_SECONDS ) {
		return edfgf_run_is_busy( $unfinished )
			? [ 'status' => 'sending', 'error' => '', 'sent' => $unfinished['sent'], 'total' => $unfinished['total'] ]
			: edfgf_deliver( $unfinished, $d );
	}

	$recipients = [];
	foreach ( $is_test ? (array) $args['override_to'] : edfgf_resolve_recipients( $d ) as $email ) {
		$email = trim( (string) $email );
		// The same address in different capitals is one person.
		if ( is_email( $email ) && ! isset( $recipients[ strtolower( $email ) ] ) ) {
			$recipients[ strtolower( $email ) ] = $email;
		}
	}
	$recipients = array_values( $recipients );
	if ( empty( $recipients ) ) {
		return edfgf_finish_run( $run, 'no_recipients', 'no_recipients' );
	}
	$run['to']    = implode( ', ', $recipients );
	$run['total'] = count( $recipients );

	// Reporting window. A scheduled run starts where the last successful one
	// ended and stops at the last full second, so consecutive periods neither
	// overlap nor leave a gap. Send Now and test sends use a rolling window
	// (1, 7 or 30 days). A one-time send uses its configured
	// lookback; a lookback of 0 means "everything up to now" (no lower bound).
	$now             = time();
	$run['end_date'] = gmdate( 'Y-m-d H:i:s', $run['tracks'] ? $now - 1 : $now );
	if ( 'once' === $mode ) {
		$lookback = max( 0, (int) ( $d['onetime_lookback_days'] ?? 0 ) );
		$start    = ( $lookback > 0 ) ? $now - $lookback * DAY_IN_SECONDS : strtotime( '2000-01-01 00:00:00 UTC' );
	} elseif ( $run['tracks'] ) {
		$start = edfgf_scheduled_start( $digest_id, $d, $now );
	} else {
		$start = $now - edfgf_period_length( $d );
	}

	// A monthly digest stops at the time it was due, however late WordPress runs it,
	// so that one sent at midnight on the 1st covers exactly one calendar month.
	$due      = $run['tracks'] ? edfgf_monthly_due( $d ) : 0;
	$is_retry = ! empty( $args['is_retry'] );
	if ( $due && $due < $now && ( $due > $start || $is_retry ) ) {
		$run['end_date'] = gmdate( 'Y-m-d H:i:s', $due - 1 );
	}

	// Gravity Forms converts the end date back from site time, which can land an
	// hour early when the clocks go back, so go by what it will really search.
	$run['next_start'] = min( $now, strtotime( get_gmt_from_date( edfgf_gf_search_date( $run['end_date'] ) ) . ' UTC' ) + 1 );

	$run['todo'] = $run['tracks']
		? edfgf_recipient_starts( $digest_id, $recipients, $start )
		: array_fill_keys( $recipients, $start );

	if ( $is_retry ) {
		$run['todo'] = array_filter( $run['todo'], static fn( $from ) => $from < $due );
		if ( ! $run['todo'] ) {
			return [ 'status' => 'skipped', 'error' => '', 'sent' => 0, 'total' => 0 ];
		}
		$run['to']    = implode( ', ', array_keys( $run['todo'] ) );
		$run['total'] = count( $run['todo'] );
	}

	return edfgf_deliver( $run, $d );
}

/**
 * A reason this digest must not be sent at all right now, or ''.
 */
function edfgf_blocking_problem( array $d ): string {
	if ( ! class_exists( 'GFAPI' ) ) {
		return 'no_gf';
	}
	// Never send a digest whose filter rules aren't being applied.
	return edfgf_has_unapplied_rules( $d ) ? 'rules_inactive' : '';
}
// ════════════════════════════════════════════════════════════════
//  Live entry-count preview (admin editor)
// ════════════════════════════════════════════════════════════════
/**
 * Count active entries that would currently be included, per form, using the
 * same rolling window as Send Now (daily = 24h, weekly = 7 days, monthly = 30 days).
 *
 * Add-ons that filter entries can adjust these counts via the
 * 'edfgf_count_entries_for' filter on the returned array.
 *
 * @param int[]  $form_ids  Selected form IDs.
 * @param string $frequency 'daily' | 'weekly' | 'monthly'.
 *
 * @return array{per_form: array<string,int>, total: int, days_back: int, window: string}
 */
function edfgf_count_entries_for( array $form_ids, string $frequency, ?int $days_back_override = null ): array {
	$end_date = gmdate( 'Y-m-d H:i:s' );

	// A non-null override drives a one-time-style window: N days back, or
	// "everything up to now" when 0.
	if ( null !== $days_back_override ) {
		$days_back  = max( 0, $days_back_override );
		$start_date = ( $days_back > 0 )
			? gmdate( 'Y-m-d H:i:s', strtotime( '-' . $days_back . ' days' ) )
			: '2000-01-01 00:00:00';
		$window = ( $days_back > 0 )
			/* translators: %d: number of days in the lookback window. */
			? sprintf( _n( 'past %d day', 'past %d days', $days_back, 'entry-digest-for-gravity-forms' ), $days_back )
			: __( 'whole history', 'entry-digest-for-gravity-forms' );
	} else {
		$days_back  = (int) ( edfgf_period_length( [ 'frequency' => $frequency ] ) / DAY_IN_SECONDS );
		$start_date = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $days_back . ' days' ) );
		$window     = edfgf_window_label( $frequency );
	}
	$search = [
		'status'     => 'active',
		'start_date' => edfgf_gf_search_date( $start_date ),
		'end_date'   => edfgf_gf_search_date( $end_date ),
	];

	$per_form = [];
	$total    = 0;
	foreach ( $form_ids as $fid ) {
		$fid = (int) $fid;

		// get_entry_count() was added in GF 2.8; fall back for older installs.
		if ( method_exists( 'GFAPI', 'get_entry_count' ) ) {
			$count = (int) GFAPI::get_entry_count( $fid, $search );
		} else {
			$entries = GFAPI::get_entries( $fid, $search, null, [ 'offset' => 0, 'page_size' => 2000 ] );
			$count   = is_array( $entries ) ? count( $entries ) : 0;
		}

		$per_form[ (string) $fid ] = $count;
		$total                    += $count;
	}

	return [
		'per_form'  => $per_form,
		'total'     => $total,
		'days_back' => $days_back,
		'window'    => $window,
	];
}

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
 * @param string $mode      'recurring' (daily/weekly: a scheduled send starts where
 *                          the last successful one ended; Send Now and test sends
 *                          use a rolling window) or 'once'
 *                          (the digest's configured one-time lookback window).
 * @param array  $args      Optional. {
 *     @type string[] $override_to Recipient address(es) to use instead of the
 *                                 digest's configured list - a test/preview send
 *                                 that never contacts the real recipients.
 *     @type string   $context     Log context: 'scheduled' | 'one-time' |
 *                                 'manual' | 'test'. Defaults based on $mode.
 * }
 * @return array{status:string,error:string} The log status ('sent', 'failed',
 *                                           'skipped' or 'no_recipients'), and
 *                                           what went wrong, if anything.
 */
function edfgf_run_digest( string $digest_id, string $mode = 'recurring', array $args = [] ): array {
	$d = edfgf_get_digest( $digest_id );
	if ( ! $d ) {
		return [ 'status' => 'failed', 'error' => __( 'Digest not found.', 'entry-digest-for-gravity-forms' ) ];
	}

	// A test send overrides the recipient list and always delivers (so the tester
	// sees the result even during a quiet period).
	$is_test = ! empty( $args['override_to'] );
	$context = (string) ( $args['context'] ?? ( 'once' === $mode ? 'one-time' : 'scheduled' ) );
	$label   = (string) ( $d['label'] ?? '' );

	$form_ids = (array) $d['form_ids'];

	// Every way out of this function goes through here: log the run, then record
	// or clear the failure. Only unattended sends are recorded, because nobody is
	// there to see the result.
	$finish = static function ( string $status, int $count, string $to, string $reason = '', string $detail = '' ) use ( $digest_id, $mode, $label, $context, $is_test ): array {
		$error = '' !== $reason ? edfgf_failure_text( $reason, $detail ) : '';
		edfgf_log_record( [
			'digest_id'  => $digest_id,
			'label'      => $label,
			'count'      => $count,
			'recipients' => $to,
			'status'     => $status,
			'context'    => $context,
			'error'      => $error,
		] );
		if ( ! $is_test ) {
			if ( '' === $reason && ( 'sent' === $status || 'manual' !== $context ) ) {
				edfgf_clear_failure( $digest_id, $mode );
			} elseif ( '' !== $reason && 'manual' !== $context ) {
				edfgf_record_failure( $digest_id, $mode, $label, $reason, $detail );
			}
		}
		return [ 'status' => $status, 'error' => $error ];
	};

	if ( ! class_exists( 'GFAPI' ) ) {
		return $finish( 'failed', 0, '', 'no_gf' );
	}

	// Never send a digest whose filter rules aren't being applied.
	if ( edfgf_has_unapplied_rules( $d ) ) {
		return $finish( 'failed', 0, '', 'rules_inactive' );
	}

	if ( $is_test ) {
		$recipients = array_values( array_unique( array_filter(
			array_map( 'trim', (array) $args['override_to'] ),
			static fn( $e ) => is_email( $e )
		) ) );
	} else {
		$recipients = edfgf_resolve_recipients( $d );
	}
	if ( empty( $recipients ) ) {
		return $finish( 'no_recipients', 0, '', 'no_recipients' );
	}
	$to      = implode( ', ', $recipients );
	$subject = ! empty( $d['email_subject'] ) ? $d['email_subject'] : __( 'Your Gravity Forms entry digest', 'entry-digest-for-gravity-forms' );
	if ( $is_test ) {
		/* translators: %s: the digest's email subject. Prefixed onto a test send. */
		$subject = sprintf( __( '[Test] %s', 'entry-digest-for-gravity-forms' ), $subject );
	}

	// Reporting window. A scheduled run starts where the last successful one
	// ended and stops at the last full second, so consecutive periods neither
	// overlap nor leave a gap. Send Now and test sends use the rolling daily
	// (1 day) / weekly (7 days) window. A one-time send uses its configured
	// lookback; a lookback of 0 means "everything up to now" (no lower bound).
	$now             = time();
	$tracks_progress = ( 'recurring' === $mode && 'scheduled' === $context && ! $is_test && edfgf_is_recurring( $d ) );
	$end_date        = gmdate( 'Y-m-d H:i:s', $tracks_progress ? $now - 1 : $now );
	if ( 'once' === $mode ) {
		$lookback   = max( 0, (int) ( $d['onetime_lookback_days'] ?? 0 ) );
		$start_date = ( $lookback > 0 )
			? gmdate( 'Y-m-d H:i:s', strtotime( '-' . $lookback . ' days' ) )
			: '2000-01-01 00:00:00';
	} elseif ( $tracks_progress ) {
		$start_date = gmdate( 'Y-m-d H:i:s', edfgf_scheduled_start( $digest_id, $d, $now ) );
	} else {
		$days_back  = ( 'daily' === $d['frequency'] ) ? 1 : 7;
		$start_date = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $days_back . ' days' ) );
	}

	$search_criteria = [
		'status'     => 'active',
		'start_date' => edfgf_gf_search_date( $start_date ),
		'end_date'   => edfgf_gf_search_date( $end_date ),
	];

	// Where the next scheduled run should start. Gravity Forms converts the end
	// date back from site time, which can land an hour early when the clocks go
	// back, so go by what it will really search.
	$next_start = min( $now, strtotime( get_gmt_from_date( $search_criteria['end_date'] ) . ' UTC' ) + 1 );

	/**
	 * Filter the most entries a daily or weekly digest reads per form in one run.
	 *
	 * @param int   $max_entries Default 10000.
	 * @param array $d           The digest configuration.
	 */
	$max_entries = ( 'once' === $mode ) ? 2000 : max( 1, (int) apply_filters( 'edfgf_max_entries_per_form', 10000, $d ) );

	// Build per-form sections.
	$sections     = [];
	$total_count  = 0;
	$query_failed = false;
	$query_error  = '';
	foreach ( $form_ids as $fid ) {
		$fid  = (int) $fid;
		$form = GFAPI::get_form( $fid );
		if ( ! $form ) {
			continue;
		}

		$entries = edfgf_fetch_entries( $fid, $search_criteria, $max_entries );
		if ( is_wp_error( $entries ) ) {
			// Send the other forms, but don't count this period as reported.
			$query_failed = true;
			$query_error  = edfgf_clean_error( $entries->get_error_message() );
			continue;
		}

		/**
		 * Filter the entries collected for one form before they are rendered.
		 *
		 * Add-ons use this to apply conditional filtering rules. Core returns the
		 * entries unchanged.
		 *
		 * @param array  $entries The entries fetched for this form.
		 * @param array  $d       The digest configuration.
		 * @param int    $fid     The Gravity Forms form ID.
		 */
		$entries = (array) apply_filters( 'edfgf_run_entries', $entries, $d, $fid );

		$field_map = edfgf_filter_field_map(
			edfgf_build_field_map( $form ),
			(array) ( $d['fields'][ (string) $fid ] ?? [] )
		);

		$sections[] = [
			'form'      => $form,
			'entries'   => $entries,
			'field_map' => $field_map,
			'count'     => count( $entries ),
		];
		$total_count += count( $entries );
	}

	if ( empty( $sections ) ) {
		return $finish( 'failed', 0, $to, $query_failed ? 'unreadable' : 'no_forms', $query_error );
	}

	// Graceful when quiet: by default a 0-entry period still sends a tidy
	// "no new entries" note (never radio silence). Sites that prefer silence
	// can opt out per digest by setting quiet_behavior to 'skip'. A test send
	// always delivers so the tester can see exactly what recipients would get.
	if ( 0 === $total_count && 'skip' === ( $d['quiet_behavior'] ?? 'send' ) && ! $is_test ) {
		if ( $tracks_progress && ! $query_failed ) {
			edfgf_set_progress( $digest_id, $next_start );
		}
		return $finish( 'skipped', 0, $to, $query_failed ? 'partial' : '', $query_error );
	}

	// Compose HTML.
	$html = edfgf_build_digest_html( $sections, $d, $total_count, $start_date, $end_date, $mode );

	/**
	 * Filter the list of file paths to attach to the digest email.
	 *
	 * Add-ons use this to attach CSV/XLSX exports of the period's entries and are
	 * responsible for generating the files. Core attaches nothing. Returned paths
	 * are deleted after the message is sent, so add-ons should return temporary
	 * files.
	 *
	 * @param string[] $attachments Absolute file paths to attach.
	 * @param array    $sections    Per-form section data for this run.
	 * @param array    $d           The digest configuration.
	 * @param int      $total_count Total entries across all sections.
	 */
	$attachments = ( $total_count > 0 )
		? (array) apply_filters( 'edfgf_attachments', [], $sections, $d, $total_count )
		: [];
	$tmp_files   = $attachments;

	// Plain-text fallback: build a text version and attach it as the PHPMailer
	// AltBody so the message goes out as multipart/alternative (HTML + text).
	// This improves deliverability and accessibility. The hook is added only for
	// this send and removed immediately after, so it never affects other mail.
	$text_body = edfgf_build_digest_text( $sections, $d, $total_count, $start_date, $end_date, $mode );
	$set_alt   = static function ( $phpmailer ) use ( $text_body ) {
		if ( '' !== $text_body ) {
			$phpmailer->AltBody = $text_body;
		}
	};
	add_action( 'phpmailer_init', $set_alt );

	// Keep the mailer's own explanation if this send fails.
	$mail_error = '';
	$on_failure = static function ( $wp_error ) use ( &$mail_error ) {
		if ( is_wp_error( $wp_error ) ) {
			$mail_error = edfgf_clean_error( $wp_error->get_error_message() );
		}
	};
	add_action( 'wp_mail_failed', $on_failure );

	$sent = wp_mail(
		$to,
		$subject,
		$html,
		array_filter( [
			'Content-Type: text/html; charset=UTF-8',
			// Reply-To: only added when a valid address is configured for this digest.
			( is_email( $d['reply_to'] ?? '' ) ? 'Reply-To: ' . sanitize_email( $d['reply_to'] ) : '' ),
		] ),
		$attachments
	);

	remove_action( 'phpmailer_init', $set_alt );
	remove_action( 'wp_mail_failed', $on_failure );

	// Move the marker only once the email is on its way. If anything went wrong,
	// the next run starts from the same place and includes these entries.
	if ( $sent && $tracks_progress && ! $query_failed ) {
		edfgf_set_progress( $digest_id, $next_start );
	}

	foreach ( $tmp_files as $f ) {
		if ( $f && file_exists( $f ) ) {
			wp_delete_file( $f );
		}
	}

	if ( ! $sent ) {
		return $finish( 'failed', $total_count, $to, 'mail', $mail_error );
	}
	return $finish( 'sent', $total_count, $to, $query_failed ? 'partial' : '', $query_error );
}
// ════════════════════════════════════════════════════════════════
//  Live entry-count preview (admin editor)
// ════════════════════════════════════════════════════════════════
/**
 * Count active entries that would currently be included, per form, using the
 * same rolling window as Send Now (daily = 24h, weekly = 7 days).
 *
 * Add-ons that filter entries can adjust these counts via the
 * 'edfgf_count_entries_for' filter on the returned array.
 *
 * @param int[]  $form_ids  Selected form IDs.
 * @param string $frequency 'daily' | 'weekly'.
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
		$days_back  = ( 'daily' === $frequency ) ? 1 : 7;
		$start_date = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $days_back . ' days' ) );
		$window     = ( 1 === $days_back )
			? __( 'past 24 hours', 'entry-digest-for-gravity-forms' )
			: __( 'past 7 days', 'entry-digest-for-gravity-forms' );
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

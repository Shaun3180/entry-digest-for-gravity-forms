<?php
defined( 'ABSPATH' ) || exit;

// ════════════════════════════════════════════════════════════════
//  Delivery - one private copy per recipient
// ════════════════════════════════════════════════════════════════
/**
 * Every recipient gets their own email, so nobody sees anyone else's address.
 *
 * That means one run can partly succeed, or be cut off halfway through a long
 * list. Two records keep it straight:
 *
 *   • "Received" (scheduled digests only) holds, per person, the first second
 *     they have not been sent yet. Someone whose copy failed keeps their old
 *     time, so their next digest reaches back further while everyone else gets
 *     the normal one. Nobody misses entries and nobody gets them twice.
 *   • A "run" is a send in progress: who is left, who failed. A long list is sent
 *     in batches, and a run that was cut off is picked up by WP-Cron.
 */

define( 'EDFGF_RECEIVED_OPTION_KEY', 'edfgf_received' );
define( 'EDFGF_RUNS_OPTION_KEY', 'edfgf_runs' );
define( 'EDFGF_CONTINUE_HOOK', 'edfgf_continue_send' );

// ── Who has received what ────────────────────────────────────────

/**
 * @return array<string,array<string,int>> Digest id => [ lowercase email => Unix time ].
 */
function edfgf_get_received(): array {
	$received = get_option( EDFGF_RECEIVED_OPTION_KEY, [] );
	return is_array( $received ) ? $received : [];
}

/**
 * Where each recipient's period starts in a scheduled run.
 *
 * @param string[] $recipients Email addresses.
 * @param int      $start      Normal start, for anyone who is up to date.
 * @return array<string,int> Email => Unix time.
 */
function edfgf_recipient_starts( string $digest_id, array $recipients, int $start ): array {
	$received = edfgf_get_received()[ $digest_id ] ?? [];

	// An address that was failing and has now been replaced (a corrected typo,
	// say) still owes someone its entries, so new recipients start from there.
	$new_start = $start;
	$current   = array_map( 'strtolower', $recipients );
	foreach ( $received as $email => $time ) {
		if ( ! in_array( (string) $email, $current, true ) ) {
			$new_start = min( $new_start, (int) $time );
		}
	}

	$starts = [];
	foreach ( $recipients as $email ) {
		$time             = $received[ strtolower( $email ) ] ?? $new_start;
		$starts[ $email ] = min( $start, (int) $time );
	}
	return $starts;
}

/**
 * Record that a recipient is up to date.
 */
function edfgf_mark_received( string $digest_id, string $email, int $time ): void {
	$received = edfgf_get_received();
	$email    = strtolower( $email );
	// Gone if the digest was paused or deleted while it was being sent.
	if ( isset( $received[ $digest_id ][ $email ] ) ) {
		$received[ $digest_id ][ $email ] = $time;
		update_option( EDFGF_RECEIVED_OPTION_KEY, $received, false );
	}
}

// ── Runs in progress ─────────────────────────────────────────────

/**
 * @return array<string,array> Run key => run. See edfgf_run_digest() for its contents.
 */
function edfgf_get_runs(): array {
	$runs = get_option( EDFGF_RUNS_OPTION_KEY, [] );
	return is_array( $runs ) ? $runs : [];
}

function edfgf_run_key( array $run ): string {
	return $run['digest_id'] . '|' . $run['context'];
}

/**
 * Save a run so it can be continued. Test sends are never saved.
 *
 * @param bool $busy False when this request is done with it for now.
 */
function edfgf_save_run( array $run, bool $busy = true ): void {
	if ( $run['is_test'] ) {
		return;
	}
	$run['beat']                   = $busy ? time() : 0;
	$runs                          = edfgf_get_runs();
	$runs[ edfgf_run_key( $run ) ] = $run;
	update_option( EDFGF_RUNS_OPTION_KEY, $runs, false );
}

function edfgf_delete_run( string $key ): void {
	$runs = edfgf_get_runs();
	if ( isset( $runs[ $key ] ) ) {
		unset( $runs[ $key ] );
		update_option( EDFGF_RUNS_OPTION_KEY, $runs, false );
	}
	wp_clear_scheduled_hook( EDFGF_CONTINUE_HOOK, [ $key ] );
}

function edfgf_schedule_continue( string $key, int $timestamp ): void {
	// Clear first: WordPress ignores a second identical event within ten minutes.
	wp_clear_scheduled_hook( EDFGF_CONTINUE_HOOK, [ $key ] );
	wp_schedule_single_event( $timestamp, EDFGF_CONTINUE_HOOK, [ $key ] );
}

/**
 * Whether another request is sending this run right now. Allows for the mailer's
 * own five-minute connection timeout before deciding a run was cut off.
 */
function edfgf_run_is_busy( array $run ): bool {
	return time() - (int) ( $run['beat'] ?? 0 ) < 6 * MINUTE_IN_SECONDS;
}

add_action( EDFGF_CONTINUE_HOOK, 'edfgf_continue_send' );

/**
 * Cron: carry on with a run that ran out of time or was cut off.
 */
function edfgf_continue_send( $key ): void {
	$key = (string) $key;
	$run = edfgf_get_runs()[ $key ] ?? null;
	if ( ! $run ) {
		return;
	}
	if ( edfgf_run_is_busy( $run ) ) {
		edfgf_schedule_continue( $key, time() + 10 * MINUTE_IN_SECONDS );
		return;
	}

	$d = edfgf_get_digest( $run['digest_id'] );
	if ( ! $d || ( 'scheduled' === $run['context'] && ! empty( $d['paused'] ) ) ) {
		edfgf_delete_run( $key );
		return;
	}

	$problem = edfgf_blocking_problem( $d );
	++$run['stalls'];
	if ( '' !== $problem || $run['stalls'] > 3 ) {
		// Give up on whoever is left. Scheduled recipients are caught up next time.
		$run['failed'] = array_merge( $run['failed'], array_map( 'strval', array_keys( $run['todo'] ) ) );
		$run['todo']   = [];
		$run['error']  = '' !== $problem
			? edfgf_failure_text( $problem )
			: __( 'Sending stopped partway several times.', 'entry-digest-for-gravity-forms' );
	}
	edfgf_deliver( $run, $d );
}

// ── Sending ──────────────────────────────────────────────────────

/**
 * Send a run, or as much of it as fits in the time allowed.
 *
 * @param array $run See edfgf_run_digest().
 * @param array $d   The digest configuration.
 * @return array{status:string,error:string,sent:int,total:int}
 */
function edfgf_deliver( array $run, array $d ): array {
	$key = edfgf_run_key( $run );
	if ( $run['started'] ) {
		// A continued run. If this request is cut off too, try again later.
		edfgf_save_run( $run );
		edfgf_schedule_continue( $key, time() + 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Filter how many seconds one request may spend sending before the rest of the
	 * list is handed to WP-Cron.
	 *
	 * @param int $seconds Default 120 in cron or WP-CLI, 20 when someone is waiting.
	 */
	$unattended = wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	$deadline   = time() + (int) apply_filters( 'edfgf_send_time_limit', $unattended ? 120 : 20 );
	$attempted  = 0;

	// People with the same start get the same email. Up-to-date people first.
	$groups = [];
	foreach ( $run['todo'] as $email => $start ) {
		$groups[ $start ][] = (string) $email;
	}
	krsort( $groups );

	foreach ( $groups as $start => $emails ) {
		$start_date = gmdate( 'Y-m-d H:i:s', (int) $start );
		$period     = edfgf_collect_period( $d, $run['mode'], $start_date, $run['end_date'] );

		if ( empty( $period['sections'] ) ) {
			$problem = $period['query_failed'] ? 'unreadable' : 'no_forms';
			if ( ! $run['started'] ) {
				// Nothing has been sent or recorded, so the next run starts from
				// the same place.
				return edfgf_finish_run( $run, 'failed', $problem, $period['query_error'] );
			}
			$run['failed'] = array_merge( $run['failed'], $emails );
			$run['error']  = edfgf_failure_text( $problem, $period['query_error'] );
			$run['todo']   = array_diff_key( $run['todo'], array_flip( $emails ) );
			continue;
		}

		$run['count'] = max( $run['count'], $period['count'] );
		if ( $period['query_failed'] ) {
			$run['query_failed'] = true;
			$run['query_error']  = $period['query_error'];
		}

		if ( ! $run['started'] ) {
			// If a form couldn't be read, don't count this period as reported.
			$run['tracks'] = $run['tracks'] && ! $period['query_failed'];
			if ( $run['tracks'] ) {
				// Everyone is behind until their own copy goes out. Written before
				// the marker moves, so being cut off in between loses nothing.
				$received                      = edfgf_get_received();
				$received[ $run['digest_id'] ] = array_change_key_case( $run['todo'] );
				update_option( EDFGF_RECEIVED_OPTION_KEY, $received, false );
				edfgf_set_progress( $run['digest_id'], $run['next_start'] );
			}
			$run['started'] = true;
			if ( ! $run['is_test'] ) {
				edfgf_save_run( $run );
				edfgf_schedule_continue( $key, time() + 10 * MINUTE_IN_SECONDS );
			}
		}
		$up_to_date = $run['tracks'] && ! $period['query_failed'];

		// Graceful when quiet: by default a 0-entry period still sends a tidy "no
		// new entries" note (never radio silence). Sites that prefer silence can
		// opt out per digest by setting quiet_behavior to 'skip'. A test send always
		// delivers so the tester can see exactly what recipients would get.
		if ( 0 === $period['count'] && 'skip' === ( $d['quiet_behavior'] ?? 'send' ) && ! $run['is_test'] ) {
			foreach ( $emails as $email ) {
				unset( $run['todo'][ $email ] );
				if ( $up_to_date ) {
					edfgf_mark_received( $run['digest_id'], $email, $run['next_start'] );
				}
			}
			continue;
		}

		$message = edfgf_build_message( $d, $run, $period, $start_date );
		foreach ( $emails as $email ) {
			if ( $attempted > 0 && time() >= $deadline ) {
				edfgf_delete_files( $message['attachments'] );
				edfgf_save_run( $run, false );
				edfgf_schedule_continue( $key, time() );
				return [ 'status' => 'sending', 'error' => '', 'sent' => $run['sent'], 'total' => $run['total'] ];
			}

			// Count it as failed until it succeeds. If sending crashes on one
			// address, the run then moves past it instead of crashing again.
			unset( $run['todo'][ $email ] );
			$run['failed'][] = $email;
			$run['stalls']   = 0;
			edfgf_save_run( $run );

			$error = '';
			++$attempted;
			if ( edfgf_send_message( $email, $message, $error ) ) {
				array_pop( $run['failed'] );
				++$run['sent'];
				if ( $up_to_date ) {
					edfgf_mark_received( $run['digest_id'], $email, $run['next_start'] );
				}
			} else {
				$run['error'] = $error;
			}
			edfgf_save_run( $run );
		}
		edfgf_delete_files( $message['attachments'] );
	}

	if ( $run['failed'] && $run['sent'] > 0 ) {
		return edfgf_finish_run( $run, 'sent', 'some_failed', edfgf_describe_failed( $run ) );
	}
	if ( $run['failed'] ) {
		return edfgf_finish_run( $run, 'failed', 'mail', $run['error'] );
	}
	return edfgf_finish_run( $run, $run['sent'] > 0 ? 'sent' : 'skipped', $run['query_failed'] ? 'partial' : '', $run['query_error'] );
}

/**
 * Who missed out and why, e.g. "a@example.com, b@example.com. SMTP connect() failed."
 */
function edfgf_describe_failed( array $run ): string {
	$text = implode( ', ', array_slice( $run['failed'], 0, 5 ) );
	$more = count( $run['failed'] ) - 5;
	if ( $more > 0 ) {
		/* translators: 1: list of email addresses; 2: how many more. */
		$text = sprintf( __( '%1$s and %2$d more', 'entry-digest-for-gravity-forms' ), $text, $more );
	}
	return '' !== $run['error'] ? $text . '. ' . $run['error'] : $text;
}

/**
 * Log a finished run, then record or clear its failure. Only unattended sends are
 * recorded, because nobody is there to see the result.
 *
 * @return array{status:string,error:string,sent:int,total:int}
 */
function edfgf_finish_run( array $run, string $status, string $reason = '', string $detail = '' ): array {
	$error = '' !== $reason ? edfgf_failure_text( $reason, $detail ) : '';
	edfgf_log_record( [
		'digest_id'  => $run['digest_id'],
		'label'      => $run['label'],
		'count'      => $run['count'],
		'recipients' => $run['to'],
		'status'     => $status,
		'context'    => $run['context'],
		'error'      => $error,
	] );
	if ( ! $run['is_test'] ) {
		edfgf_delete_run( edfgf_run_key( $run ) );
		if ( '' === $reason && ( 'sent' === $status || 'manual' !== $run['context'] ) ) {
			edfgf_clear_failure( $run['digest_id'], $run['mode'] );
		} elseif ( '' !== $reason && 'manual' !== $run['context'] ) {
			edfgf_record_failure( $run['digest_id'], $run['mode'], $run['label'], $reason, $detail );
			// Not when it went out without one form: a retry would send everyone another.
			if ( 'scheduled' === $run['context'] && 'partial' !== $reason ) {
				edfgf_schedule_retry( $run['digest_id'] );
			}
		}
	}
	return [ 'status' => $status, 'error' => $error, 'sent' => $run['sent'], 'total' => $run['total'] ];
}

/**
 * Read one period's entries for every form in a digest.
 *
 * @param string $start_date UTC 'Y-m-d H:i:s'.
 * @param string $end_date   UTC 'Y-m-d H:i:s'.
 * @return array{sections:array,count:int,query_failed:bool,query_error:string}
 */
function edfgf_collect_period( array $d, string $mode, string $start_date, string $end_date ): array {
	$search = [
		'status'     => 'active',
		'start_date' => edfgf_gf_search_date( $start_date ),
		'end_date'   => edfgf_gf_search_date( $end_date ),
	];

	/**
	 * Filter the most entries a repeating digest reads per form in one run.
	 *
	 * @param int   $max_entries Default 10000.
	 * @param array $d           The digest configuration.
	 */
	$max_entries = ( 'once' === $mode ) ? 2000 : max( 1, (int) apply_filters( 'edfgf_max_entries_per_form', 10000, $d ) );

	$period = [ 'sections' => [], 'count' => 0, 'query_failed' => false, 'query_error' => '' ];
	foreach ( (array) $d['form_ids'] as $fid ) {
		$fid  = (int) $fid;
		$form = GFAPI::get_form( $fid );
		if ( ! $form ) {
			continue;
		}

		$entries = edfgf_fetch_entries( $fid, $search, $max_entries );
		if ( is_wp_error( $entries ) ) {
			// Send the other forms.
			$period['query_failed'] = true;
			$period['query_error']  = edfgf_clean_error( $entries->get_error_message() );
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

		$period['sections'][] = [
			'form'      => $form,
			'entries'   => $entries,
			'field_map' => edfgf_filter_field_map(
				edfgf_build_field_map( $form ),
				(array) ( $d['fields'][ (string) $fid ] ?? [] )
			),
			'count'     => count( $entries ),
		];
		$period['count'] += count( $entries );
	}
	return $period;
}

/**
 * Build the email for one period.
 *
 * @return array{subject:string,html:string,text:string,headers:string[],attachments:string[]}
 */
function edfgf_build_message( array $d, array $run, array $period, string $start_date ): array {
	$subject = ! empty( $d['email_subject'] ) ? $d['email_subject'] : __( 'Your Gravity Forms entry digest', 'entry-digest-for-gravity-forms' );
	if ( $run['is_test'] ) {
		/* translators: %s: the digest's email subject. Prefixed onto a test send. */
		$subject = sprintf( __( '[Test] %s', 'entry-digest-for-gravity-forms' ), $subject );
	}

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
	$attachments = ( $period['count'] > 0 )
		? (array) apply_filters( 'edfgf_attachments', [], $period['sections'], $d, $period['count'] )
		: [];

	return [
		'subject'     => $subject,
		'html'        => edfgf_build_digest_html( $period['sections'], $d, $period['count'], $start_date, $run['end_date'], $run['mode'] ),
		'text'        => edfgf_build_digest_text( $period['sections'], $d, $period['count'], $start_date, $run['end_date'], $run['mode'] ),
		'headers'     => array_filter( [
			'Content-Type: text/html; charset=UTF-8',
			// Reply-To: only added when a valid address is configured for this digest.
			( is_email( $d['reply_to'] ?? '' ) ? 'Reply-To: ' . sanitize_email( $d['reply_to'] ) : '' ),
		] ),
		'attachments' => $attachments,
	];
}

/**
 * Send one built message to one person.
 *
 * @param string $error Set to the mailer's explanation if the send fails.
 */
function edfgf_send_message( string $email, array $message, string &$error ): bool {
	// Plain-text fallback, attached as the PHPMailer AltBody so the message goes
	// out as multipart/alternative (HTML + text). This improves deliverability and
	// accessibility. The hooks are added only for this send and removed right
	// after, so they never affect other mail.
	$set_alt    = static function ( $phpmailer ) use ( $message ) {
		if ( '' !== $message['text'] ) {
			$phpmailer->AltBody = $message['text'];
		}
	};
	$on_failure = static function ( $wp_error ) use ( &$error ) {
		if ( is_wp_error( $wp_error ) ) {
			$error = edfgf_clean_error( $wp_error->get_error_message() );
		}
	};
	add_action( 'phpmailer_init', $set_alt );
	add_action( 'wp_mail_failed', $on_failure );
	$sent = wp_mail( $email, $message['subject'], $message['html'], $message['headers'], $message['attachments'] );
	remove_action( 'phpmailer_init', $set_alt );
	remove_action( 'wp_mail_failed', $on_failure );
	return (bool) $sent;
}

/**
 * Delete temporary attachment files.
 */
function edfgf_delete_files( array $files ): void {
	foreach ( $files as $f ) {
		if ( $f && file_exists( $f ) ) {
			wp_delete_file( $f );
		}
	}
}

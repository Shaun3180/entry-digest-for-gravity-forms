<?php
defined( 'ABSPATH' ) || exit;

/**
 * Sanitize + save one digest from $_POST.
 *
 * @return array{id:string,is_new:bool,saved:bool} The digest id, whether it is new, and
 *                                                 whether it was saved. It is not
 *                                                 saved when no form was chosen.
 */
function edfgf_handle_save(): array {
	// Nonce already verified by check_admin_referer() in menu.php before this function is called.
	// Sanitize early: every submitted value is run through sanitize_text_field() the moment it
	// is read - before any of it is used or handed to the edfgf_save_digest filter - and the
	// values are then further validated/coerced below (intval, sanitize_email, whitelists).
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified upstream in menu.php via check_admin_referer().
	$raw = map_deep( wp_unslash( (array) ( $_POST['edfgf_digest'] ?? [] ) ), 'sanitize_text_field' );

	$digests = edfgf_get_digests();
	$id      = sanitize_text_field( $raw['id'] ?? '' );
	$is_new  = ( '' === $id || ! isset( $digests[ $id ] ) );
	if ( $is_new ) {
		$id = edfgf_new_id();
	}

	$def = edfgf_digest_defaults();
	$d   = [ 'id' => $id ];

	// Pause state isn't an editor field - it's toggled from the list - so carry the
	// existing value through a save instead of letting it reset to the default.
	$d['paused'] = ! $is_new && ! empty( $digests[ $id ]['paused'] );

	$d['label']         = sanitize_text_field( $raw['label'] ?? $def['label'] ) ?: $def['label'];
	$d['email_subject'] = sanitize_text_field( $raw['email_subject'] ?? $def['email_subject'] ) ?: $def['email_subject'];

	// Reply-To: a single email address or empty (meaning "use the mailer default").
	$reply_to_raw  = sanitize_email( trim( (string) ( $raw['reply_to'] ?? '' ) ) );
	$d['reply_to'] = is_email( $reply_to_raw ) ? $reply_to_raw : '';

	// Recipients.
	$emails = array_values( array_filter(
		array_map( static function ( string $e ): string {
			$e = sanitize_email( trim( $e ) );
			return is_email( $e ) ? $e : '';
		}, explode( ',', (string) ( $raw['to_email'] ?? '' ) ) )
	) );
	$d['to_email'] = implode( ', ', $emails );

	// Forms - a digest can cover one or more forms (a free, core feature).
	$form_ids = array_values( array_unique( array_map( 'intval', (array) ( $raw['form_ids'] ?? [] ) ) ) );
	$form_ids = array_values( array_filter( $form_ids, static fn( $f ) => $f > 0 ) );
	if ( empty( $form_ids ) ) {
		// Never guess: picking a form for them could email the wrong entries.
		return [ 'id' => $id, 'is_new' => $is_new, 'saved' => false ];
	}
	$d['form_ids'] = $form_ids;

	// Schedule.
	$d['frequency'] = in_array( $raw['frequency'] ?? '', [ 'daily', 'weekly', 'monthly', 'none' ], true ) ? $raw['frequency'] : $def['frequency'];
	$valid_days     = [ 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ];
	$d['send_day']  = in_array( $raw['send_day'] ?? '', $valid_days, true ) ? $raw['send_day'] : $def['send_day'];
	$d['send_date'] = edfgf_clean_send_date( $raw['send_date'] ?? $def['send_date'] );
	$time           = sanitize_text_field( $raw['send_time'] ?? $def['send_time'] );
	$d['send_time'] = preg_match( '/^\d{2}:\d{2}$/', $time ) ? $time : $def['send_time'];

	// One-time send. The datetime-local field arrives as 'Y-m-d\TH:i'; we store
	// 'Y-m-d H:i'. Only keep it if it's a real, still-future moment.
	$d['onetime_at'] = '';
	$onetime_raw     = str_replace( 'T', ' ', sanitize_text_field( $raw['onetime_at'] ?? '' ) );
	if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $onetime_raw ) ) {
		$dt = DateTime::createFromFormat( 'Y-m-d H:i', $onetime_raw, wp_timezone() );
		if ( $dt && $dt->getTimestamp() > time() ) {
			$d['onetime_at'] = $onetime_raw;
		}
	}
	$d['onetime_lookback_days'] = max( 0, (int) ( $raw['onetime_lookback_days'] ?? 0 ) );

	// A digest must do something: with no recurring schedule and no pending
	// one-time date, fall back to weekly so it doesn't silently never send.
	if ( 'none' === $d['frequency'] && '' === $d['onetime_at'] ) {
		$d['frequency'] = 'weekly';
	}

	// Quiet-period behavior.
	$d['quiet_behavior'] = in_array( $raw['quiet_behavior'] ?? '', [ 'send', 'skip' ], true ) ? $raw['quiet_behavior'] : $def['quiet_behavior'];

	// Whether to link each entry row to the WP admin (checkbox: absent = off).
	$d['link_entries'] = ! empty( $raw['link_entries'] );

	// Whether to show the "Submitted" date column in the entry table (checkbox: absent = off).
	$d['show_date_column'] = ! empty( $raw['show_date_column'] );

	// Max entries shown in the email table. Blank = system cap (stored as null);
	// 0 = no table (summary only); a positive integer = cap at that many rows.
	$limit_raw = $raw['email_table_limit'] ?? '';
	$d['email_table_limit'] = ( '' === $limit_raw ) ? null : max( 0, (int) $limit_raw );

	// Per-form fields.
	$fields_in = (array) ( $raw['fields'] ?? [] );
	$fields    = [];
	foreach ( $form_ids as $fid ) {
		$sel = (array) ( $fields_in[ (string) $fid ] ?? [] );
		$sel = array_values( array_filter( array_map( static function ( $k ): string {
			return preg_match( '/^\d+(\.\d+)?$/', (string) $k ) ? (string) $k : '';
		}, $sel ) ) );
		if ( $sel ) {
			$fields[ (string) $fid ] = $sel;
		}
	}
	$d['fields'] = $fields;

	// Keep settings this form doesn't handle, such as those an add-on saved while
	// it was active. An active add-on sets its own values in the filter below.
	if ( ! $is_new ) {
		$d += $digests[ $id ];
	}

	// Offered in the editor only when nothing is applying the saved rules.
	if ( ! empty( $raw['remove_rules'] ) ) {
		$d['filters'] = [];
	}

	/**
	 * Filter the sanitized digest array before it is saved, giving add-ons a
	 * chance to add their own settings (role recipients, conditional filters,
	 * attachment format) parsed from the submitted form.
	 *
	 * @param array $d        The sanitized digest configuration so far.
	 * @param array $raw      The unslashed, raw submitted edfgf_digest array.
	 * @param int[] $form_ids The form IDs selected for this digest.
	 */
	$d = (array) apply_filters( 'edfgf_save_digest', $d, $raw, $form_ids );

	$digests[ $id ] = edfgf_normalize_digest( $d, $id );
	edfgf_save_digests( $digests );

	// Return the saved id so the router can redirect to its editor (post/redirect/get).
	return [ 'id' => $id, 'is_new' => $is_new, 'saved' => true ];
}

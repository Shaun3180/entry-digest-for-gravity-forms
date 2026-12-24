<?php
defined( 'ABSPATH' ) || exit;

// ── Add-on pointer ───────────────────────────────────────────────
/**
 * Product-page URL for the optional Pro add-on (filterable).
 *
 * Used only to link out from the informational "Entry Digest Pro" page and the
 * editor tip. This is a plain marketing link - it gates nothing.
 */
function edfgf_pro_url(): string {
	return (string) apply_filters(
		'edfgf_pro_url',
		'https://addasitebuilders.com/plugins/entry-digest-for-gravity-forms/'
	);
}

// ── i18n helpers ─────────────────────────────────────────────────
/**
 * Translated weekday label for an internal English day key ('monday'…'sunday').
 * Falls back to a capitalized version of the key for anything unexpected.
 */
function edfgf_day_label( string $day ): string {
	$map = [
		'monday'    => __( 'Monday', 'entry-digest-for-gravity-forms' ),
		'tuesday'   => __( 'Tuesday', 'entry-digest-for-gravity-forms' ),
		'wednesday' => __( 'Wednesday', 'entry-digest-for-gravity-forms' ),
		'thursday'  => __( 'Thursday', 'entry-digest-for-gravity-forms' ),
		'friday'    => __( 'Friday', 'entry-digest-for-gravity-forms' ),
		'saturday'  => __( 'Saturday', 'entry-digest-for-gravity-forms' ),
		'sunday'    => __( 'Sunday', 'entry-digest-for-gravity-forms' ),
	];
	return $map[ strtolower( $day ) ] ?? ucfirst( $day );
}

/**
 * Limit a monthly send date to 1-28, or 31 for "last day of the month".
 */
function edfgf_clean_send_date( $date ): int {
	$date = (int) $date;
	return $date > 28 ? 31 : max( 1, $date );
}

/**
 * Name of a digest's frequency, such as "Weekly".
 */
function edfgf_frequency_label( string $frequency ): string {
	$map = [
		'daily'   => __( 'Daily', 'entry-digest-for-gravity-forms' ),
		'monthly' => __( 'Monthly', 'entry-digest-for-gravity-forms' ),
		'none'    => __( 'One-time', 'entry-digest-for-gravity-forms' ),
	];
	return $map[ $frequency ] ?? __( 'Weekly', 'entry-digest-for-gravity-forms' );
}

/**
 * The stretch of time that Send Now, tests and the entry preview cover.
 */
function edfgf_window_label( string $frequency ): string {
	$map = [
		'daily'   => __( 'past 24 hours', 'entry-digest-for-gravity-forms' ),
		'monthly' => __( 'past 30 days', 'entry-digest-for-gravity-forms' ),
	];
	return $map[ $frequency ] ?? __( 'past 7 days', 'entry-digest-for-gravity-forms' );
}

// ── Default settings ─────────────────────────────────────────────
/**
 * Defaults for a single digest configuration.
 */
function edfgf_digest_defaults(): array {
	return [
		'id'            => '',
		'label'         => __( 'Entry digest', 'entry-digest-for-gravity-forms' ),
		'form_ids'      => [],             // A digest can include one or more forms (free, core feature).
		'to_email'      => '',
		'roles'         => [],             // Add-on: WP roles whose members also receive the digest.
		'reply_to'      => '',             // Optional Reply-To address; '' means use the mailer default.
		'email_subject' => __( 'Your Gravity Forms entry digest', 'entry-digest-for-gravity-forms' ),
		'frequency'     => 'weekly',       // 'weekly' | 'daily' | 'monthly' | 'none' (none = no recurring digest; one-time only)
		'paused'        => false,          // true = keep config but stop all scheduled sends (manual Send Now / test still work)
		'send_day'      => 'monday',       // used only when frequency = weekly
		'send_date'     => 1,              // used only when frequency = monthly: 1-28, or 31 for the last day of the month
		'send_time'     => '08:00',        // time-of-day for recurring sends (site timezone)
		'onetime_at'    => '',             // optional one-time send: 'Y-m-d H:i' in site timezone, or '' for none
		'onetime_lookback_days' => 0,      // entries window for the one-time send; 0 = everything up to the send moment
		'quiet_behavior' => 'send',        // 'send' = always email a "no new entries" note; 'skip' = stay silent when 0 entries
		'link_entries'      => true,           // link each table row to its entry in the WP admin (off for external recipients)
		'show_date_column'  => true,           // show the "Submitted" date column in the entry table
		'fields'            => [],             // map: form_id => [ field/input keys ]; empty = all for that form
		'filters'       => [],             // Add-on: map: form_id => [ 'logic' => all|any, 'rules' => [ {field,op,value} ] ]
		'attach_format'     => 'none',     // Add-on: 'none' | 'xlsx' | 'csv'
		'email_table_limit' => null,       // null = system cap (EDFGF_MAX_TABLE_ROWS); 0 = no table; positive int = cap at N rows.
	];
}

/**
 * Top-level option defaults.
 */
function edfgf_defaults(): array {
	return [
		'schema'  => EDFGF_SCHEMA_VERSION,
		'digests' => [],
	];
}

/**
 * Generate a short, unique digest id.
 */
function edfgf_new_id(): string {
	return 'd_' . substr( md5( uniqid( '', true ) ), 0, 10 );
}

/**
 * Normalize one digest config: fill defaults, coerce types.
 */
function edfgf_normalize_digest( array $d, string $id = '' ): array {
	$def = edfgf_digest_defaults();
	$out = wp_parse_args( $d, $def );

	$out['id']            = $id ?: ( ! empty( $d['id'] ) ? (string) $d['id'] : edfgf_new_id() );
	$out['label']         = (string) $out['label'];
	$out['to_email']      = (string) $out['to_email'];
	$out['reply_to']      = (string) $out['reply_to'];
	$out['email_subject'] = (string) $out['email_subject'];
	$out['frequency']     = in_array( $out['frequency'], [ 'daily', 'weekly', 'monthly', 'none' ], true ) ? $out['frequency'] : 'weekly';
	$out['paused']        = ! empty( $out['paused'] );
	$out['send_day']      = (string) $out['send_day'];
	$out['send_date']     = edfgf_clean_send_date( $out['send_date'] );
	$out['send_time']     = (string) $out['send_time'];

	// One-time send: keep only a well-formed 'Y-m-d H:i' string; anything else clears it.
	$onetime = trim( (string) $out['onetime_at'] );
	$out['onetime_at'] = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $onetime ) ? $onetime : '';
	$out['onetime_lookback_days'] = max( 0, (int) $out['onetime_lookback_days'] );
	$out['quiet_behavior'] = in_array( $out['quiet_behavior'], [ 'send', 'skip' ], true ) ? $out['quiet_behavior'] : 'send';
	$out['link_entries']     = ! empty( $out['link_entries'] );
	$out['show_date_column'] = ! empty( $out['show_date_column'] );
	$out['attach_format']    = in_array( $out['attach_format'], [ 'none', 'xlsx', 'csv' ], true ) ? $out['attach_format'] : 'none';

	// email_table_limit: null = use system cap; 0 = no table; positive int = row cap.
	$limit = $out['email_table_limit'];
	if ( null === $limit || '' === $limit ) {
		$out['email_table_limit'] = null;
	} else {
		$out['email_table_limit'] = max( 0, (int) $limit );
	}

	$out['form_ids'] = array_values( array_unique( array_map( 'intval', (array) $out['form_ids'] ) ) );
	$out['form_ids'] = array_values( array_filter( $out['form_ids'], static fn( $f ) => $f > 0 ) );

	$out['roles']   = array_values( array_filter( array_map( 'sanitize_key', (array) $out['roles'] ) ) );
	$out['fields']  = is_array( $out['fields'] )  ? $out['fields']  : [];
	$out['filters'] = is_array( $out['filters'] ) ? $out['filters'] : [];

	return $out;
}

/**
 * Migrate the legacy flat (v1) settings blob into a single v2 digest.
 */
function edfgf_migrate_legacy( array $old ): array {
	$form_id = max( 1, (int) ( $old['form_id'] ?? 1 ) );
	return edfgf_normalize_digest( [
		'label'         => __( 'Digest', 'entry-digest-for-gravity-forms' ),
		'form_ids'      => [ $form_id ],
		'to_email'      => (string) ( $old['to_email'] ?? '' ),
		'email_subject' => (string) ( $old['email_subject'] ?? __( 'Your Gravity Forms entry digest', 'entry-digest-for-gravity-forms' ) ),
		'frequency'     => (string) ( $old['frequency'] ?? 'weekly' ),
		'send_day'      => (string) ( $old['send_day'] ?? 'monday' ),
		'send_time'     => (string) ( $old['send_time'] ?? '08:00' ),
		'fields'        => [ (string) $form_id => (array) ( $old['include_fields'] ?? [] ) ],
		// Attachments are now a Pro feature. Preserve the prior choice so it
		// returns automatically if/when the site activates Pro.
		'attach_format' => ! empty( $old['attach_xlsx'] ) ? 'xlsx' : 'none',
	] );
}

/**
 * Load all settings, running migration and normalization.
 */
function edfgf_get_settings(): array {
	$raw = get_option( EDFGF_OPTION_KEY, [] );
	$raw = is_array( $raw ) ? $raw : [];

	// Legacy v1 detection: a flat config carried 'form_id' at the top level.
	if ( isset( $raw['form_id'] ) && ! isset( $raw['digests'] ) ) {
		$migrated = edfgf_migrate_legacy( $raw );
		$raw      = [ 'schema' => EDFGF_SCHEMA_VERSION, 'digests' => [ $migrated['id'] => $migrated ] ];
		update_option( EDFGF_OPTION_KEY, $raw );
	}

	$raw = wp_parse_args( $raw, edfgf_defaults() );
	if ( ! is_array( $raw['digests'] ) ) {
		$raw['digests'] = [];
	}

	$normalized = [];
	foreach ( $raw['digests'] as $id => $d ) {
		$id                = (string) $id;
		$normalized[ $id ] = edfgf_normalize_digest( (array) $d, $id );
	}
	$raw['digests'] = $normalized;

	return $raw;
}

/**
 * All configured digests (associative by id, insertion order preserved).
 */
function edfgf_get_digests(): array {
	return edfgf_get_settings()['digests'];
}

/**
 * The digests that are actually scheduled / sent - every configured digest that
 * is not paused. Paused digests keep their configuration but are excluded from
 * cron scheduling (manual "Send Now" and test sends still work on them).
 */
function edfgf_active_digests(): array {
	return array_filter( edfgf_get_digests(), static fn( $d ) => empty( $d['paused'] ) );
}

/**
 * Fetch a single digest by id, or null.
 */
function edfgf_get_digest( string $id ): ?array {
	$digests = edfgf_get_digests();
	return $digests[ $id ] ?? null;
}

/**
 * Persist the full digests map and re-sync the cron schedule.
 */
function edfgf_save_digests( array $digests ): void {
	update_option( EDFGF_OPTION_KEY, [
		'schema'  => EDFGF_SCHEMA_VERSION,
		'digests' => $digests,
	] );
	edfgf_reschedule_all();
}

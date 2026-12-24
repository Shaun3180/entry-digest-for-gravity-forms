<?php
defined( 'ABSPATH' ) || exit;

// ════════════════════════════════════════════════════════════════
//  Failures - tell the site admin when a digest doesn't go out
// ════════════════════════════════════════════════════════════════
/**
 * When a scheduled or one-time send fails, the admin hears about it twice: an
 * email, and a notice on the dashboard and digest list. The notice matters
 * because the usual cause is broken site email, which stops the alert as well.
 *
 * Open failures live in one option, keyed by digest id ('<id>:once' for one-time
 * sends). A failure is removed when the digest next sends successfully.
 *
 * Send Now and test sends are not recorded: whoever clicked sees the result.
 */

define( 'EDFGF_FAILURES_OPTION_KEY', 'edfgf_failures' );

/**
 * Open failures.
 *
 * @return array<string,array> Key => { label, reason, error, first, last, count, alerted }.
 */
function edfgf_get_failures(): array {
	$failures = get_option( EDFGF_FAILURES_OPTION_KEY, [] );
	return is_array( $failures ) ? $failures : [];
}

/**
 * Key for a digest's failure record.
 */
function edfgf_failure_key( string $digest_id, string $mode ): string {
	return 'once' === $mode ? $digest_id . ':once' : $digest_id;
}

/**
 * Record a failed send and queue the alert email.
 *
 * @param string $reason 'mail' | 'no_recipients' | 'no_forms' | 'unreadable' | 'partial' | 'no_gf' | 'rules_inactive' | 'some_failed'.
 * @param string $error  Technical detail from the mailer or Gravity Forms, if any.
 */
function edfgf_record_failure( string $digest_id, string $mode, string $label, string $reason, string $error = '' ): void {
	$failures = edfgf_get_failures();
	$key      = edfgf_failure_key( $digest_id, $mode );
	$old      = $failures[ $key ] ?? [];

	$failures[ $key ] = [
		'label'   => $label,
		'reason'  => $reason,
		'error'   => $error,
		'first'   => (int) ( $old['first'] ?? time() ),
		'last'    => time(),
		'count'   => (int) ( $old['count'] ?? 0 ) + 1,
		'alerted' => (int) ( $old['alerted'] ?? 0 ),
	];
	update_option( EDFGF_FAILURES_OPTION_KEY, $failures, false );

	// Send at the end of the request, so several digests failing in the same cron
	// run produce one email. Adding the same callback twice has no effect.
	add_action( 'shutdown', 'edfgf_send_failure_alert' );
}

/**
 * Forget a digest's failure once it sends.
 */
function edfgf_clear_failure( string $digest_id, string $mode ): void {
	$failures = edfgf_get_failures();
	$key      = edfgf_failure_key( $digest_id, $mode );
	if ( isset( $failures[ $key ] ) ) {
		unset( $failures[ $key ] );
		update_option( EDFGF_FAILURES_OPTION_KEY, $failures, false );
	}
}

/**
 * Drop failures that no longer apply: deleted digests, and recurring failures of
 * digests that are now paused or one-time only. Called whenever the schedule is
 * rebuilt.
 */
function edfgf_sync_failures(): void {
	$failures = edfgf_get_failures();
	$digests  = edfgf_get_digests();
	$keep     = [];
	foreach ( $failures as $key => $failure ) {
		$parts = explode( ':', (string) $key );
		$d     = $digests[ $parts[0] ] ?? null;
		if ( ! $d ) {
			continue;
		}
		if ( ! isset( $parts[1] ) && ( ! empty( $d['paused'] ) || ! edfgf_is_recurring( $d ) ) ) {
			continue;
		}
		$keep[ $key ] = $failure;
	}
	if ( $keep !== $failures ) {
		update_option( EDFGF_FAILURES_OPTION_KEY, $keep, false );
	}
}

/**
 * Tidy an error message from another component for storage and display.
 */
function edfgf_clean_error( string $message ): string {
	$message = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $message ) ) );
	return mb_strlen( $message ) > 300 ? mb_substr( $message, 0, 300 ) . '…' : $message;
}

/**
 * Plain-language explanation of a failure. Plain text; escape on output.
 */
function edfgf_failure_text( string $reason, string $error = '' ): string {
	switch ( $reason ) {
		case 'no_recipients':
			return __( 'It has no valid recipients.', 'entry-digest-for-gravity-forms' );
		case 'no_forms':
			return __( 'It has no forms, or none of them were found. They may have been deleted.', 'entry-digest-for-gravity-forms' );
		case 'no_gf':
			return __( 'Gravity Forms is not active.', 'entry-digest-for-gravity-forms' );
		case 'rules_inactive':
			return __( 'It has filter rules, but the Entry Digest Pro add-on that applies them is not running. The digest was held so nobody gets entries the rules leave out. Turn the add-on back on, check its license, or edit the digest to remove the rules.', 'entry-digest-for-gravity-forms' );
		case 'unreadable':
			$text = __( 'Gravity Forms could not read the entries.', 'entry-digest-for-gravity-forms' );
			break;
		case 'some_failed':
			/* translators: %s: email addresses, then the error if there is one. */
			return sprintf( __( 'Some people did not get it: %s', 'entry-digest-for-gravity-forms' ), $error );
		case 'partial':
			$text = __( 'It was sent without at least one form, because Gravity Forms could not read that form\'s entries.', 'entry-digest-for-gravity-forms' );
			break;
		default:
			$text = __( 'Your site could not send the email.', 'entry-digest-for-gravity-forms' );
	}
	if ( '' !== $error ) {
		/* translators: %s: technical error message. */
		$text .= ' ' . sprintf( __( 'Error: %s', 'entry-digest-for-gravity-forms' ), $error );
	}
	return $text;
}

/**
 * What happens to the entries of a failed send. Plain text.
 */
function edfgf_failure_next_step( string $key, string $reason = '' ): string {
	$d = edfgf_get_digest( explode( ':', $key )[0] );
	if ( $d && 'monthly' === $d['frequency'] && false === strpos( $key, ':once' ) && 'partial' !== $reason ) {
		return __( 'It will try again once a day for up to a week. If it still can\'t be sent, the next monthly digest will include the missed entries.', 'entry-digest-for-gravity-forms' );
	}
	return ( false !== strpos( $key, ':once' ) )
		? __( 'One-time sends are not retried. To send it again, edit the digest and pick a new date.', 'entry-digest-for-gravity-forms' )
		: __( 'The next scheduled digest will include the missed entries.', 'entry-digest-for-gravity-forms' );
}

/**
 * URL of the digest list, usable during cron (when the admin files aren't loaded).
 */
function edfgf_list_url(): string {
	return admin_url( ( class_exists( 'GFForms' ) ? 'admin.php' : 'tools.php' ) . '?page=edfgf-entry-digest' );
}

/**
 * Email the admin about new failures: once when a digest starts failing, then at
 * most once a week per digest while it keeps failing.
 */
function edfgf_send_failure_alert(): void {
	remove_action( 'shutdown', 'edfgf_send_failure_alert' );

	$failures = edfgf_get_failures();
	$due      = array_filter( $failures, static function ( $f ) {
		// An hour of slack, so a weekly digest that runs slightly early still counts.
		return $f['last'] > $f['alerted'] && time() - $f['alerted'] >= WEEK_IN_SECONDS - HOUR_IN_SECONDS;
	} );
	if ( empty( $due ) ) {
		return;
	}

	/**
	 * Filter who is emailed when a digest fails. Return '' to turn the email off;
	 * the admin notice still appears.
	 *
	 * @param string $to  Default: the site's administration email address.
	 * @param array  $due The failures being reported.
	 */
	$to = apply_filters( 'edfgf_failure_alert_to', (string) get_option( 'admin_email' ), $due );
	if ( empty( $to ) ) {
		return;
	}

	$site    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	$subject = sprintf(
		/* translators: 1: site name; 2: number of digests. */
		_n( '[%1$s] %2$d entry digest had a problem', '[%1$s] %2$d entry digests had a problem', count( $due ), 'entry-digest-for-gravity-forms' ),
		$site,
		count( $due )
	);

	$lines = [
		/* translators: %s: site URL. */
		sprintf( __( 'Entry Digest for Gravity Forms had a problem on %s.', 'entry-digest-for-gravity-forms' ), home_url() ),
		'',
	];
	foreach ( $due as $key => $f ) {
		$lines[] = '' !== $f['label'] ? $f['label'] : __( 'Untitled digest', 'entry-digest-for-gravity-forms' );
		$lines[] = '  ' . wp_date( 'M j, Y g:i A', $f['last'] );
		$lines[] = '  ' . edfgf_failure_text( $f['reason'], $f['error'] );
		$lines[] = '  ' . edfgf_failure_next_step( (string) $key, $f['reason'] );
		$lines[] = '';
	}
	$lines[] = __( 'See your digests and recent sends:', 'entry-digest-for-gravity-forms' );
	$lines[] = edfgf_list_url();
	$lines[] = '';
	$lines[] = __( 'You will get this email at most once a week for each digest until the problem is fixed.', 'entry-digest-for-gravity-forms' );

	if ( ! wp_mail( $to, $subject, implode( "\n", $lines ) ) ) {
		return; // Email is down. Try again at the next failure; the notice covers it meanwhile.
	}

	foreach ( array_keys( $due ) as $key ) {
		$failures[ $key ]['alerted'] = time();
	}
	update_option( EDFGF_FAILURES_OPTION_KEY, $failures, false );
}

// ── Admin notice (dashboard + digest list) ───────────────────────

add_action( 'admin_notices', 'edfgf_maybe_show_failure_notice' );
add_action( 'wp_ajax_edfgf_dismiss_failure_notice', 'edfgf_ajax_dismiss_failure_notice' );

/**
 * Show open failures to admins until the digest sends or they dismiss the notice.
 * A newer failure brings it back.
 */
function edfgf_maybe_show_failure_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$screen = get_current_screen();
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen routing.
	$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
	// phpcs:enable
	$is_dashboard = $screen && 'dashboard' === $screen->id;
	$is_list_page = 'edfgf-entry-digest' === $page && ! in_array( $action, [ 'new', 'edit' ], true );
	if ( ! $is_dashboard && ! $is_list_page ) {
		return;
	}

	$seen     = (int) get_user_meta( get_current_user_id(), 'edfgf_failure_notice_dismissed', true );
	$failures = array_filter( edfgf_get_failures(), static function ( $f ) use ( $seen ) {
		return $f['last'] > $seen;
	} );
	if ( empty( $failures ) ) {
		return;
	}
	?>
	<div class="notice notice-error is-dismissible" id="edfgf-failure-notice" data-last="<?php echo esc_attr( (string) max( array_column( $failures, 'last' ) ) ); ?>">
		<p><strong><?php echo esc_html( _n( 'Entry Digest: a digest had a problem', 'Entry Digest: some digests had problems', count( $failures ), 'entry-digest-for-gravity-forms' ) ); ?></strong></p>
		<?php foreach ( $failures as $key => $f ) : ?>
			<p>
				<strong><?php echo esc_html( '' !== $f['label'] ? $f['label'] : __( 'Untitled digest', 'entry-digest-for-gravity-forms' ) ); ?></strong>
				(<?php
				echo esc_html( wp_date( 'M j, Y g:i A', $f['last'] ) );
				if ( $f['count'] > 1 ) {
					/* translators: %d: number of failed sends in a row. */
					echo esc_html( ', ' . sprintf( _n( '%d time in a row', '%d times in a row', $f['count'], 'entry-digest-for-gravity-forms' ), $f['count'] ) );
				}
				?>):
				<?php echo esc_html( edfgf_failure_text( $f['reason'], $f['error'] ) ); ?><br>
				<?php echo esc_html( edfgf_failure_next_step( (string) $key, $f['reason'] ) ); ?>
			</p>
		<?php endforeach; ?>
		<?php if ( $is_dashboard ) : ?>
			<p><a href="<?php echo esc_url( edfgf_list_url() ); ?>"><?php esc_html_e( 'View digest list →', 'entry-digest-for-gravity-forms' ); ?></a></p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * AJAX: remember, per user, the newest failure they dismissed.
 */
function edfgf_ajax_dismiss_failure_notice(): void {
	check_ajax_referer( 'edfgf_dismiss_failure_notice', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( '', '', [ 'response' => 403 ] );
	}
	$last = isset( $_POST['last'] ) ? absint( wp_unslash( $_POST['last'] ) ) : 0;
	if ( $last > 0 ) {
		update_user_meta( get_current_user_id(), 'edfgf_failure_notice_dismissed', min( $last, time() ) );
	}
	wp_die();
}

<?php
defined( 'ABSPATH' ) || exit;

// ════════════════════════════════════════════════════════════════
//  HTML digest builder - summary block + per-form entry tables
// ════════════════════════════════════════════════════════════════
function edfgf_local_datetime( string $utc, string $format = 'M j, Y g:i A' ): string {
	$ts = strtotime( $utc . ' UTC' );
	return $ts ? wp_date( $format, $ts ) : esc_html( $utc );
}

/**
 * Convert a 6-digit hex color (e.g. #ffffff) to an rgba() string at the given
 * opacity. Falls back to white if the hex is malformed. Used so a single
 * header text color can drive both the solid title and the softened subtitle.
 */
function edfgf_hex_to_rgba( string $hex, float $alpha ): string {
	if ( ! preg_match( '/^#([0-9a-fA-F]{6})$/', $hex, $m ) ) {
		$m = [ 1 => 'ffffff' ];
	}
	$r = hexdec( substr( $m[1], 0, 2 ) );
	$g = hexdec( substr( $m[1], 2, 2 ) );
	$b = hexdec( substr( $m[1], 4, 2 ) );
	return 'rgba(' . $r . ',' . $g . ',' . $b . ',' . rtrim( rtrim( number_format( $alpha, 2, '.', '' ), '0' ), '.' ) . ')';
}

/**
 * Words that follow the number of entries, such as "new entries this week".
 */
function edfgf_count_label( int $count, array $d, string $start_date, string $end_date, string $mode ): string {
	$frequency = (string) ( $d['frequency'] ?? 'weekly' );
	if ( 'once' === $mode || edfgf_is_catch_up( $d, $start_date, $end_date ) ) {
		// Also used when the period covers earlier sends that didn't go out, where
		// "today" or "this week" would be wrong.
		return _n( 'new entry', 'new entries', $count, 'entry-digest-for-gravity-forms' );
	}
	if ( 'daily' === $frequency ) {
		return _n( 'new entry today', 'new entries today', $count, 'entry-digest-for-gravity-forms' );
	}
	if ( 'monthly' === $frequency ) {
		return _n( 'new entry in the past month', 'new entries in the past month', $count, 'entry-digest-for-gravity-forms' );
	}
	return _n( 'new entry this week', 'new entries this week', $count, 'entry-digest-for-gravity-forms' );
}

/**
 * Build the full HTML email body for a digest run.
 *
 * @param array  $sections    [ [ form, entries, field_map, count ], ... ]
 * @param array  $d           Digest settings.
 * @param int    $total_count Total entries across all sections.
 * @param string $start_date  UTC 'Y-m-d H:i:s'.
 * @param string $end_date    UTC 'Y-m-d H:i:s'.
 * @param string $mode        'recurring' or 'once' (a one-time send).
 */
function edfgf_build_digest_html( array $sections, array $d, int $total_count, string $start_date, string $end_date, string $mode = 'recurring' ): string {
	$is_once    = ( 'once' === $mode );
	$cadence    = $is_once ? 'none' : (string) $d['frequency'];
	// A "whole history" one-time send uses a sentinel start date; show it as open-ended.
	$open_ended = $is_once && ( strtotime( $start_date ) <= strtotime( '2000-01-02 00:00:00' ) );
	$period     = $open_ended
		/* translators: %s: an end date/time. */
		? sprintf( __( 'All entries through %s', 'entry-digest-for-gravity-forms' ), edfgf_local_datetime( $end_date ) )
		: edfgf_local_datetime( $start_date ) . ' &ndash; ' . edfgf_local_datetime( $end_date );
	$multi_form = count( $sections ) > 1;
	$title      = $multi_form
		? ( ! empty( $d['label'] ) ? $d['label'] : __( 'Entry digest', 'entry-digest-for-gravity-forms' ) )
		: ( $sections[0]['form']['title'] ?? __( 'Entry digest', 'entry-digest-for-gravity-forms' ) );

	$count_label = edfgf_count_label( $total_count, $d, $start_date, $end_date, $mode );
	if ( $multi_form ) {
		$n_forms = count( $sections );
		/* translators: %d: number of forms. */
		$count_label .= ' ' . sprintf( _n( 'across %d form', 'across %d forms', $n_forms, 'entry-digest-for-gravity-forms' ), $n_forms );
	}

	/**
	 * Filter the digest email's accent color (header background, links). Add-ons
	 * use this for custom branding. Must be a 6-digit hex color; invalid values
	 * fall back to the default.
	 *
	 * @param string $accent Default accent color.
	 * @param array  $d      The digest configuration.
	 */
	$accent = (string) apply_filters( 'edfgf_email_accent', '#2563eb', $d );
	if ( ! preg_match( '/^#[0-9a-fA-F]{6}$/', $accent ) ) {
		$accent = '#2563eb';
	}
	$muted  = '#6b7280';
	$border = '#e5e7eb';

	$default_font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

	/**
	 * Filter the CSS font-family stack applied to the whole email. Add-ons use
	 * this for custom typography. Must be a plain font-family list (no quotes
	 * that would break the inline style attribute beyond single quotes).
	 *
	 * @param string $font_family Default font stack.
	 * @param array  $d           The digest configuration.
	 */
	$font_family = (string) apply_filters( 'edfgf_email_font_family', $default_font, $d );
	if ( '' === trim( $font_family ) ) {
		$font_family = $default_font;
	}

	/**
	 * Filter the header text color (digest title and subtitle). Must be a 6-digit
	 * hex color; invalid values fall back to white.
	 *
	 * @param string $header_text Default header text color.
	 * @param array  $d           The digest configuration.
	 */
	$header_text = (string) apply_filters( 'edfgf_email_header_text_color', '#ffffff', $d );
	if ( ! preg_match( '/^#[0-9a-fA-F]{6}$/', $header_text ) ) {
		$header_text = '#ffffff';
	}
	// Subtitle is the header color at 85% opacity, matching the default look.
	$header_subtle = edfgf_hex_to_rgba( $header_text, 0.85 );

	/**
	 * Filter the footer background color. Empty string (default) keeps the card's
	 * white background. Must be a 6-digit hex color when set.
	 *
	 * @param string $footer_bg Default footer background (empty = none).
	 * @param array  $d         The digest configuration.
	 */
	$footer_bg = (string) apply_filters( 'edfgf_email_footer_bg', '', $d );
	if ( '' !== $footer_bg && ! preg_match( '/^#[0-9a-fA-F]{6}$/', $footer_bg ) ) {
		$footer_bg = '';
	}

	/**
	 * Filter the footer text color. Must be a 6-digit hex color; invalid values
	 * fall back to the muted gray default.
	 *
	 * @param string $footer_text Default footer text color.
	 * @param array  $d           The digest configuration.
	 */
	$footer_text = (string) apply_filters( 'edfgf_email_footer_text', $muted, $d );
	if ( ! preg_match( '/^#[0-9a-fA-F]{6}$/', $footer_text ) ) {
		$footer_text = $muted;
	}

	ob_start();
	?>
	<div style="margin:0;padding:24px;background:#f3f4f6;font-family:<?php echo esc_attr( $font_family ); ?>;color:#111827;">
		<div style="max-width:680px;margin:0 auto;background:#ffffff;border:1px solid <?php echo esc_attr( $border ); ?>;border-radius:10px;overflow:hidden;">

			<!-- Header -->
			<div style="background:<?php echo esc_attr( $accent ); ?>;padding:20px 24px;">
				<?php
				/**
				 * Filter an optional logo/header HTML block shown above the digest
				 * title in the email header. Add-ons return an <img> tag (or other
				 * safe HTML) for branding. Core shows nothing.
				 *
				 * @param string $logo_html HTML to render. Default empty.
				 * @param array  $d         The digest configuration.
				 */
				$logo_html = (string) apply_filters( 'edfgf_email_logo_html', '', $d );
				if ( '' !== $logo_html ) {
					echo '<div style="margin-bottom:10px;">' . wp_kses_post( $logo_html ) . '</div>';
				}
				?>
				<div style="color:<?php echo esc_attr( $header_text ); ?>;font-size:18px;font-weight:700;">
					<?php echo esc_html( $title ); ?>
				</div>
				<div style="color:<?php echo esc_attr( $header_subtle ); ?>;font-size:13px;margin-top:2px;">
					<?php
					/* translators: %s: cadence label such as Daily, Weekly, or One-time. */
					printf( esc_html__( 'Entry digest · %s', 'entry-digest-for-gravity-forms' ), esc_html( edfgf_frequency_label( $cadence ) ) );
					?>
				</div>
			</div>

			<!-- Summary block -->
			<div style="padding:24px;">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
					<tr>
						<td style="padding:0 0 16px 0;">
							<div style="font-size:40px;line-height:1;font-weight:800;color:<?php echo esc_attr( $accent ); ?>;">
								<?php echo (int) $total_count; ?>
							</div>
							<div style="font-size:13px;color:<?php echo esc_attr( $muted ); ?>;margin-top:4px;">
								<?php echo esc_html( $count_label ); ?>
							</div>
						</td>
					</tr>
					<tr>
						<td style="border-top:1px solid <?php echo esc_attr( $border ); ?>;padding-top:14px;font-size:13px;color:<?php echo esc_attr( $muted ); ?>;">
							<strong style="color:#111827;"><?php esc_html_e( 'Period:', 'entry-digest-for-gravity-forms' ); ?></strong> <?php echo wp_kses_post( $period ); ?>
							<?php if ( $multi_form ) : ?>
								<br><strong style="color:#111827;"><?php esc_html_e( 'Forms:', 'entry-digest-for-gravity-forms' ); ?></strong>
								<?php
								$bits = [];
								foreach ( $sections as $sec ) {
									$bits[] = esc_html( $sec['form']['title'] ) . ' (' . (int) $sec['count'] . ')';
								}
								echo wp_kses_post( implode( ', ', $bits ) );
								?>
							<?php else : ?>
								<br><strong style="color:#111827;"><?php esc_html_e( 'Form:', 'entry-digest-for-gravity-forms' ); ?></strong> <?php echo esc_html( $sections[0]['form']['title'] ); ?> <?php /* translators: %d: numeric form ID. */ printf( esc_html__( '(ID %d)', 'entry-digest-for-gravity-forms' ), (int) $sections[0]['form']['id'] ); ?>
							<?php endif; ?>
						</td>
					</tr>
				</table>
			</div>

			<?php if ( 0 === $total_count ) : ?>
				<div style="padding:0 24px 28px 24px;color:<?php echo esc_attr( $muted ); ?>;font-size:14px;">
					<?php esc_html_e( 'No new entries were submitted during this period.', 'entry-digest-for-gravity-forms' ); ?>
				</div>
			<?php else : ?>
				<?php foreach ( $sections as $sec ) : ?>
					<?php echo edfgf_render_section_table( $sec, $d, $multi_form, $accent, $muted, $border ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<?php endforeach; ?>
			<?php endif; ?>

			<!-- Footer -->
			<div style="padding:18px 24px 24px 24px;margin-top:8px;border-top:1px solid <?php echo esc_attr( $border ); ?>;<?php echo '' !== $footer_bg ? 'background:' . esc_attr( $footer_bg ) . ';' : ''; ?>font-size:12px;color:<?php echo esc_attr( $footer_text ); ?>;">
				<?php
				/**
				 * Filter the footer credit line. Add-ons can replace it with custom
				 * text (or an empty string) to white-label the email.
				 *
				 * @param string $credit Default credit text.
				 * @param array  $d      The digest configuration.
				 */
				$footer_credit = (string) apply_filters( 'edfgf_email_footer_credit', __( 'Sent automatically by Entry Digest for Gravity Forms.', 'entry-digest-for-gravity-forms' ), $d );
				if ( '' !== $footer_credit ) {
					echo esc_html( $footer_credit ) . ' ';
				}
				?>
				<?php
				if ( $is_once ) {
					esc_html_e( 'This is a one-time digest.', 'entry-digest-for-gravity-forms' );
				} elseif ( 'daily' === $cadence ) {
					/* translators: %s: time of day, e.g. 08:00. */
					printf( esc_html__( 'Delivered daily at %s.', 'entry-digest-for-gravity-forms' ), esc_html( $d['send_time'] ) );
				} elseif ( 'monthly' === $cadence && $d['send_date'] > 28 ) {
					/* translators: %s: time of day, e.g. 08:00. */
					printf( esc_html__( 'Delivered on the last day of each month at %s.', 'entry-digest-for-gravity-forms' ), esc_html( $d['send_time'] ) );
				} elseif ( 'monthly' === $cadence ) {
					/* translators: 1: day of the month, 1 to 28; 2: time of day. */
					printf( esc_html__( 'Delivered monthly on day %1$d at %2$s.', 'entry-digest-for-gravity-forms' ), (int) $d['send_date'], esc_html( $d['send_time'] ) );
				} else {
					/* translators: 1: weekday name; 2: time of day. */
					printf( esc_html__( 'Delivered every %1$s at %2$s.', 'entry-digest-for-gravity-forms' ), esc_html( edfgf_day_label( $d['send_day'] ) ), esc_html( $d['send_time'] ) );
				}
				?>
			</div>

		</div>
	</div>
	<?php
	$html = (string) ob_get_clean();

	/**
	 * Filter the complete HTML string for a digest email after it is built.
	 * Add-ons can use this to post-process the markup (for example, to
	 * restructure the header for a custom logo position).
	 *
	 * @param string $html  The complete email HTML.
	 * @param array  $d     The digest configuration.
	 */
	return (string) apply_filters( 'edfgf_digest_html', $html, $d );
}

/**
 * Render uploaded files by name, linked to their download when possible.
 *
 * @param array $files From edfgf_value_files().
 * @param bool  $link  False to show names only.
 */
function edfgf_render_files( array $files, string $accent, bool $link ): string {
	$out = [];
	foreach ( array_slice( $files, 0, 10 ) as $file ) {
		$name  = mb_strlen( $file['name'] ) > 60 ? mb_substr( $file['name'], 0, 59 ) . '…' : $file['name'];
		$out[] = ( $link && preg_match( '#^https?://#i', $file['url'] ) )
			? '<a href="' . esc_url( $file['url'] ) . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $name ) . '</a>'
			: esc_html( $name );
	}
	$more = count( $files ) - 10;
	if ( $more > 0 ) {
		/* translators: %d: number of files not listed. */
		$out[] = esc_html( sprintf( _n( 'and %d more file', 'and %d more files', $more, 'entry-digest-for-gravity-forms' ), $more ) );
	}
	return implode( '<br>', $out );
}

/**
 * Render one form's table block within the digest.
 */
function edfgf_render_section_table( array $sec, array $d, bool $multi_form, string $accent, string $muted, string $border ): string {
	$entries          = $sec['entries'];
	$field_map        = $sec['field_map'];
	$count            = $sec['count'];
	$form_id          = (int) ( $sec['form']['id'] ?? 0 );
	$show_date_column = ! isset( $d['show_date_column'] ) || ! empty( $d['show_date_column'] );

	// Determine the effective row cap for the inline table.
	// null = use the system hard cap; 0 = no table; positive int = user-set cap.
	$table_limit = isset( $d['email_table_limit'] ) ? $d['email_table_limit'] : null;
	$row_cap     = null === $table_limit ? EDFGF_MAX_TABLE_ROWS : (int) $table_limit;

	ob_start();
	?>
	<div style="padding:0 24px 8px 24px;">
		<?php if ( $multi_form ) : ?>
			<div style="margin:6px 0 10px 0;font-size:15px;font-weight:700;color:#111827;">
				<?php echo esc_html( $sec['form']['title'] ); ?>
				<span style="font-weight:500;color:<?php echo esc_attr( $muted ); ?>;font-size:13px;">&middot; <?php
					/* translators: %d: number of entries for one form. */
					printf( esc_html( _n( '%d entry', '%d entries', $count, 'entry-digest-for-gravity-forms' ) ), (int) $count );
				?></span>
			</div>
		<?php endif; ?>

		<?php if ( 0 === $count ) : ?>
			<p style="font-size:13px;color:<?php echo esc_attr( $muted ); ?>;margin:0 0 14px 0;"><?php esc_html_e( 'No new entries for this form.', 'entry-digest-for-gravity-forms' ); ?></p>
		<?php elseif ( 0 === $row_cap ) : ?>
			<?php
			/**
			 * Filter whether this digest email includes a file attachment.
			 * Used here to tailor the "no table" message when email_table_limit = 0.
			 *
			 * @param bool  $has_attachment Whether an attachment is included.
			 * @param array $d              The digest configuration.
			 * @param array $sec            The current form section.
			 */
			$has_attachment = (bool) apply_filters( 'edfgf_email_has_attachment', false, $d, $sec );
			?>
			<p style="font-size:13px;color:<?php echo esc_attr( $muted ); ?>;margin:0 0 14px 0;">
				<?php if ( $has_attachment ) : ?>
					<?php
					/* translators: %d: number of entries included in the attachment. */
					printf( esc_html( _n( '%d entry is included in the attached spreadsheet.', '%d entries are included in the attached spreadsheet.', $count, 'entry-digest-for-gravity-forms' ) ), (int) $count );
					?>
				<?php else : ?>
					<?php
					/* translators: %d: number of entries received this period. */
					printf( esc_html( _n( '%d entry was received this period. Log in to Gravity Forms to view the entries.', '%d entries were received this period. Log in to Gravity Forms to view the entries.', $count, 'entry-digest-for-gravity-forms' ) ), (int) $count );
					?>
				<?php endif; ?>
			</p>
		<?php else : ?>
			<div style="overflow-x:auto;">
				<table width="100%" cellpadding="0" cellspacing="0" aria-label="<?php
					/* translators: %s: form title. Read out by screen readers. */
					echo esc_attr( sprintf( __( 'Entries for %s', 'entry-digest-for-gravity-forms' ), $sec['form']['title'] ?? '' ) );
				?>" style="border-collapse:collapse;font-size:13px;">
					<thead>
						<tr>
							<?php if ( $show_date_column ) : ?>
								<th scope="col" style="text-align:left;padding:8px 10px;background:#f9fafb;border:1px solid <?php echo esc_attr( $border ); ?>;color:<?php echo esc_attr( $muted ); ?>;font-weight:600;white-space:nowrap;"><?php esc_html_e( 'Submitted', 'entry-digest-for-gravity-forms' ); ?></th>
							<?php endif; ?>
							<?php foreach ( $field_map as $label ) : ?>
								<th scope="col" style="text-align:left;padding:8px 10px;background:#f9fafb;border:1px solid <?php echo esc_attr( $border ); ?>;color:<?php echo esc_attr( $muted ); ?>;font-weight:600;">
									<?php echo esc_html( $label ); ?>
								</th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php
						$shown  = 0;
						$fields = [];
						foreach ( array_keys( $field_map ) as $key ) {
							$fields[ $key ] = edfgf_find_field( $sec['form'], (string) $key );
						}
						foreach ( $entries as $entry ) :
							if ( $shown >= $row_cap ) {
								break;
							}
							$shown++;
							$entry_id   = (int) ( $entry['id'] ?? 0 );
							$date_label = edfgf_local_datetime( $entry['date_created'] ?? '', 'M j, g:i A' );
							$entry_url  = ( ! empty( $d['link_entries'] ) && $form_id && $entry_id )
								? admin_url( 'admin.php?page=gf_entries&view=entry&id=' . $form_id . '&lid=' . $entry_id )
								: '';
							?>
							<tr>
								<?php if ( $show_date_column ) : ?>
									<td style="padding:8px 10px;border:1px solid <?php echo esc_attr( $border ); ?>;white-space:nowrap;color:<?php echo esc_attr( $muted ); ?>;">
										<?php if ( $entry_url ) : ?>
											<a href="<?php echo esc_url( $entry_url ); ?>" style="color:<?php echo esc_attr( $accent ); ?>;text-decoration:underline;white-space:nowrap;"><?php echo esc_html( $date_label ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $date_label ); ?>
										<?php endif; ?>
									</td>
								<?php endif; ?>
								<?php
								$first_field = true;
								foreach ( array_keys( $field_map ) as $fid ) :
									// When the date column is hidden the first cell links to the
									// entry (below), so files in it can't be links themselves.
									$is_row_link = $entry_url && ! $show_date_column && $first_field;
									$files       = edfgf_value_files( $fields[ $fid ], $entry, (string) $fid );
									if ( $files ) {
										$val  = implode( "\n", array_column( $files, 'name' ) );
										$cell = edfgf_render_files( $files, $accent, ! $is_row_link );
									} else {
										$val = edfgf_format_value( $fields[ $fid ], $entry, (string) $fid, 'html' );
										if ( mb_strlen( $val ) > EDFGF_MAX_CELL_CHARS ) {
											$val = mb_substr( $val, 0, EDFGF_MAX_CELL_CHARS ) . '…';
										}
										$cell = nl2br( esc_html( $val ) );
									}
									// When the date column is hidden the per-row admin link has no
									// home, so attach it to the first field column instead — that
									// keeps every row clickable when entry links are enabled.
									if ( $is_row_link ) {
										$link_text = ( '' !== $val ) ? $cell : esc_html__( 'View entry', 'entry-digest-for-gravity-forms' );
										$cell      = '<a href="' . esc_url( $entry_url ) . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . $link_text . '</a>';
									}
									$first_field = false;
									?>
									<td style="padding:8px 10px;border:1px solid <?php echo esc_attr( $border ); ?>;vertical-align:top;">
										<?php echo wp_kses_post( $cell ); ?>
									</td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<?php if ( $count > $shown ) : ?>
				<p style="font-size:12px;color:<?php echo esc_attr( $muted ); ?>;margin:12px 0 0 0;">
					<?php
					/**
					 * Filter whether this digest email includes a file attachment,
					 * which controls the "complete set is in the attachment" note.
					 * Add-ons that attach CSV/XLSX exports return true.
					 *
					 * @param bool  $has_attachment Whether an attachment is included.
					 * @param array $d              The digest configuration.
					 * @param array $sec            The current form section.
					 */
					$has_attachment = (bool) apply_filters( 'edfgf_email_has_attachment', false, $d, $sec );
					$suffix = $has_attachment
						? __( ' - the complete set is in the attachment.', 'entry-digest-for-gravity-forms' )
						: '.';
					/* translators: 1: number of rows shown; 2: total number of entries; 3: trailing clause (a period, or a note about the attachment). */
					printf( esc_html__( 'Displaying %1$d of %2$d entries%3$s', 'entry-digest-for-gravity-forms' ), (int) $shown, (int) $count, esc_html( $suffix ) );
					?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
	return (string) ob_get_clean();
}

// ════════════════════════════════════════════════════════════════
//  Plain-text digest builder - multipart/alternative fallback
// ════════════════════════════════════════════════════════════════
/**
 * Build a readable plain-text version of a digest run, used as the
 * multipart/alternative fallback alongside the HTML body. A text part improves
 * deliverability (spam filters favor multipart messages) and accessibility
 * (text-only clients and screen readers). Mirrors the same data and row cap as
 * the HTML builder; entries are rendered as label/value blocks, which read more
 * cleanly in plain text than fixed-width columns.
 *
 * @param array  $sections    [ [ form, entries, field_map, count ], ... ]
 * @param array  $d           Digest settings.
 * @param int    $total_count Total entries across all sections.
 * @param string $start_date  UTC 'Y-m-d H:i:s'.
 * @param string $end_date    UTC 'Y-m-d H:i:s'.
 * @param string $mode        'recurring' or 'once'.
 */
function edfgf_build_digest_text( array $sections, array $d, int $total_count, string $start_date, string $end_date, string $mode = 'recurring' ): string {
	$is_once    = ( 'once' === $mode );
	$open_ended = $is_once && ( strtotime( $start_date ) <= strtotime( '2000-01-02 00:00:00' ) );
	$period     = $open_ended
		/* translators: %s: an end date/time. */
		? sprintf( __( 'All entries through %s', 'entry-digest-for-gravity-forms' ), edfgf_local_datetime( $end_date ) )
		: edfgf_local_datetime( $start_date ) . ' - ' . edfgf_local_datetime( $end_date );

	$multi_form = count( $sections ) > 1;
	$title      = $multi_form
		? ( ! empty( $d['label'] ) ? $d['label'] : __( 'Entry digest', 'entry-digest-for-gravity-forms' ) )
		: ( $sections[0]['form']['title'] ?? __( 'Entry digest', 'entry-digest-for-gravity-forms' ) );

	$count_label = edfgf_count_label( $total_count, $d, $start_date, $end_date, $mode );

	$lines   = [];
	$lines[] = $title;
	$lines[] = str_repeat( '=', max( 3, min( 60, mb_strlen( $title ) ) ) );
	$lines[] = '';
	$lines[] = $total_count . ' ' . $count_label;
	$lines[] = __( 'Period:', 'entry-digest-for-gravity-forms' ) . ' ' . wp_strip_all_tags( $period );
	$lines[] = '';

	// Determine the effective row cap for the inline table (mirrors HTML builder logic).
	$table_limit_txt = isset( $d['email_table_limit'] ) ? $d['email_table_limit'] : null;
	$row_cap_txt     = null === $table_limit_txt ? EDFGF_MAX_TABLE_ROWS : (int) $table_limit_txt;

	if ( 0 === $total_count ) {
		$lines[] = __( 'No new entries were submitted during this period.', 'entry-digest-for-gravity-forms' );
	} else {
		foreach ( $sections as $sec ) {
			$entries   = $sec['entries'];
			$field_map = $sec['field_map'];
			$sec_count = (int) $sec['count'];

			if ( $multi_form ) {
				$lines[] = '## ' . $sec['form']['title'] . ' (' . $sec_count . ')';
				$lines[] = '';
			}

			if ( empty( $entries ) ) {
				$lines[] = __( 'No new entries for this form.', 'entry-digest-for-gravity-forms' );
				$lines[] = '';
				continue;
			}

			// When limit = 0, skip the table and show a count note instead.
			if ( 0 === $row_cap_txt ) {
				$has_attachment_txt = (bool) apply_filters( 'edfgf_email_has_attachment', false, $d, $sec );
				if ( $has_attachment_txt ) {
					/* translators: %d: number of entries included in the attachment. */
					$lines[] = sprintf( _n( '%d entry is included in the attached spreadsheet.', '%d entries are included in the attached spreadsheet.', $sec_count, 'entry-digest-for-gravity-forms' ), $sec_count );
				} else {
					/* translators: %d: number of entries received this period. */
					$lines[] = sprintf( _n( '%d entry was received this period. Log in to Gravity Forms to view the entries.', '%d entries were received this period. Log in to Gravity Forms to view the entries.', $sec_count, 'entry-digest-for-gravity-forms' ), $sec_count );
				}
				$lines[] = '';
				continue;
			}

			$fields = [];
			foreach ( array_keys( $field_map ) as $key ) {
				$fields[ $key ] = edfgf_find_field( $sec['form'], (string) $key );
			}

			$shown = 0;
			foreach ( $entries as $entry ) {
				if ( $shown >= $row_cap_txt ) {
					break;
				}
				$shown++;

				$when = edfgf_local_datetime( $entry['date_created'] ?? '', 'M j, Y g:i A' );
				if ( ! isset( $d['show_date_column'] ) || ! empty( $d['show_date_column'] ) ) {
					$lines[] = '- ' . __( 'Submitted:', 'entry-digest-for-gravity-forms' ) . ' ' . $when;
				}

				foreach ( $field_map as $fid => $label ) {
					$val = wp_strip_all_tags( edfgf_format_value( $fields[ $fid ], $entry, (string) $fid, 'text' ) );
					$val = trim( (string) preg_replace( '/\s+/', ' ', $val ) );
					// Cutting a file's address short would break it.
					if ( mb_strlen( $val ) > EDFGF_MAX_CELL_CHARS && ! edfgf_value_files( $fields[ $fid ], $entry, (string) $fid ) ) {
						$val = mb_substr( $val, 0, EDFGF_MAX_CELL_CHARS ) . '…';
					}
					$lines[] = '    ' . $label . ': ' . $val;
				}
				$lines[] = '';
			}

			if ( $sec_count > $shown ) {
				/* translators: 1: number of rows shown; 2: total number of entries. */
				$lines[] = sprintf( __( 'Displaying %1$d of %2$d entries.', 'entry-digest-for-gravity-forms' ), $shown, $sec_count );
				$lines[] = '';
			}
		}
	}

	$footer_credit = (string) apply_filters( 'edfgf_email_footer_credit', __( 'Sent automatically by Entry Digest for Gravity Forms.', 'entry-digest-for-gravity-forms' ), $d );
	if ( '' !== $footer_credit ) {
		$lines[] = '--';
		$lines[] = wp_strip_all_tags( $footer_credit );
	}

	return implode( "\n", $lines );
}

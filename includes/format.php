<?php
defined( 'ABSPATH' ) || exit;

// ════════════════════════════════════════════════════════════════
//  Field values - turn stored entry data into something readable
// ════════════════════════════════════════════════════════════════
/**
 * Gravity Forms stores some fields in a form only code can read: lists are
 * serialized, multi-selects and multi-file uploads are JSON, and priced choices
 * look like "vip|50". These functions return what a person would expect to see.
 *
 * Everything here returns plain text. Escape it on output.
 */

/**
 * The form's field for a field-map key ("3", or "3.1" for one of its inputs).
 */
function edfgf_find_field( array $form, string $key ): ?object {
	foreach ( (array) ( $form['fields'] ?? [] ) as $field ) {
		if ( (int) $field->id === (int) $key ) {
			return $field;
		}
	}
	return null;
}

/**
 * Readable value of one field, or one of its inputs, in an entry.
 *
 * @param object|null $field   The field, from edfgf_find_field().
 * @param array       $entry   The entry.
 * @param string      $key     Field-map key, e.g. "3" or "3.1".
 * @param string      $context 'html'   - for the email. May contain line breaks.
 *                             'text'   - for the plain-text email. One line for lists.
 *                             'export' - for spreadsheets. Choices, dates and numbers
 *                                        stay as stored so they can be sorted and
 *                                        matched; only unreadable values change.
 */
function edfgf_format_value( ?object $field, array $entry, string $key, string $context = 'html' ): string {
	$raw = $entry[ $key ] ?? '';
	if ( is_array( $raw ) || '' !== (string) $raw ) {
		$value = $field instanceof GF_Field
			? edfgf_format_known_value( $field, $entry, $key, $raw, $context )
			: ( is_array( $raw ) ? '' : (string) $raw );
	} else {
		$value = '';
	}

	/**
	 * Filter a field's value before it is shown in a digest. Plain text.
	 *
	 * @param string      $value   The readable value.
	 * @param object|null $field   The Gravity Forms field.
	 * @param array       $entry   The entry.
	 * @param string      $key     Field or input ID.
	 * @param string      $context 'html', 'text' or 'export'.
	 */
	return (string) apply_filters( 'edfgf_field_value', $value, $field, $entry, $key, $context );
}

/**
 * @param string|array $raw A non-empty stored value.
 */
function edfgf_format_known_value( GF_Field $field, array $entry, string $key, $raw, string $context ): string {
	$type      = (string) $field->get_input_type();
	$is_export = 'export' === $context;
	$new_line  = 'text' === $context ? '; ' : "\n";

	if ( 'list' === $type ) {
		return edfgf_format_list( $raw, $new_line );
	}
	if ( is_array( $raw ) ) {
		return edfgf_format_other( $field, $entry, $key );
	}
	$raw = (string) $raw;

	if ( in_array( $type, [ 'fileupload', 'post_image' ], true ) ) {
		return implode( $new_line, array_column( edfgf_value_files( $field, $entry, $key, $is_export ), 'url' ) );
	}

	if ( 'consent' === $type ) {
		if ( '1' === $raw || '0' === $raw ) {
			return $raw ? __( 'Yes', 'entry-digest-for-gravity-forms' ) : __( 'No', 'entry-digest-for-gravity-forms' );
		}
		return $raw;
	}

	if ( 'multiselect' === $type ) {
		$values = json_decode( $raw, true );
		$values = is_array( $values ) ? $values : explode( ',', $raw );
		return implode( ', ', array_map(
			static fn( $v ) => $is_export ? (string) $v : ( edfgf_choice_text( $field, (string) $v ) ?? (string) $v ),
			array_filter( $values, 'is_scalar' )
		) );
	}

	// Priced choices are stored as "value|price".
	if ( in_array( $field->type, [ 'product', 'option', 'shipping' ], true ) && preg_match( '/^(.*)\|(-?[\d.]*)$/s', $raw, $m ) ) {
		$text = edfgf_choice_text( $field, $m[1] ) ?? $m[1];
		return '' === $m[2] ? $text : sprintf( '%s (%s)', $text, edfgf_decode( GFCommon::to_money( $m[2], $entry['currency'] ?? '' ) ) );
	}

	// Survey, quiz and poll choices are stored as generated codes, so spreadsheets
	// need the text for those too.
	if ( ! $is_export || in_array( $field->type, [ 'survey', 'quiz', 'poll' ], true ) ) {
		$text = edfgf_choice_text( $field, $raw );
		if ( null !== $text ) {
			return $text;
		}
	}

	if ( ! $is_export ) {
		if ( 'date' === $type && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return (string) GFCommon::date_display( $raw, (string) $field->dateFormat );
		}
		if ( 'total' === $type && is_numeric( $raw ) ) {
			return edfgf_decode( GFCommon::to_money( $raw, $entry['currency'] ?? '' ) );
		}
		if ( 'number' === $type && is_numeric( $raw ) ) {
			return edfgf_decode( GFCommon::format_number( $raw, $field->numberFormat, $entry['currency'] ?? '', true ) );
		}
	}

	return edfgf_is_core_field( $field ) ? $raw : edfgf_format_other( $field, $entry, $key );
}

/**
 * Gravity Forms writes currency symbols as HTML entities, such as &#8364; for the
 * euro. Turn them into the characters themselves.
 */
function edfgf_decode( $text ): string {
	return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Whether a field is one of Gravity Forms' own types, whose remaining values are
 * already readable.
 */
function edfgf_is_core_field( GF_Field $field ): bool {
	return in_array( $field->type, [
		'text', 'textarea', 'select', 'multiselect', 'number', 'checkbox', 'radio', 'hidden', 'multi_choice', 'image_choice',
		'name', 'date', 'time', 'phone', 'address', 'website', 'email', 'consent', 'creditcard', 'password',
		'product', 'quantity', 'option', 'shipping', 'total',
		'post_title', 'post_content', 'post_excerpt', 'post_tags', 'post_category', 'post_custom_field',
	], true );
}

/**
 * Value of a field type we don't know, using what Gravity Forms and the add-on
 * that provides it would put in an entry export.
 */
function edfgf_format_other( GF_Field $field, array $entry, string $key ): string {
	$value = $field->get_value_export( $entry, $key, true, true );
	/** This filter is documented in Gravity Forms' export.php. Add-ons use it to make their values readable. */
	$value = apply_filters( 'gform_export_field_value', $value, (int) $field->formId, $key, $entry ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Gravity Forms' own hook.
	if ( is_array( $value ) ) {
		$flat = [];
		array_walk_recursive( $value, static function ( $v ) use ( &$flat ) {
			if ( is_scalar( $v ) && '' !== (string) $v ) {
				$flat[] = (string) $v;
			}
		} );
		$value = implode( ', ', $flat );
	}
	return is_scalar( $value ) ? (string) $value : '';
}

/**
 * The label of a choice, or null if the value isn't one of the field's choices
 * (an "Other" answer, or a choice that has since been removed).
 */
function edfgf_choice_text( GF_Field $field, string $value ): ?string {
	foreach ( (array) $field->choices as $choice ) {
		if ( is_array( $choice ) && (string) ( $choice['value'] ?? '' ) === $value ) {
			$text = trim( wp_strip_all_tags( (string) ( $choice['text'] ?? '' ) ) );
			return '' !== $text ? $text : null;
		}
	}
	return null;
}

/**
 * A List field: items separated by commas, or one line per row when it has columns.
 *
 * @param string|array $raw
 */
function edfgf_format_list( $raw, string $new_line ): string {
	$rows = is_array( $raw ) ? $raw : GFCommon::maybe_unserialize( $raw );
	if ( ! is_array( $rows ) ) {
		return is_scalar( $rows ) ? (string) $rows : '';
	}

	$out         = [];
	$has_columns = false;
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			$out[] = is_scalar( $row ) ? (string) $row : '';
			continue;
		}
		$has_columns = true;
		$cells       = [];
		foreach ( $row as $column => $cell ) {
			if ( is_scalar( $cell ) && '' !== (string) $cell ) {
				$cells[] = $column . ': ' . $cell;
			}
		}
		$out[] = implode( ', ', $cells );
	}
	$out = array_filter( $out, static fn( $line ) => '' !== $line );
	return implode( $has_columns ? $new_line : ', ', $out );
}

/**
 * The files in a File Upload or Post Image field.
 *
 * @param bool $stored_url True for the address as stored, as Gravity Forms exports
 *                         it. Otherwise its download link, as Gravity Forms puts in
 *                         notification emails.
 * @return array<int,array{name:string,url:string}>
 */
function edfgf_value_files( ?object $field, array $entry, string $key, bool $stored_url = false ): array {
	$raw = $entry[ $key ] ?? '';
	if ( ! $field instanceof GF_Field || ! is_string( $raw ) || '' === $raw ) {
		return [];
	}
	$type = $field->get_input_type();
	if ( 'fileupload' !== $type && 'post_image' !== $type ) {
		return [];
	}

	if ( 'post_image' === $type ) {
		// Stored as "url|:|title|:|caption|:|description|:|alt".
		$urls = [ explode( '|:|', $raw )[0] ];
	} else {
		$urls = json_decode( $raw, true );
		$urls = is_array( $urls ) ? $urls : [ $raw ];
	}

	$files = [];
	foreach ( $urls as $url ) {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			continue;
		}
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$files[] = [
			'name' => rawurldecode( wp_basename( '' !== $path ? $path : $url ) ),
			'url'  => ( ! $stored_url && method_exists( $field, 'get_download_url' ) )
				? str_replace( ' ', '%20', (string) $field->get_download_url( $url, false, (int) ( $entry['id'] ?? 0 ) ) )
				: $url,
		];
	}
	return $files;
}

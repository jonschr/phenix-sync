<?php

/** Decode only complete saved responses; never mistake missing data for deletions. */
function phenixsync_decode_diff_response( $entry ) {
	if ( ! empty( $entry['raw_response_preview_truncated'] ) || empty( $entry['raw_response_preview'] ) ) {
		return new WP_Error( 'incomplete_response', 'A complete saved response is unavailable for this comparison.' );
	}
	if ( 200 !== (int) ( $entry['response_code'] ?? 0 ) ) {
		return new WP_Error( 'failed_response', 'This comparison includes a failed API request. View its details instead.' );
	}
	$raw = $entry['raw_response_preview'];
	$encoding = $entry['raw_response_preview_encoding'] ?? '';
	if ( in_array( $encoding, array( 'base64', 'gzip+base64' ), true ) ) {
		$raw = base64_decode( $raw, true );
	}
	if ( false !== $raw && 'gzip+base64' === $encoding ) {
		$raw = function_exists( 'gzdecode' ) ? @gzdecode( $raw, 2 * MB_IN_BYTES ) : false;
	}
	if ( false === $raw || strlen( $raw ) > 2 * MB_IN_BYTES ) {
		return new WP_Error( 'unreadable_response', 'The saved response could not be decoded or is too large to compare (2 MB limit).' );
	}
	$decoded = json_decode( phenixsync_redact_debug_response_passwords( $raw ) );
	if ( JSON_ERROR_NONE !== json_last_error() ) {
		return new WP_Error( 'invalid_json', 'This comparison includes a response that is not valid JSON. View its details instead.' );
	}
	return $decoded;
}

/** Project a response onto the fields displayed/saved for the corresponding content type. */
function phenixsync_diff_records( $value, $type ) {
	$records = 'locations' === $type && is_object( $value ) ? ( $value->locations ?? null ) : $value;
	if ( ! is_array( $records ) ) {
		return new WP_Error( 'unexpected_records', 'This response does not contain a comparable list of records.' );
	}
	$result = array();
	foreach ( $records as $record ) {
		$record = is_object( $record ) ? get_object_vars( $record ) : array();
		$id_key = 'locations' === $type ? 'S3_index' : 'S3_tenantID';
		if ( ! isset( $record[ $id_key ] ) || ! is_scalar( $record[ $id_key ] ) || isset( $result[ (string) $record[ $id_key ] ] ) ) {
			return new WP_Error( 'invalid_records', 'This response has missing or duplicate record IDs and cannot be compared safely.' );
		}
		$fields = array();
		if ( 'locations' === $type ) {
			// Use the same location fields as the backend metadata panel, excluding API bookkeeping.
			foreach ( $record as $key => $field ) {
				$key = sanitize_key( $key );
				if ( isset( phenixsync_get_location_meta_fields()[ $key ] ) ) {
					$fields[ $key ] = null === $field ? '' : sanitize_text_field( $field );
				}
			}
		} else {
			$fields['salon_name'] = substr( wp_strip_all_tags( sanitize_text_field( $record['salon_name'] ?? '' ) ), 0, 100 );
			$fields['s3_location_id'] = (string) (int) ( $record['S3_locationID'] ?? 0 );
			foreach ( array( 'name', 'phone', 'x', 'location_name' ) as $key ) {
				$fields[ $key ] = sanitize_text_field( $record[ $key ] ?? '' );
			}
			$fields['email'] = sanitize_email( $record['email'] ?? '' );
			foreach ( array( 'profile_image', 'instagram', 'facebook', 'website', 'photo' ) as $key ) {
				$fields[ $key ] = esc_url_raw( $record[ $key ] ?? '' );
			}
			$fields['booking_link'] = phenixsync_clean_booking_link( $record['booking_link'] ?? '' );
			$fields['bio'] = sanitize_textarea_field( $record['bio'] ?? '' );
			$suites = array();
			foreach ( is_array( $record['suites'] ?? null ) ? $record['suites'] : array() as $suite ) {
				if ( isset( $suite->suite_name ) ) { $suites[] = $suite->suite_name; }
			}
			$fields['suites'] = sanitize_text_field( implode( ', ', $suites ) );
			$fields['gallery'] = phenixsync_process_gallery_data( json_decode( wp_json_encode( $record['gallery'] ?? array() ), true ) );
			// Only category names affect the services taxonomy; dates/IDs on service records do not.
			$fields['services'] = null;
			if ( isset( $record['standard_services'] ) && is_array( $record['standard_services'] ) ) {
				$services = array();
				foreach ( $record['standard_services'] as $service ) {
					if ( ! empty( $service->standard_category ) ) {
						$services[] = str_replace( '-', ' ', ucwords( strtolower( $service->standard_category ) ) );
					}
				}
				$fields['services'] = array_values( array_unique( $services ) );
				sort( $fields['services'], SORT_STRING );
			}
		}
		ksort( $fields );
		$result[ (string) $record[ $id_key ] ] = $fields;
	}
	ksort( $result, SORT_NATURAL );
	return $result;
}

/** Keep long biographies/URLs available without filling the entire differences view. */
function phenixsync_diff_value_html( $value ) {
	$text = is_array( $value ) ? implode( "\n", $value ) : ( null === $value ? 'Not supplied' : (string) $value );
	if ( '' === $text ) { return '<em>Empty</em>'; }
	$escaped = esc_html( $text );
	return strlen( $text ) > 240
		? '<details><summary>Show full value (' . strlen( $text ) . ' characters)</summary><div>' . $escaped . '</div></details>'
		: $escaped;
}

/** Return only changed site fields; shared by the history label and detailed comparison. */
function phenixsync_compare_debug_responses( $previous, $selected, $type ) {
	$values = array();
	foreach ( array( $previous, $selected ) as $entry ) {
		$value = phenixsync_decode_diff_response( $entry );
		if ( ! is_wp_error( $value ) ) { $value = phenixsync_diff_records( $value, $type ); }
		if ( is_wp_error( $value ) ) { return $value; }
		$values[] = $value;
	}
	$changes = array();
	foreach ( array_unique( array_merge( array_keys( $values[0] ), array_keys( $values[1] ) ) ) as $id ) {
		$before = $values[0][ $id ] ?? array();
		$after = $values[1][ $id ] ?? array();
		$keys = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			if ( isset( $values[0][ $id ], $values[1][ $id ] ) && ( $before[ $key ] ?? '' ) === ( $after[ $key ] ?? '' ) ) { continue; }
			if ( ! isset( $values[0][ $id ], $values[1][ $id ] ) ) {
				$value = isset( $values[1][ $id ] ) ? ( $after[ $key ] ?? '' ) : ( $before[ $key ] ?? '' );
				if ( '' === $value || null === $value || array() === $value ) { continue; }
			}
			$keys[] = $key;
		}
		if ( $keys ) {
			$changes[ $id ] = array( 'before' => $before, 'after' => $after, 'keys' => $keys, 'had_record' => isset( $values[0][ $id ] ), 'has_record' => isset( $values[1][ $id ] ) );
		}
	}
	return $changes;
}

/** Compare only changed site fields, grouped by the actual location/professional ID. */
function phenixsync_render_response_diff( $previous, $selected, $type ) {
	$changes = phenixsync_compare_debug_responses( $previous, $selected, $type );
	if ( is_wp_error( $changes ) ) { return '<p>' . esc_html( $changes->get_error_message() ) . '</p>'; }
	$intro = '<p>Site fields from the previous response (' . esc_html( phenixsync_format_debug_time( $previous ) ) . ') compared with this response (' . esc_html( phenixsync_format_debug_time( $selected ) ) . '). Only changed records and fields are shown. API timestamps and unused fields are excluded. This does not compare against current site data.</p>';
	$html = '';
	$changed_count = count( $changes );
	foreach ( $changes as $id => $change ) {
		$before = $change['before'];
		$after = $change['after'];
		$rows = '';
		foreach ( $change['keys'] as $key ) {
			$label = 'locations' === $type ? ( phenixsync_get_location_meta_fields()[ $key ]['label'] ?? $key ) : ucwords( str_replace( '_', ' ', $key ) );
			$rows .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td class="diff-deletedline">' . ( $change['had_record'] ? phenixsync_diff_value_html( $before[ $key ] ?? '' ) : '<em>Record absent</em>' ) . '</td><td class="diff-addedline">' . ( $change['has_record'] ? phenixsync_diff_value_html( $after[ $key ] ?? '' ) : '<em>Record absent</em>' ) . '</td></tr>';
		}
		if ( '' === $rows ) { continue; }
		$identity = $after ?: $before;
		$name = 'locations' === $type ? ( $identity['location_name'] ?? '' ) : ( $identity['salon_name'] ?: ( $identity['name'] ?? '' ) );
		$status = ! $change['had_record'] ? 'Only in this response' : ( ! $change['has_record'] ? 'Only in previous response' : 'Changed' );
		$heading = ( 'locations' === $type ? 'Location' : 'Professional' ) . ' ' . $id . ( $name ? ' — ' . $name : '' );
		$html .= '<section class="phenixsync-record-diff"><h3>' . esc_html( $heading ) . '</h3><p>' . esc_html( $status ) . '</p><table class="widefat striped"><thead><tr><th scope="col">Field</th><th scope="col">Previous response</th><th scope="col">This response</th></tr></thead><tbody>' . $rows . '</tbody></table></section>';
	}
	return $intro . ( $html ? '<p><strong>' . $changed_count . ' changed ' . ( 'locations' === $type ? 'location(s)' : 'professional(s)' ) . '</strong></p><div class="phenixsync-response-diff">' . $html . '</div>' : '<p><strong>No differences found.</strong></p>' );
}

/** Read-only, authorized comparison of two retained entries for the same location/type. */
function phenixsync_ajax_sync_debug_diff() {
	check_ajax_referer( 'phenixsync_sync_nonce', 'nonce' );
	$post_id = absint( $_POST['post_id'] ?? 0 );
	$type = sanitize_key( wp_unslash( $_POST['sync_type'] ?? '' ) );
	$hash = sanitize_text_field( wp_unslash( $_POST['entry_hash'] ?? '' ) );
	if ( 'locations' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		wp_send_json_error( 'You cannot view sync history for this location.', 403 );
	}
	if ( ! in_array( $type, array( 'locations', 'professionals' ), true ) ) {
		wp_send_json_error( 'Invalid sync type.', 400 );
	}
	$history = phenixsync_get_sync_debug_details( $post_id, $type );
	foreach ( $history as $index => $entry ) {
		// Use the entry contents rather than its position, which shifts when a new sync finishes.
		if ( hash_equals( hash( 'sha256', wp_json_encode( $entry ) ), $hash ) ) {
			if ( ! isset( $history[ $index + 1 ] ) ) {
				wp_send_json_success( '<p>No earlier response is retained for this entry.</p>' );
			}
			wp_send_json_success( phenixsync_render_response_diff( $history[ $index + 1 ], $entry, $type ) );
		}
	}
	wp_send_json_error( 'This entry is no longer retained. Refresh the page to see the latest history.', 404 );
}
add_action( 'wp_ajax_phenixsync_sync_debug_diff', 'phenixsync_ajax_sync_debug_diff' );

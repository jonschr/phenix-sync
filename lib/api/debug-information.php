<?php

// we need to add to the backend editor for each website, and we want to show the meta information there.

function phenix_add_professionals_sync_information_to_locations() {
	add_meta_box(
		'phenix_professionals_sync_debug_information',
		'Professionals Sync Debug Information',
		'phenix_professionals_info_on_locations_callback',
		'locations',
		'normal',
		'high'
	);

	add_meta_box(
		'phenix_locations_sync_debug_information',
		'Location Sync Debug Information',
		'phenix_locations_sync_debug_information_callback',
		'locations',
		'normal',
		'high'
	);
}
add_action( 'add_meta_boxes', 'phenix_add_professionals_sync_information_to_locations' );

/** Encode a debug payload as valid, pretty JSON for the foldable response viewer. */
function phenixsync_encode_debug_json_preview( $payload ) {
	$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
	$preview = wp_json_encode( $payload, $flags );

	if ( is_string( $preview ) && '' !== $preview ) {
		return $preview;
	}

	// Preserve a valid JSON document even if an unexpected value cannot be encoded.
	return '{"debug_error":"The response preview could not be encoded."}';
}

/**
 * Redact password values in a raw JSON response without decoding another copy
 * of the complete payload into a PHP array.
 *
 * @param string $raw_response Raw API response.
 * @return string
 */
function phenixsync_redact_debug_response_passwords( $raw_response ) {
	if ( '' === $raw_response ) {
		return '';
	}

	$redacted = preg_replace_callback(
		'/("(?:password|api_password|phenix_api_password)"\s*:\s*)"(?:\\\\.|[^"\\\\])*"/i',
		function ( $matches ) {
			return $matches[1] . '"[redacted]"';
		},
		$raw_response
	);

	return is_string( $redacted ) ? $redacted : $raw_response;
}

/**
 * Build a complete compressed response record for the debug table.
 *
 * Existing rows used plain base64 and may contain a truncated preview. The
 * renderer supports both formats so deployment does not invalidate history.
 *
 * @param string $raw_response Raw API response.
 * @return array
 */
function phenixsync_build_compressed_debug_response( $raw_response ) {
	$raw_response = is_string( $raw_response ) ? $raw_response : '';
	$raw_response = phenixsync_redact_debug_response_passwords( $raw_response );
	$compressed   = function_exists( 'gzencode' ) ? gzencode( $raw_response, 6 ) : false;

	if ( false !== $compressed ) {
		return array(
			'raw_response_preview'           => base64_encode( $compressed ),
			'raw_response_preview_encoding'  => 'gzip+base64',
			'raw_response_preview_truncated' => false,
			'raw_response_preview_bytes'     => strlen( $raw_response ),
			'raw_response_compressed_bytes'  => strlen( $compressed ),
		);
	}

	// Very old or unusually configured PHP installations may lack zlib.
	return array(
		'raw_response_preview'           => base64_encode( $raw_response ),
		'raw_response_preview_encoding'  => 'base64',
		'raw_response_preview_truncated' => false,
		'raw_response_preview_bytes'     => strlen( $raw_response ),
		'raw_response_compressed_bytes'  => strlen( $raw_response ),
	);
}

function phenix_professionals_info_on_locations_callback( $post ) {
	phenixsync_render_sync_debug_panel(
		phenixsync_get_sync_debug_details( $post->ID, 'professionals' ),
		get_post_meta( $post->ID, 's3_index', true ),
		'professionals',
		$post->ID
	);
}

/** Render the location API debug panel. */
function phenix_locations_sync_debug_information_callback( $post ) {
	phenixsync_render_sync_debug_panel(
		phenixsync_get_sync_debug_details( $post->ID, 'locations' ),
		get_post_meta( $post->ID, 's3_index', true ),
		'locations',
		$post->ID
	);
}

/** Render a compact, readable history of sync requests. */
function phenixsync_render_sync_debug_panel( $details, $s3_index, $sync_type, $location_post_id = 0 ) {
	if ( ! is_array( $details ) || empty( $details ) ) {
		echo '<p>No ' . esc_html( $sync_type ) . ' sync requests have been recorded for this location yet.</p>';
		return;
	}

	echo '<p><strong>Location S3 Index:</strong> ' . esc_html( $s3_index ? $s3_index : 'n/a' ) . '</p>';
	echo '<table class="widefat striped phenixsync-debug-table"><thead><tr><th>Details</th><th>When</th><th>Source</th><th>Location ID</th><th>Result</th><th>Response</th><th>Records</th></tr></thead><tbody>';
	$source_labels = array(
		'daily'           => 'Daily',
		'manual'          => 'Manual backend',
		'external'        => 'External request',
		'automatic_retry' => 'Automatic retry',
	);
	$diff_modal_id = 'phenixsync-differences-' . sanitize_html_class( $sync_type );
	$modals = '';
	foreach ( $details as $index => $request ) {
		if ( ! is_array( $request ) ) {
			continue;
		}
		$source_label = $source_labels[ $request['source'] ?? '' ] ?? 'Unknown';
		$code = isset( $request['response_code'] ) ? (string) $request['response_code'] : 'n/a';
		$shape = isset( $request['response_shape'] ) ? $request['response_shape'] : 'n/a';
		$count = 'professionals' === $sync_type ? ( isset( $request['professional_count'] ) ? $request['professional_count'] : 0 ) : ( isset( $request['location_count'] ) ? $request['location_count'] : 0 );
		$modal_id = 'phenixsync-debug-modal-' . sanitize_html_class( $sync_type ) . '-' . absint( $index );
		$diff_link = $location_post_id ? '<br><a href="#' . esc_attr( $diff_modal_id ) . '" class="phenixsync-debug-modal-open" data-phenixsync-diff data-post-id="' . absint( $location_post_id ) . '" data-sync-type="' . esc_attr( $sync_type ) . '" data-entry-hash="' . esc_attr( hash( 'sha256', wp_json_encode( $request ) ) ) . '">View differences</a>' : '';
		if ( $location_post_id ) {
			if ( ! isset( $details[ $index + 1 ] ) ) {
				$diff_link = '<br><span>No earlier response</span>';
			} else {
				$changes = phenixsync_compare_debug_responses( $details[ $index + 1 ], $request, $sync_type );
				if ( is_wp_error( $changes ) ) {
					$diff_link = '<br><span title="' . esc_attr( $changes->get_error_message() ) . '">Comparison unavailable</span>';
				} elseif ( ! $changes ) {
					$diff_link = '<br><span>No differences found</span>';
				}
			}
		}
		echo '<tr><td><a href="#' . esc_attr( $modal_id ) . '" class="phenixsync-debug-modal-open">View details</a>' . $diff_link . '</td><td>' . esc_html( phenixsync_format_debug_time( $request ) ) . '</td><td>' . esc_html( $source_label ) . '</td><td>' . esc_html( $request['requested_location_id'] ?? 'Unknown' ) . '</td><td>' . esc_html( $code ) . '</td><td>' . esc_html( $shape ) . '</td><td>' . esc_html( $count ) . '</td></tr>';
		ob_start();
		echo '<div id="' . esc_attr( $modal_id ) . '" class="phenixsync-debug-modal" role="dialog" aria-modal="true" aria-labelledby="' . esc_attr( $modal_id ) . '-title" aria-hidden="true" hidden><div class="phenixsync-debug-modal-backdrop" data-phenixsync-modal-close></div><div class="phenixsync-debug-modal-dialog" role="document" tabindex="-1"><div class="phenixsync-debug-modal-header"><h2 id="' . esc_attr( $modal_id ) . '-title">' . esc_html( ucfirst( $sync_type ) ) . ' sync request</h2><button type="button" class="button-link phenixsync-debug-modal-close" aria-label="Close details" data-phenixsync-modal-close>&times;</button></div><div class="phenixsync-debug-modal-content">';
		echo '<dl class="phenixsync-debug-details">';
		foreach ( array( 'requested_location_id' => 'Requested location ID', 'incoming_route' => 'Incoming REST route', 'response_size' => 'Response size', 'raw_response_preview_bytes' => 'Saved response bytes', 'raw_response_compressed_bytes' => 'Compressed bytes', 'raw_response_preview_truncated' => 'Preview truncated', 'api_status' => 'API status', 'request_error' => 'Request error', 'json_error' => 'JSON error', 'top_level_keys' => 'Top-level keys' ) as $key => $label ) {
			$detail_value = $request[ $key ] ?? '';

			if ( empty( $detail_value ) && 0 !== $detail_value && '0' !== $detail_value ) {
				continue;
			}

			$value = is_array( $detail_value ) ? implode( ', ', $detail_value ) : $detail_value;
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl>';
		if ( ! empty( $request['raw_response_preview'] ) ) {
			phenixsync_render_debug_response_preview(
				$request['raw_response_preview'],
				isset( $request['raw_response_preview_encoding'] ) ? $request['raw_response_preview_encoding'] : ''
			);
		}
		echo '</div></div></div>';
		$modals .= ob_get_clean();
	}
	echo '</tbody></table>';
	if ( $location_post_id ) {
		$modals .= '<div id="' . esc_attr( $diff_modal_id ) . '" class="phenixsync-debug-modal" role="dialog" aria-modal="true" aria-labelledby="' . esc_attr( $diff_modal_id ) . '-title" aria-hidden="true" hidden><div class="phenixsync-debug-modal-backdrop" data-phenixsync-modal-close></div><div class="phenixsync-debug-modal-dialog" role="document" tabindex="-1"><div class="phenixsync-debug-modal-header"><h2 id="' . esc_attr( $diff_modal_id ) . '-title">' . esc_html( ucfirst( $sync_type ) ) . ' response differences</h2><button type="button" class="button-link phenixsync-debug-modal-close" aria-label="Close differences" data-phenixsync-modal-close>&times;</button></div><div class="phenixsync-debug-modal-content" data-phenixsync-diff-content aria-live="polite"></div></div></div>';
	}
	echo $modals; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated and escaped above.
}

/** Render a saved response as a syntax-coloured, foldable JSON tree when possible. */
function phenixsync_render_debug_response_preview( $preview, $encoding = '' ) {
	if ( in_array( $encoding, array( 'base64', 'gzip+base64' ), true ) ) {
		$decoded_preview = base64_decode( $preview, true );
		if ( false === $decoded_preview ) {
			echo '<pre class="phenixsync-debug-preview">The saved response preview could not be decoded.</pre>';
			return;
		}
		$preview = $decoded_preview;
	}

	if ( 'gzip+base64' === $encoding ) {
		$decompressed_preview = function_exists( 'gzdecode' ) ? @gzdecode( $preview ) : false;
		if ( false === $decompressed_preview ) {
			echo '<pre class="phenixsync-debug-preview">The saved compressed response could not be decompressed.</pre>';
			return;
		}
		$preview = $decompressed_preview;
	}

	$decoded = json_decode( $preview, true );

	if ( JSON_ERROR_NONE !== json_last_error() ) {
		echo '<pre class="phenixsync-debug-preview">' . esc_html( $preview ) . '</pre>';
		return;
	}

	echo '<p class="phenixsync-debug-json-controls"><button type="button" class="button-link" data-phenixsync-json-collapse>Collapse all</button><span aria-hidden="true"> | </span><button type="button" class="button-link" data-phenixsync-json-expand>Expand all</button></p>';
	echo '<div class="phenixsync-debug-json" role="region" aria-label="Response preview">';
	phenixsync_render_debug_json_value( $decoded );
	echo '</div>';
}

/** Render one JSON value, allowing nested objects and lists to be folded independently. */
function phenixsync_render_debug_json_value( $value, $depth = 0 ) {
	if ( is_array( $value ) ) {
		$is_list = phenixsync_is_sequential_array( $value );
		$open_char = $is_list ? '[' : '{';
		$close_char = $is_list ? ']' : '}';
		$count = count( $value );

		if ( 0 === $count ) {
			echo '<span class="phenixsync-json-punctuation">' . esc_html( $open_char . $close_char ) . '</span>';
			return;
		}

		echo '<details class="phenixsync-json-group" open>';
		echo '<summary><span class="phenixsync-json-punctuation">' . esc_html( $open_char ) . '</span> <span class="phenixsync-json-count">' . esc_html( $count . ( $is_list ? ' items' : ' fields' ) ) . '</span></summary>';
		echo '<ul class="phenixsync-json-children">';
		$position = 0;
		foreach ( $value as $key => $item ) {
			echo '<li class="phenixsync-json-line">';
			if ( ! $is_list ) {
				echo '<span class="phenixsync-json-key">' . esc_html( wp_json_encode( (string) $key ) ) . '</span><span class="phenixsync-json-punctuation">: </span>';
			}
			phenixsync_render_debug_json_value( $item, $depth + 1 );
			if ( $position < $count - 1 ) {
				echo '<span class="phenixsync-json-punctuation">,</span>';
			}
			echo '</li>';
			$position++;
		}
		echo '</ul><span class="phenixsync-json-punctuation">' . esc_html( $close_char ) . '</span></details>';
		return;
	}

	if ( is_bool( $value ) || null === $value ) {
		echo '<span class="phenixsync-json-literal">' . esc_html( wp_json_encode( $value ) ) . '</span>';
		return;
	}

	$class = is_numeric( $value ) ? 'phenixsync-json-number' : 'phenixsync-json-string';
	echo '<span class="' . esc_attr( $class ) . '">' . esc_html( wp_json_encode( $value ) ) . '</span>';
}

/** Format a stored UTC sync timestamp in the WordPress site's configured timezone. */
function phenixsync_format_debug_time( $request ) {
	$timestamp = isset( $request['response_timestamp'] ) ? absint( $request['response_timestamp'] ) : 0;
	if ( ! $timestamp && ! empty( $request['response_time_gmt'] ) ) {
		$timestamp = strtotime( $request['response_time_gmt'] . ' UTC' );
	}
	if ( ! $timestamp && ! empty( $request['response_time'] ) ) {
		$timestamp = strtotime( $request['response_time'] . ' UTC' );
	}
	return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $timestamp ) : 'n/a';
}

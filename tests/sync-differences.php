<?php
/** Run with wp eval-file tests/sync-differences.php. Read-only; no API requests. */
function phenix_diff_expect( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function phenix_diff_entry( $json, $encoding = 'gzip+base64' ) {
	$preview = $json;
	if ( 'gzip+base64' === $encoding ) { $preview = base64_encode( gzencode( $json ) ); }
	if ( 'base64' === $encoding ) { $preview = base64_encode( $json ); }
	return array( 'response_code' => 200, 'raw_response_preview' => $preview, 'raw_response_preview_encoding' => $encoding, 'response_timestamp' => 1796328000 );
}
$before = phenix_diff_entry( '[{"S3_tenantID":1,"name":"Alice","phone":"111","updated":"yesterday","suites":[{"suite_name":"101","updated":"yesterday"}]},{"S3_tenantID":2,"name":"Bob"}]' );
$reordered = phenix_diff_entry( '[{"name":"Bob","S3_tenantID":2},{"updated":"today","phone":"111","name":"Alice","S3_tenantID":1,"suites":[{"suite_name":"101","updated":"today"}]}]', 'base64' );
phenix_diff_expect( false !== strpos( phenixsync_render_response_diff( $before, $reordered, 'professionals' ), 'No differences found' ), 'Order and API timestamps must not cause changes.' );
$changed = phenix_diff_entry( '[{"S3_tenantID":1,"name":"Alice","phone":"222","updated":"today","suites":[{"suite_name":"101"}]},{"S3_tenantID":3,"name":"Carol"}]', '' );
$html = phenixsync_render_response_diff( $before, $changed, 'professionals' );
foreach ( array( '111', '222', 'Bob', 'Carol', 'Professional 1', 'Professional 2', 'Professional 3', 'diff-deletedline', 'diff-addedline', 'Only in this response', 'Only in previous response' ) as $expected ) {
	phenix_diff_expect( false !== strpos( $html, $expected ), 'Missing meaningful diff: ' . $expected );
}
foreach ( array( '>Updated<', '>Suites<', '>Bio<', '>Email<' ) as $noise ) {
	phenix_diff_expect( false === strpos( $html, $noise ), 'Unchanged/unused/empty fields must be hidden: ' . $noise );
}
$location_before = phenix_diff_entry( '{"requested_at":"yesterday","locations":[{"S3_index":643,"city":"Old city","updated":"yesterday","suites":[{"updated":"yesterday"}]}]}' );
$location_after = phenix_diff_entry( '{"requested_at":"today","locations":[{"updated":"today","city":"New city","S3_index":643,"suites":[{"updated":"today"}]}]}' );
$html = phenixsync_render_response_diff( $location_before, $location_after, 'locations' );
phenix_diff_expect( false !== strpos( $html, 'Old city' ) && false !== strpos( $html, 'New city' ) && false === strpos( $html, 'requested_at' ) && false === strpos( $html, '>Suites<' ) && false === strpos( $html, '>S3 Index<' ), 'Location view must show only changed location metadata.' );
// Transformations must match the saved fields, including suite names, gallery URLs, and categories.
$pro = phenix_diff_entry( '[{"S3_tenantID":1,"booking_link":"none","standard_services":[{"standard_category":"HAIR-COLOR","date":"yesterday"}],"gallery":[{"image":"https://example.com/photo.jpg","date":"yesterday"}]}]' );
$same = phenix_diff_entry( '[{"S3_tenantID":1,"booking_link":"https://none/","standard_services":[{"standard_category":"hair-color","date":"today"}],"gallery":[{"url":"https://example.com/photo.jpg","date":"today"}]}]' );
phenix_diff_expect( false !== strpos( phenixsync_render_response_diff( $pro, $same, 'professionals' ), 'No differences' ), 'Normalization should compare values actually saved, not raw bookkeeping.' );
$bio = phenix_diff_entry( wp_json_encode( array( array( 'S3_tenantID' => 1, 'bio' => str_repeat( 'Long bio. ', 50 ) ) ) ) );
phenix_diff_expect( false !== strpos( phenixsync_render_response_diff( $pro, $bio, 'professionals' ), 'Show full value' ), 'Long values should be expandable.' );
foreach ( array( array(), array_merge( $before, array( 'raw_response_preview_truncated' => true ) ), array_merge( $before, array( 'response_code' => 500 ) ), array_merge( $before, array( 'raw_response_preview' => 'invalid-base64!' ) ), array_merge( $before, array( 'raw_response_preview' => base64_encode( 'not gzip' ) ) ), phenix_diff_entry( 'not JSON', '' ), phenix_diff_entry( str_repeat( 'x', 2 * MB_IN_BYTES + 1 ) ) ) as $entry ) {
	phenix_diff_expect( is_wp_error( phenixsync_decode_diff_response( $entry ) ), 'Incomplete, failed, corrupt, or oversized responses must not be compared.' );
}
phenix_diff_expect( is_wp_error( phenixsync_diff_records( json_decode( '[{"S3_tenantID":1},{"S3_tenantID":1}]' ), 'professionals' ) ), 'Duplicate IDs must not silently drop records.' );
phenix_diff_expect( is_wp_error( phenixsync_diff_records( json_decode( '{"status":"error"}' ), 'professionals' ) ), 'Unexpected responses must not appear as deletions.' );
$unsafe = phenix_diff_entry( '[{"S3_tenantID":1,"bio":"<script>alert(1)</script>Text","password":"secret-test"}]' );
$html = phenixsync_render_response_diff( phenix_diff_entry( '[]' ), $unsafe, 'professionals' );
phenix_diff_expect( false === strpos( $html, '<script>' ) && false === strpos( $html, 'secret-test' ), 'Diff must not expose executable HTML or passwords.' );
ob_start();
phenixsync_render_sync_debug_panel( array( $before, $changed ), '643', 'professionals', 123 );
$panel = ob_get_clean();
phenix_diff_expect( substr_count( $panel, '>View differences</a>' ) === 1 && false !== strpos( $panel, 'data-entry-hash=' ) && false !== strpos( $panel, 'data-phenixsync-diff-content' ), 'Only changed, comparable entries should link to the differences dialog.' );
ob_start();
phenixsync_render_sync_debug_panel( array( $reordered, $before ), '643', 'professionals', 123 );
$panel = ob_get_clean();
phenix_diff_expect( false !== strpos( $panel, '>No differences found</span>' ) && false === strpos( $panel, '>View differences</a>' ) && false !== strpos( $panel, 'No earlier response' ), 'Identical site data should show plain text, not a differences link.' );
ob_start();
phenixsync_render_sync_debug_panel( array( array(), $before ), '643', 'professionals', 123 );
$panel = ob_get_clean();
phenix_diff_expect( false !== strpos( $panel, 'Comparison unavailable' ) && false === strpos( $panel, 'No differences found' ), 'An unavailable comparison must not be labeled unchanged.' );
echo "Sync differences checks passed.\n";

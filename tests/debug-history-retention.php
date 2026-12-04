<?php
/** Run on a local Cove site: wp eval-file tests/debug-history-retention.php. Writes are rolled back. */
if ( 'https://phenix.localhost:8453' !== get_option( 'home' ) ) {
	throw new RuntimeException( 'This retention check is restricted to the local Phenix site.' );
}
if ( ! phenixsync_ensure_debug_table() ) { throw new RuntimeException( 'Debug table unavailable.' ); }
global $wpdb;
$table = phenixsync_debug_table_name();
$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ) );
if ( ! $status || 'InnoDB' !== $status->Engine ) { throw new RuntimeException( 'Rollback requires an InnoDB debug table.' ); }
$post_id = phenixsync_locations_get_post_by_external_id( '643' );
if ( ! $post_id || PHENIXSYNC_DEBUG_HISTORY_LIMIT !== 10 ) { throw new RuntimeException( 'Expected local location and retention limit are required.' ); }
$before = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE location_post_id = %d ORDER BY id", $post_id ), ARRAY_A );
$wpdb->query( 'START TRANSACTION' );
try {
	foreach ( array( 'locations', 'professionals' ) as $type ) {
		for ( $i = 0; $i < 12; $i++ ) {
			if ( ! phenixsync_store_sync_debug_details( $post_id, $type, array( 'response_timestamp' => time() + $i, 'retention_test' => $i ), 'retention-test-' . $i ) ) {
				throw new RuntimeException( 'Could not insert temporary history.' );
			}
		}
		$history = phenixsync_get_stored_sync_debug_details( $post_id, $type );
		if ( count( $history ) !== 10 || $history[0]['retention_test'] !== 11 || $history[9]['retention_test'] !== 2 ) {
			throw new RuntimeException( 'Retention must keep exactly the latest ten entries per type.' );
		}
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
}
$after = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE location_post_id = %d ORDER BY id", $post_id ), ARRAY_A );
if ( $before !== $after ) { throw new RuntimeException( 'History changed despite rollback.' ); }
echo "Ten-entry retention checks passed; original history restored.\n";

<?php
/** Run on a local Cove site: wp eval-file tests/location-admin-search.php. Read-only. */
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'edit-locations' );

$original_main_query = $GLOBALS['wp_the_query'];
try {
	$query = new WP_Query();
	$GLOBALS['wp_the_query'] = $query;
	$query->parse_query( array( 'post_type' => 'locations', 's' => '643' ) );
	if ( false !== apply_filters( 'relevanssi_search_ok', true, $query ) ) {
		throw new RuntimeException( 'Numeric location searches must use native S3 SQL.' );
	}

	foreach ( array( 'West Des Moines', '643a', '' ) as $term ) {
		$query->parse_query( array( 'post_type' => 'locations', 's' => $term ) );
		if ( true !== phenix_locations_admin_s3_search_use_native_query( true, $query ) ) {
			throw new RuntimeException( 'Non-numeric searches must retain their existing search behavior.' );
		}
	}
	$query->parse_query( array( 'post_type' => 'professionals', 's' => '643' ) );
	if ( true !== phenix_locations_admin_s3_search_use_native_query( true, $query ) ) {
		throw new RuntimeException( 'Professional searches must remain unchanged.' );
	}
	$secondary = new WP_Query();
	$secondary->parse_query( array( 'post_type' => 'locations', 's' => '643' ) );
	if ( true !== phenix_locations_admin_s3_search_use_native_query( true, $secondary ) ) {
		throw new RuntimeException( 'Secondary queries must remain unchanged.' );
	}

	// Compare the real admin search against an independent exact-meta query.
	$expected = get_posts( array( 'post_type' => 'locations', 'post_status' => 'publish', 'meta_key' => 's3_index', 'meta_value' => '643', 'fields' => 'ids', 'numberposts' => -1 ) );
	$query->query( array( 'post_type' => 'locations', 'post_status' => 'publish', 's' => '643', 'fields' => 'ids', 'posts_per_page' => -1 ) );
	$actual = $query->posts;
	sort( $expected );
	sort( $actual );
	if ( $actual !== $expected ) {
		throw new RuntimeException( 'Admin search results did not match exact S3 metadata.' );
	}
	set_current_screen( 'front' );
	if ( true !== phenix_locations_admin_s3_search_use_native_query( true, $query ) ) {
		throw new RuntimeException( 'Frontend searches must remain unchanged.' );
	}
	echo "Location admin search checks passed.\n";
} finally {
	$GLOBALS['wp_the_query'] = $original_main_query;
}

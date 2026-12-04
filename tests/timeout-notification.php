<?php
/** Run with wp eval-file tests/timeout-notification.php. No real HTTP requests or emails. */
$mail = array();
$intercept_request = function( $pre, $args, $url ) {
	if ( '/utilities/phenix_portal_locations_sender.aspx' === wp_parse_url( $url, PHP_URL_PATH ) ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60000 milliseconds' );
	}
	return $pre;
};
$intercept_mail = function( $pre, $attributes ) use ( &$mail ) {
	$mail[] = $attributes;
	return true;
};
add_filter( 'pre_http_request', $intercept_request, 10, 3 );
add_filter( 'pre_wp_mail', $intercept_mail, 10, 2 );
try {
	$result = phenixsync_locations_api_request_with_debug( '643' );
	if ( count( $mail ) !== 2 || empty( $result['debug']['request_error'] ) ) {
		throw new RuntimeException( 'Timeout must record the error and notify both configured recipients.' );
	}
	foreach ( $mail as $message ) {
		if ( false === strpos( $message['subject'], 'S3_index: 643' ) || false === strpos( $message['message'], 'NOTE: The request TIMED OUT.' ) || false === strpos( $message['message'], 'Resync URL: https://cache.salonsuitesolutions.com/utilities/phenix_website_resync.aspx?location_index=643' ) ) {
			throw new RuntimeException( 'Timeout email must include the location ID, timeout message, and cache resync link.' );
		}
	}
	echo "Timeout notification checks passed (emails intercepted).\n";
} finally {
	remove_filter( 'pre_http_request', $intercept_request, 10 );
	remove_filter( 'pre_wp_mail', $intercept_mail, 10 );
}

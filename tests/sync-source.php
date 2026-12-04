<?php
/** Run with: php tests/sync-source.php. No WordPress, network, or database required. */
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );

function add_action( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, ...$args ) { $GLOBALS['options'][ $key ] = $value; return true; }
function add_option( $key, $value, ...$args ) { return update_option( $key, $value ); }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
function wp_parse_args( $values, $defaults ) { return array_merge( $defaults, $values ); }
function wp_generate_uuid4() { return 'test-run'; }
function absint( $value ) { return abs( (int) $value ); }
function phenix_sync_is_enabled() { return true; }
function phenix_sync_get_api_password() { return 'test'; }
function add_query_arg( $key, $value, $url = null ) {
	$params = is_array( $key ) ? $key : array( $key => $value );
	$base = is_array( $key ) ? $value : $url;
	return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . http_build_query( $params );
}
function wp_remote_request( $url, $args ) {
	parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $params );
	if ( 'cache.salonsuitesolutions.com' !== parse_url( $url, PHP_URL_HOST ) || 'GET' !== $args['method'] || isset( $params['unique_string'] ) || isset( $args['headers']['Cache-Control'] ) || empty( $params['password'] ) ) {
		throw new RuntimeException( 'API request must use the provider cache URL without cache bypasses.' );
	}
	return array();
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_retrieve_response_code( $response ) { return 503; }
function wp_remote_retrieve_body( $response ) { return '{"status":"unavailable"}'; }
function wp_remote_retrieve_header( ...$args ) { return ''; }
function current_time( ...$args ) { return '2026-12-03 12:00:00'; }
function get_posts( $args ) { return ( $args['fields'] ?? '' ) === 'ids' ? array( 123 ) : array( (object) array( 'ID' => 123 ) ); }
function phenixsync_save_sync_debug_details( $post_id, $type, $details ) { $GLOBALS['saved'][ $type ] = $details; }
function get_transient( ...$args ) { return false; }
function set_transient( ...$args ) {}
function sanitize_key( $value ) { return $value; }
function sanitize_text_field( $value ) { return $value; }
function wp_next_scheduled( ...$args ) { return false; }
function wp_schedule_single_event( ...$args ) { return true; }
function size_format( ...$args ) { return 'test'; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_verify_nonce( ...$args ) { return true; }
function current_user_can( ...$args ) { return true; }
class JsonSent extends RuntimeException {}
function wp_send_json_error( ...$args ) { throw new JsonSent(); }
function esc_html( $value ) { return htmlspecialchars( (string) $value ); }
function esc_attr( $value ) { return esc_html( $value ); }
function sanitize_html_class( $value ) { return $value; }
class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code, $message, $data ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
	public function get_error_code() { return $this->code; }
}
class WP_REST_Request {
	public function get_param( $key ) { return '42'; }
}
class WP_REST_Response {
	public function __construct( ...$args ) {}
}

require __DIR__ . '/../lib/api/sync-process-control.php';
require __DIR__ . '/../lib/api/debug-information.php';
require __DIR__ . '/../lib/api/locations/sync-locations.php';
require __DIR__ . '/../lib/api/tenants/sync-tenants.php';

function expect_source( $expected, $type ) {
	if ( $expected !== ( $GLOBALS['saved'][ $type ]['source'] ?? null ) ) {
		throw new RuntimeException( "Wrong source for {$type}: expected {$expected}" );
	}
	$details = $GLOBALS['saved'][ $type ];
	if ( '42' !== ( $details['requested_location_id'] ?? null ) ) {
		throw new RuntimeException( 'The requested location ID was not saved.' );
	}
	$route = '/phenix-sync/v1/' . ( 'locations' === $type ? 'location' : 'professionals' ) . '/42';
	if ( 'external' === $expected && $route !== ( $details['incoming_route'] ?? null ) ) {
		throw new RuntimeException( 'The external trigger route was not saved.' );
	}
	if ( 'external' !== $expected && isset( $details['incoming_route'] ) ) {
		throw new RuntimeException( 'A non-REST attempt was incorrectly labeled with an incoming route.' );
	}
}

// Both API failure paths must still save their source.
foreach ( array( 'daily', 'manual', 'external', 'automatic_retry' ) as $source ) {
	phenixsync_single_location_sync( '42', $source );
	phenixsync_sync_individual_location_professionals( '42', $source );
	expect_source( $source, 'locations' );
	expect_source( $source, 'professionals' );
}

// Exercise the actual public, backend, and retry entry points.
phenixsync_rest_sync_single_location_callback( new WP_REST_Request() );
phenixsync_rest_sync_professionals_by_location_callback( new WP_REST_Request() );
expect_source( 'external', 'locations' );
expect_source( 'external', 'professionals' );
$_POST = array( 'nonce' => 'test', 'post_id' => 123, 'location_id' => '42', 's3_index' => '42' );
foreach ( array( 'phenixsync_ajax_sync_location', 'phenixsync_ajax_sync_professional' ) as $callback ) {
	try { $callback(); } catch ( JsonSent $done ) {}
}
expect_source( 'manual', 'locations' );
expect_source( 'manual', 'professionals' );
phenixsync_retry_single_location_sync( '42' );
phenixsync_retry_single_professionals_sync( '42' );
expect_source( 'automatic_retry', 'locations' );
expect_source( 'automatic_retry', 'professionals' );

// Initialization retries must not relabel a manual full sync as daily.
phenixsync_locations_sync_init( '', 0, 'manual' );
phenixsync_locations_sync_init( 'test-run', 1 );
if ( 'manual' !== phenixsync_get_pipeline_sync_source( 'test-run' ) ) {
	throw new RuntimeException( 'Initialization retry changed the original trigger.' );
}
delete_option( PHENIXSYNC_FULL_SYNC_LOCK_OPTION );
phenixsync_locations_sync_init();
if ( 'daily' !== phenixsync_get_pipeline_sync_source( 'test-run' ) ) {
	throw new RuntimeException( 'Scheduled initialization did not record daily source.' );
}

// Stage/progress updates must retain the original source; retries override it only for their own entry.
foreach ( array( 'daily', 'manual' ) as $source ) {
	phenixsync_start_full_sync_status( 'run' );
	phenixsync_update_full_sync_status( 'run', array( 'source' => $source ) );
	foreach ( array( 'locations', 'preparing_professionals', 'professionals' ) as $stage ) {
		phenixsync_update_full_sync_status( 'run', array( 'stage' => $stage, 'retry_attempt' => 1 ) );
		if ( $source !== phenixsync_get_pipeline_sync_source( 'run' ) || 'automatic_retry' !== phenixsync_get_pipeline_sync_source( 'run', 1 ) ) {
			throw new RuntimeException( 'Pipeline source was lost across stages or retries.' );
		}
	}
}
if ( 'unknown' !== phenixsync_get_pipeline_sync_source( 'different-run' ) ) {
	throw new RuntimeException( 'Source leaked between runs.' );
}

// Old entries remain readable without inventing their source.
ob_start();
phenixsync_render_sync_debug_panel( array( array(), array( 'source' => 'manual' ), array( 'source' => 'external', 'requested_location_id' => '42', 'incoming_route' => '/phenix-sync/v1/professionals/42' ) ), '42', 'locations' );
$html = ob_get_clean();
if ( false === strpos( $html, '<th>Source</th>' ) || false === strpos( $html, '>Unknown<' ) || false === strpos( $html, '>Manual backend<' ) || false === strpos( $html, '>42<' ) || false === strpos( $html, '/phenix-sync/v1/professionals/42' ) ) {
	throw new RuntimeException( 'Missing source labels in debug panel.' );
}
echo "Sync source checks passed.\n";

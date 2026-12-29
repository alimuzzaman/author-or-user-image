<?php
// phpcs:ignoreFile -- Test-only stand-in for gravatar.com; never shipped.
/**
 * Answers every outbound HTTP request from a JSON map instead of the network, and logs it.
 * ZMAI_GRAVATAR_STUB names the map: {"<hash>": {"code": 200, "type": "image/png", "file": "/path"}};
 * "location" adds a Location header for a 3xx code.
 * A hash that is not listed answers 404. Works as a WP-CLI --require file and after WordPress has loaded.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'WP-CLI only.' );
}
$zmai_gravatar_stub = static function ( $pre, $args, $url ) {
	$map_file = getenv( 'ZMAI_GRAVATAR_STUB' );
	$map      = $map_file && is_file( $map_file ) ? json_decode( file_get_contents( $map_file ), true ) : array();
	file_put_contents( $map_file . '.log', wp_json_encode( array( 'url' => $url, 'ua' => $args['user-agent'] ?? '', 'headers' => $args['headers'] ?? array() ) ) . "\n", FILE_APPEND );
	$hash  = basename( (string) parse_url( $url, PHP_URL_PATH ) );
	$host  = (string) parse_url( $url, PHP_URL_HOST );
	$entry = ( 'gravatar.com' === $host || '.gravatar.com' === substr( $host, -13 ) ) && isset( $map[ $hash ] ) ? $map[ $hash ] : array( 'code' => 404 );
	if ( ! empty( $entry['error'] ) ) {
		return new WP_Error( 'http_request_failed', 'stubbed network failure' );
	}
	return array(
		'headers'  => array( 'content-type' => $entry['type'] ?? 'text/html' ) + ( isset( $entry['location'] ) ? array( 'location' => $entry['location'] ) : array() ),
		'body'     => isset( $entry['file'] ) ? file_get_contents( $entry['file'] ) : ( $entry['body'] ?? '' ),
		'response' => array( 'code' => (int) $entry['code'], 'message' => '' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'pre_http_request', $zmai_gravatar_stub, 1, 3 );
} else {
	$GLOBALS['wp_filter']['pre_http_request'][1][] = array( 'function' => $zmai_gravatar_stub, 'accepted_args' => 3 );
}

<?php
/**
 * How Calidad's requests are checked. No WordPress user, password or application password is used or shared.
 *
 * At connect the site makes a random secret (32 bytes) and gives it to Calidad once. Every request from Calidad then carries
 *   X-Calidad-Timestamp  unix seconds (at most 5 minutes off),
 *   X-Calidad-Nonce      random, used once (kept 10 minutes in the plugin's own table, recorded atomically),
 *   X-Calidad-Signature  hex HMAC-SHA256(secret, METHOD \n ROUTE \n QUERY \n TIMESTAMP \n NONCE \n sha256(BODY)),
 * where ROUTE is the REST route (e.g. /calidad-connect/v1/status) and QUERY the query parameters sorted by name (RFC 3986).
 * Every route needs a specific area (scope); a request is refused when that area was not approved, when the administrator who approved no longer exists or no
 * longer has the right capability, or after too many requests in a minute. "Disconnect" deletes the secret: from then on nothing passes.
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CALIDAD_CONNECT_OPTION   = 'calidad_connect';
const CALIDAD_CONNECT_WINDOW   = 300;
const CALIDAD_CONNECT_NONCE_S  = 600;
const CALIDAD_CONNECT_PER_MIN  = 120;
const CALIDAD_CONNECT_BODY_MAX = 2097152;

/**
 * The areas the administrator can approve: key => [label, the capability the approving administrator must keep].
 *
 * @return array<string,array{0:string,1:string}>
 */
function calidad_connect_scopes() {
	return array(
		'seo'      => array( __( 'SEO fields: SEO title, meta description, canonical, noindex/nofollow, social titles', 'calidad-connect' ), 'edit_others_posts' ),
		'content'  => array( __( 'Page and post texts: rewrite text, headings, internal and external links, FAQ blocks', 'calidad-connect' ), 'edit_others_pages' ),
		'media'    => array( __( 'Images: alt texts, and new images for blog posts', 'calidad-connect' ), 'upload_files' ),
		'posts'    => array( __( 'Blog posts: write, schedule and publish new posts', 'calidad-connect' ), 'publish_posts' ),
		'schema'   => array( __( 'Structured data (schema / JSON-LD) for pages and for the site', 'calidad-connect' ), 'edit_others_posts' ),
		'site'     => array( __( 'Redirects for broken links, extra sitemap addresses and llms.txt, all served by this plugin', 'calidad-connect' ), 'manage_options' ),
	);
}

/**
 * What the plugin remembers: secret, token (for telling Calidad about a disconnect), scopes, approver, company, connected_at.
 *
 * @return array
 */
function calidad_connect_state() {
	$s = get_option( CALIDAD_CONNECT_OPTION, array() );
	return is_array( $s ) ? $s : array();
}

/**
 * Connected = a secret is kept.
 *
 * @return bool
 */
function calidad_connect_is_connected() {
	$s = calidad_connect_state();
	return ! empty( $s['secret'] );
}

/**
 * The query string as signed: parameters sorted by name, RFC 3986 encoding.
 *
 * @param array $q The query parameters.
 * @return string
 */
function calidad_connect_canonical_query( array $q ) {
	unset( $q['rest_route'] );
	ksort( $q );
	return http_build_query( $q, '', '&', PHP_QUERY_RFC3986 );
}

/**
 * Records a nonce as used, atomically: the plugin's own table has the nonce (hashed) as its primary key, so of two copies of the
 * same request sent at once exactly one INSERT succeeds. Old nonces are pruned on the way.
 *
 * @param string $nonce The request's nonce.
 * @return string 'new', 'replay' or 'error' (the table is missing: refuse).
 */
function calidad_connect_nonce_use( $nonce ) {
	global $wpdb;
	$now = time();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}calidad_nonces WHERE seen_at < %d", $now - CALIDAD_CONNECT_NONCE_S ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
	$r = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}calidad_nonces (nonce_hash, seen_at) VALUES (%s, %d)", hash( 'sha256', $nonce ), $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; INSERT IGNORE is the atomic check.
	if ( false === $r ) {
		return 'error';
	}
	return 1 === (int) $r ? 'new' : 'replay';
}

/**
 * Requests in the last minute (every signed request that got past the signature check is one row in the nonce table).
 *
 * @return int
 */
function calidad_connect_recent_requests() {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}calidad_nonces WHERE seen_at >= %d AND nonce_hash NOT LIKE %s", time() - 60, 'lock:%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
}

/**
 * One write at a time: Calidad's writes and the log page's undo each read something, then change it. The lock is a row in the
 * nonce table (INSERT IGNORE, so only one holder); a lock older than 30 seconds is taken over.
 *
 * @return bool False when it could not be taken within about 10 seconds.
 */
function calidad_connect_lock() {
	global $wpdb;
	for ( $i = 0; $i < 100; $i++ ) {
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}calidad_nonces (nonce_hash, seen_at) VALUES (%s, %d)", 'lock:write', time() ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			return true;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}calidad_nonces WHERE nonce_hash = %s AND seen_at < %d", 'lock:write', time() - 30 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		usleep( 100000 );
	}
	return false;
}

/** Releases the write lock. */
function calidad_connect_unlock() {
	global $wpdb;
	$wpdb->delete( $wpdb->prefix . 'calidad_nonces', array( 'nonce_hash' => 'lock:write' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
}

/**
 * Is this area approved on the site, and does the approving administrator still have its capability?
 *
 * @param string $scope The area.
 * @return bool
 */
function calidad_connect_scope_ok( $scope ) {
	$s      = calidad_connect_state();
	$all    = calidad_connect_scopes();
	$scopes = isset( $s['scopes'] ) && is_array( $s['scopes'] ) ? $s['scopes'] : array();
	if ( ! isset( $all[ $scope ] ) || ! in_array( $scope, $scopes, true ) ) {
		return false;
	}
	$approver = isset( $s['approver'] ) ? (int) $s['approver'] : 0;
	return $approver > 0 && get_userdata( $approver ) && user_can( $approver, $all[ $scope ][1] );
}

/**
 * Checks one request from Calidad: the signature, the time, the nonce (once only), the rate, and the areas. Every route's
 * permission callback calls this with the areas that route needs.
 *
 * @param WP_REST_Request $req   The request.
 * @param string[]        $areas At least one of these must be approved (and its capability kept). Empty only for status and
 *                               disconnect, which show nothing of the site's content and change nothing in it.
 * @return true|WP_Error
 */
function calidad_connect_verify( WP_REST_Request $req, array $areas ) {
	$s = calidad_connect_state();
	if ( empty( $s['secret'] ) ) {
		return new WP_Error( 'calidad_not_connected', 'Not connected.', array( 'status' => 401 ) );
	}
	$ts    = (string) $req->get_header( 'x_calidad_timestamp' );
	$nonce = (string) $req->get_header( 'x_calidad_nonce' );
	$sig   = strtolower( (string) $req->get_header( 'x_calidad_signature' ) );
	if ( ! ctype_digit( $ts ) || ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
		return new WP_Error( 'calidad_unsigned', 'Missing or malformed signature.', array( 'status' => 401 ) );
	}
	if ( abs( time() - (int) $ts ) > CALIDAD_CONNECT_WINDOW ) {
		return new WP_Error( 'calidad_clock', 'The request is too old or from the future.', array( 'status' => 401 ) );
	}
	$body = (string) $req->get_body();
	if ( strlen( $body ) > CALIDAD_CONNECT_BODY_MAX ) {
		return new WP_Error( 'calidad_too_big', 'The request is too big.', array( 'status' => 413 ) );
	}
	$msg  = strtoupper( $req->get_method() ) . "\n" . $req->get_route() . "\n" . calidad_connect_canonical_query( (array) $req->get_query_params() ) . "\n" . $ts . "\n" . $nonce . "\n" . hash( 'sha256', $body );
	$want = hash_hmac( 'sha256', $msg, (string) $s['secret'] );
	if ( ! hash_equals( $want, $sig ) ) {
		return new WP_Error( 'calidad_bad_signature', 'Bad signature.', array( 'status' => 401 ) );
	}
	$used = calidad_connect_nonce_use( $nonce );
	if ( 'new' !== $used ) {
		return 'replay' === $used
			? new WP_Error( 'calidad_replay', 'This request was already used.', array( 'status' => 401 ) )
			: new WP_Error( 'calidad_unavailable', 'The request could not be checked.', array( 'status' => 503 ) );
	}
	if ( calidad_connect_recent_requests() > CALIDAD_CONNECT_PER_MIN ) {
		return new WP_Error( 'calidad_rate', 'Too many requests, try again in a minute.', array( 'status' => 429 ) );
	}
	$approver = isset( $s['approver'] ) ? (int) $s['approver'] : 0;
	if ( $approver <= 0 || ! get_userdata( $approver ) || ! user_can( $approver, 'edit_posts' ) ) {
		return new WP_Error( 'calidad_approver', 'The administrator who approved Calidad no longer has this right.', array( 'status' => 403 ) );
	}
	if ( ! $areas ) {
		return true;
	}
	$scopes = isset( $s['scopes'] ) && is_array( $s['scopes'] ) ? $s['scopes'] : array();
	if ( ! array_intersect( $areas, $scopes ) ) {
		return new WP_Error( 'calidad_scope', 'This area was not approved on the site.', array( 'status' => 403 ) );
	}
	foreach ( $areas as $a ) {
		if ( calidad_connect_scope_ok( $a ) ) {
			return true;
		}
	}
	return new WP_Error( 'calidad_approver', 'The administrator who approved Calidad no longer has this right.', array( 'status' => 403 ) );
}

/**
 * The administrator who approved Calidad (author of new blog posts), or 0.
 *
 * @return int
 */
function calidad_connect_approver() {
	$s = calidad_connect_state();
	return isset( $s['approver'] ) ? (int) $s['approver'] : 0;
}

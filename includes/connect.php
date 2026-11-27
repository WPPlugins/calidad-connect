<?php
/**
 * Connecting and disconnecting. The only two calls this plugin makes to Calidad, both started by an administrator's click:
 *   connect:    the code from Calidad, the site and REST addresses, the new site secret, the approved areas, versions, the SEO plugin;
 *   disconnect: "this site disconnected" (with the token Calidad gave at connect).
 * No user is created and no password of any kind is sent.
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calidad's connect address. A test install may point elsewhere with define( 'CALIDAD_CONNECT_API', '...' ) in wp-config.php.
 *
 * @return string
 */
function calidad_connect_api_url() {
	return defined( 'CALIDAD_CONNECT_API' ) ? (string) CALIDAD_CONNECT_API : 'https://calidad.se/calidad-automation/wp-connect.php';
}

/**
 * The code as Calidad writes it (ABCD-EFGH-JKLM), or '' when it cannot be one.
 *
 * @param string $raw As typed.
 * @return string
 */
function calidad_connect_normalize_code( $raw ) {
	$c = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $raw ) );
	if ( 12 !== strlen( $c ) ) {
		return '';
	}
	return substr( $c, 0, 4 ) . '-' . substr( $c, 4, 4 ) . '-' . substr( $c, 8, 4 );
}

/**
 * One call to Calidad.
 *
 * @param array       $body    The JSON body.
 * @param string|null $token   The site's token (disconnect).
 * @param int         $timeout Seconds.
 * @return array|WP_Error
 */
function calidad_connect_call( array $body, $token = null, $timeout = 30 ) {
	$headers = array( 'Content-Type' => 'application/json' );
	if ( $token ) {
		$headers['Authorization'] = 'Bearer ' . $token;
	}
	$r = wp_remote_post(
		calidad_connect_api_url(),
		array(
			'timeout' => $timeout,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $r ) ) {
		return new WP_Error( 'calidad_unreachable', __( 'Could not reach Calidad. Try again in a moment.', 'calidad-connect' ) );
	}
	$j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
	if ( ! is_array( $j ) ) {
		return new WP_Error( 'calidad_bad_answer', __( 'Calidad gave an answer the plugin did not understand. Try again in a moment.', 'calidad-connect' ) );
	}
	$j['_status'] = (int) wp_remote_retrieve_response_code( $r );
	return $j;
}

/**
 * Calidad's error code as a sentence.
 *
 * @param string $code The code.
 * @return string
 */
function calidad_connect_error_text( $code ) {
	$t = array(
		'code_invalid'  => __( 'The code is wrong. Check it, or ask Calidad for a new one.', 'calidad-connect' ),
		'code_expired'  => __( 'The code has expired. Ask Calidad for a new one.', 'calidad-connect' ),
		'site_mismatch' => __( 'The code belongs to another website address. Check that you are on the right site.', 'calidad-connect' ),
		'too_many'      => __( 'Too many tries. Wait an hour and try again.', 'calidad-connect' ),
		'old_plugin'    => __( 'Calidad needs a newer version of this plugin. Update it and try again.', 'calidad-connect' ),
		'bad_request'   => __( 'Calidad could not use the details from this site. Check that the site uses https.', 'calidad-connect' ),
	);
	return isset( $t[ $code ] ) ? $t[ $code ] : __( 'Calidad could not connect the site right now. Try again in a moment.', 'calidad-connect' );
}

/**
 * The connect click: a new secret, one call to Calidad, then the site is connected for the approved areas.
 *
 * @param string   $code   The code as typed.
 * @param string[] $scopes The approved areas.
 * @return true|WP_Error
 */
function calidad_connect_connect( $code, array $scopes ) {
	$code = calidad_connect_normalize_code( $code );
	if ( '' === $code ) {
		return new WP_Error( 'calidad_code_format', __( 'The code has 12 letters and digits, like ABCD-EFGH-JKLM.', 'calidad-connect' ) );
	}
	$scopes = array_values( array_intersect( array_keys( calidad_connect_scopes() ), $scopes ) );
	if ( ! $scopes ) {
		return new WP_Error( 'calidad_no_scope', __( 'Tick at least one thing Calidad may do.', 'calidad-connect' ) );
	}
	$secret = bin2hex( random_bytes( 32 ) );
	$j      = calidad_connect_call(
		array(
			'action'   => 'connect',
			'v'        => 3,
			'code'     => $code,
			'site_url' => home_url( '/' ),
			'rest_url' => get_rest_url( null, CALIDAD_CONNECT_NS . '/' ),
			'secret'   => $secret,
			'scopes'   => $scopes,
			'wp'       => get_bloginfo( 'version' ),
			'php'      => PHP_VERSION,
			'seo'      => calidad_connect_seo_plugin(),
			'woo'      => post_type_exists( 'product' ),
			'plugin'   => CALIDAD_CONNECT_VERSION,
		)
	);
	if ( is_wp_error( $j ) ) {
		return $j;
	}
	if ( empty( $j['ok'] ) || empty( $j['token'] ) ) {
		return new WP_Error( 'calidad_refused', calidad_connect_error_text( isset( $j['error'] ) ? (string) $j['error'] : '' ) );
	}
	update_option(
		CALIDAD_CONNECT_OPTION,
		array(
			'secret'       => $secret,
			'token'        => sanitize_text_field( (string) $j['token'] ),
			'scopes'       => $scopes,
			'approver'     => get_current_user_id(),
			'company'      => isset( $j['company'] ) ? sanitize_text_field( (string) $j['company'] ) : '',
			'connected_at' => time(),
		),
		false
	);
	delete_option( 'calidad_connect_welcome' );
	return true;
}

/**
 * Changes the approved areas (the site decides alone; Calidad sees them in the status answer).
 *
 * @param string[] $scopes The areas.
 * @return true|WP_Error
 */
function calidad_connect_set_scopes( array $scopes ) {
	$s      = calidad_connect_state();
	$scopes = array_values( array_intersect( array_keys( calidad_connect_scopes() ), $scopes ) );
	if ( ! $scopes ) {
		return new WP_Error( 'calidad_no_scope', __( 'Tick at least one thing, or disconnect.', 'calidad-connect' ) );
	}
	$s['scopes'] = $scopes;
	update_option( CALIDAD_CONNECT_OPTION, $s, false );
	return true;
}

/**
 * Disconnect: the secret is deleted at once (nothing from Calidad passes after this), then Calidad is told. The log stays.
 *
 * @param bool $tell Whether to tell Calidad.
 */
function calidad_connect_disconnect( $tell = true ) {
	$s = calidad_connect_state();
	delete_option( CALIDAD_CONNECT_OPTION );
	if ( $tell && ! empty( $s['token'] ) ) {
		calidad_connect_call( array( 'action' => 'disconnect' ), (string) $s['token'], 10 );
	}
}

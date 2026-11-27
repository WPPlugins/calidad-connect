<?php
/**
 * Redirects for broken links (the plugin's own table, served only where WordPress would show "not found"), extra sitemap addresses
 * (/calidad-urls.xml - not "...-sitemap.xml", which Yoast and Rank Math answer themselves - announced in robots.txt and in their sitemap index) and /llms.txt - all answered by this
 * plugin from the database. No file is written anywhere and .htaccess is never touched.
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CALIDAD_CONNECT_SITEMAP_MAX = 2000;
const CALIDAD_CONNECT_LLMS_MAX    = 102400;

add_action( 'init', 'calidad_connect_rewrite_rules' );
add_filter( 'query_vars', 'calidad_connect_query_vars' );
add_action( 'template_redirect', 'calidad_connect_serve', 0 );
add_filter( 'robots_txt', 'calidad_connect_robots_txt', 20, 2 );
add_filter( 'wpseo_sitemap_index', 'calidad_connect_sitemap_index_yoast' );
add_filter( 'rank_math/sitemap/index', 'calidad_connect_sitemap_index_yoast' );

/** /llms.txt and /calidad-urls.xml are answered by the plugin. */
function calidad_connect_rewrite_rules() {
	add_rewrite_rule( '^llms\.txt$', 'index.php?calidad_file=llms', 'top' );
	add_rewrite_rule( '^calidad-urls\.xml$', 'index.php?calidad_file=sitemap', 'top' );
}

/**
 * The plugin's query variable.
 *
 * @param string[] $vars The public query variables.
 * @return string[]
 */
function calidad_connect_query_vars( $vars ) {
	$vars[] = 'calidad_file';
	return $vars;
}

/** Serves llms.txt / the sitemap, or a redirect for a page WordPress cannot find. */
function calidad_connect_serve() {
	$f = (string) get_query_var( 'calidad_file' );
	if ( 'llms' === $f ) {
		$t = (string) get_option( 'calidad_connect_llms', '' );
		if ( '' === $t ) {
			return;
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo $t; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text (sanitize_textarea_field on save), served as text/plain.
		exit;
	}
	if ( 'sitemap' === $f ) {
		$urls = (array) get_option( 'calidad_connect_sitemap', array() );
		if ( ! $urls ) {
			return;
		}
		header( 'Content-Type: application/xml; charset=utf-8' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( $urls as $u ) {
			echo '<url><loc>' . esc_url( (string) $u ) . '</loc></url>' . "\n";
		}
		echo '</urlset>' . "\n";
		exit;
	}
	if ( ! is_404() ) {
		return;
	}
	$r = calidad_connect_redirect_find( calidad_connect_request_path() );
	if ( $r && wp_safe_redirect( $r['to_url'], (int) $r['code'], 'Calidad Connect' ) ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}calidad_redirects SET hits = hits + 1 WHERE id = %d", $r['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
		exit;
	}
}

/**
 * The path of the current request, normalized like the stored ones.
 *
 * @return string
 */
function calidad_connect_request_path() {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
	return calidad_connect_norm_path( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
}

/**
 * A path as stored: leading slash, no trailing slash (except "/"), lower case, decoded once, at most 190 characters.
 *
 * @param string $path The path.
 * @return string
 */
function calidad_connect_norm_path( $path ) {
	$p = '/' . trim( strtolower( rawurldecode( (string) $path ) ), '/' );
	return mb_substr( $p, 0, 190 );
}

/**
 * The redirect for a path, or null.
 *
 * @param string $path A normalized path.
 * @return array|null
 */
function calidad_connect_redirect_find( $path ) {
	global $wpdb;
	$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}calidad_redirects WHERE from_path = %s", $path ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
	return $r ? $r : null;
}

/**
 * Adds or replaces one redirect (no log; the callers log).
 *
 * @param string $from A path on this site.
 * @param string $to   An address on this site.
 * @param int    $code 301 or 302.
 */
function calidad_connect_redirect_put( $from, $to, $code ) {
	global $wpdb;
	$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
		$wpdb->prefix . 'calidad_redirects',
		array(
			'from_path'  => calidad_connect_norm_path( $from ),
			'to_url'     => $to,
			'code'       => 302 === (int) $code ? 302 : 301,
			'hits'       => 0,
			'created_at' => current_time( 'mysql', true ),
		)
	);
}

/**
 * Adds a redirect for a broken link: from a path on this site to an address on this site (never somewhere else, never a loop).
 *
 * @param string $from The broken path.
 * @param string $to   The new address (a path or a full address on this site).
 * @param int    $code 301 or 302.
 * @return array|WP_Error
 */
function calidad_connect_redirect_add( $from, $to, $code ) {
	$fp   = calidad_connect_norm_path( (string) wp_parse_url( (string) $from, PHP_URL_PATH ) );
	$home = wp_parse_url( home_url( '/' ) );
	$to   = (string) $to;
	if ( '' === $to || '/' === $to[0] ) {
		$to = home_url( $to );
	}
	$tu = wp_parse_url( $to );
	if ( '/' === $fp || empty( $tu['host'] ) || strtolower( $tu['host'] ) !== strtolower( (string) $home['host'] ) ) {
		return new WP_Error( 'calidad_redirect_target', 'Redirects go from a page on this site to a page on this site.', array( 'status' => 400 ) );
	}
	if ( calidad_connect_norm_path( (string) ( $tu['path'] ?? '/' ) ) === $fp ) {
		return new WP_Error( 'calidad_redirect_loop', 'The redirect would point to itself.', array( 'status' => 400 ) );
	}
	$target = calidad_connect_redirect_find( calidad_connect_norm_path( (string) ( $tu['path'] ?? '/' ) ) );
	if ( $target && calidad_connect_norm_path( (string) wp_parse_url( $target['to_url'], PHP_URL_PATH ) ) === $fp ) {
		return new WP_Error( 'calidad_redirect_loop', 'The redirect would make a loop.', array( 'status' => 400 ) );
	}
	$old = calidad_connect_redirect_find( $fp );
	calidad_connect_redirect_put( $fp, esc_url_raw( $to ), (int) $code );
	$new = calidad_connect_redirect_find( $fp );
	return array(
		'ok'        => true,
		'change_id' => calidad_connect_record( 'redirect_add', 'site', 0, sprintf( 'Redirect %s', $fp ), $old ? array_intersect_key( $old, array_flip( array( 'from_path', 'to_url', 'code' ) ) ) : array(), array_intersect_key( $new, array_flip( array( 'from_path', 'to_url', 'code' ) ) ) ),
	);
}

/**
 * Removes a redirect.
 *
 * @param string $from The path.
 * @return array|WP_Error
 */
function calidad_connect_redirect_delete( $from ) {
	global $wpdb;
	$fp  = calidad_connect_norm_path( (string) $from );
	$old = calidad_connect_redirect_find( $fp );
	if ( ! $old ) {
		return new WP_Error( 'calidad_not_found', 'No such redirect.', array( 'status' => 404 ) );
	}
	$wpdb->delete( $wpdb->prefix . 'calidad_redirects', array( 'from_path' => $fp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
	return array(
		'ok'        => true,
		'change_id' => calidad_connect_record( 'redirect_delete', 'site', 0, sprintf( 'Redirect removed %s', $fp ), array_intersect_key( $old, array_flip( array( 'from_path', 'to_url', 'code' ) ) ), null ),
	);
}

/**
 * All redirects, newest first.
 *
 * @return array
 */
function calidad_connect_redirects() {
	global $wpdb;
	$r = $wpdb->get_results( "SELECT from_path, to_url, code, hits, created_at FROM {$wpdb->prefix}calidad_redirects ORDER BY id DESC LIMIT 1000", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
	return is_array( $r ) ? $r : array();
}

/**
 * Replaces one of the plugin's site options (sitemap list, llms.txt, site schema), logged with its old value.
 *
 * @param string $kind   sitemap | llms | site_schema.
 * @param string $option The option.
 * @param mixed  $value  The new value ('' or empty array = remove).
 * @return array
 */
function calidad_connect_site_option( $kind, $option, $value ) {
	$old = get_option( $option, null );
	if ( '' === $value || array() === $value ) {
		delete_option( $option );
	} else {
		update_option( $option, $value, false );
	}
	return array(
		'ok'        => true,
		'change_id' => calidad_connect_record( $kind, 'site', 0, $kind, array( 'option' => $option, 'value' => $old ), array( 'option' => $option, 'value' => $value ) ),
	);
}

/**
 * The extra sitemap addresses: only addresses on this site, at most 2000.
 *
 * @param array $urls The addresses.
 * @return array
 */
function calidad_connect_sitemap_put( array $urls ) {
	$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	$keep = array();
	foreach ( $urls as $u ) {
		$u = esc_url_raw( (string) $u, array( 'http', 'https' ) );
		if ( '' !== $u && strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) === $host ) {
			$keep[ $u ] = true;
		}
	}
	return calidad_connect_site_option( 'sitemap', 'calidad_connect_sitemap', array_slice( array_keys( $keep ), 0, CALIDAD_CONNECT_SITEMAP_MAX ) );
}

/**
 * The text of /llms.txt (plain text, at most 100 KB).
 *
 * @param string $text The text.
 * @return array|WP_Error
 */
function calidad_connect_llms_put( $text ) {
	$t = sanitize_textarea_field( (string) $text );
	if ( strlen( $t ) > CALIDAD_CONNECT_LLMS_MAX ) {
		return new WP_Error( 'calidad_llms_big', 'llms.txt is too big.', array( 'status' => 400 ) );
	}
	return calidad_connect_site_option( 'llms', 'calidad_connect_llms', $t );
}

/**
 * "Sitemap: .../calidad-urls.xml" in robots.txt when there are extra addresses.
 *
 * @param string $out    The robots.txt text.
 * @param bool   $public Whether the site is public.
 * @return string
 */
function calidad_connect_robots_txt( $out, $public ) {
	if ( $public && get_option( 'calidad_connect_sitemap' ) ) {
		$out .= "\nSitemap: " . esc_url_raw( home_url( '/calidad-urls.xml' ) ) . "\n";
	}
	return $out;
}

/**
 * The extra sitemap in Yoast's / Rank Math's sitemap index.
 *
 * @param string $xml The index entries.
 * @return string
 */
function calidad_connect_sitemap_index_yoast( $xml ) {
	if ( get_option( 'calidad_connect_sitemap' ) ) {
		$xml .= '<sitemap><loc>' . esc_url( home_url( '/calidad-urls.xml' ) ) . '</loc></sitemap>' . "\n";
	}
	return $xml;
}

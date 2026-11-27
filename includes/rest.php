<?php
/**
 * The REST routes Calidad calls (namespace calidad-connect/v1). Every route has a named permission callback that checks the
 * signature and the area the route needs (includes/auth.php); there is no route for users, plugins, themes, files or settings.
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CALIDAD_CONNECT_NS = 'calidad-connect/v1';

add_action( 'rest_api_init', 'calidad_connect_routes' );

/**
 * One route. Writes (POST, DELETE) run one at a time (calidad_connect_lock), so a check and the write after it are never split by
 * another write.
 *
 * @param string   $path       The route.
 * @param string   $method     GET, POST or DELETE.
 * @param callable $permission The route's named permission callback: the signature and the area this route needs.
 * @param callable $cb         The handler.
 */
function calidad_connect_route( $path, $method, $permission, $cb ) {
	register_rest_route(
		CALIDAD_CONNECT_NS,
		$path,
		array(
			'methods'             => $method,
			'permission_callback' => $permission,
			'callback'            => function ( WP_REST_Request $req ) use ( $cb, $method ) {
				if ( 'GET' !== $method && ! calidad_connect_lock() ) {
					return new WP_Error( 'calidad_busy', 'Another change is being made, try again.', array( 'status' => 503 ) );
				}
				try {
					$r = call_user_func( $cb, $req, (array) $req->get_json_params() );
				} finally {
					if ( 'GET' !== $method ) {
						calidad_connect_unlock();
					}
				}
				return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
			},
		)
	);
}

/**
 * Status and disconnect: a valid signature only. Status shows the plugin's version and which areas are approved (no content);
 * disconnect only removes Calidad's access.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_connection( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array() );
}

/**
 * SEO fields.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_seo( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array( 'seo' ) );
}

/**
 * Page and post texts.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_content( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array( 'content' ) );
}

/**
 * Images.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_media( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array( 'media' ) );
}

/**
 * Structured data.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_schema( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array( 'schema' ) );
}

/**
 * Redirects, extra sitemap addresses and llms.txt.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_site( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array( 'site' ) );
}

/**
 * New blog posts, and taking down posts Calidad made (the handler refuses any other post).
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_posts( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array( 'posts' ) );
}

/**
 * Changing an existing blog post: 'posts' for a post Calidad made; any other post also needs 'content'.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_post_update( WP_REST_Request $req ) {
	$ok = calidad_connect_verify( $req, array( 'posts' ) );
	if ( true !== $ok ) {
		return $ok;
	}
	if ( ! calidad_connect_is_ours( (int) $req['id'] ) && ! calidad_connect_scope_ok( 'content' ) ) {
		return new WP_Error( 'calidad_scope', 'Changing a post Calidad did not make needs the "Page and post texts" area.', array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Reading the structure: the areas that use the asked list (pages and products: SEO, texts, schema; posts: also blog posts;
 * images: images or texts; categories and tags: any of SEO, texts, schema, blog posts). What is listed is filtered further by
 * calidad_connect_structure.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_structure( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, calidad_connect_structure_areas( (string) $req->get_param( 'what' ), (string) ( $req->get_param( 'taxonomy' ) ?? 'category' ) ) );
}

/**
 * Reading one item: an area that covers its type and status (calidad_connect_item_access). Private and password-protected
 * items are never shown.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_item( WP_REST_Request $req ) {
	$ok = calidad_connect_verify( $req, array( 'seo', 'content', 'schema', 'posts', 'media' ) );
	if ( true !== $ok ) {
		return $ok;
	}
	$p = calidad_connect_item_post( (int) $req['id'] );
	return is_wp_error( $p ) ? $p : true;
}

/**
 * Undo: the area of the change being undone must still be approved (an area the administrator unticked cannot be touched,
 * not even to undo). The log page's own undo button does not use this route.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_undo( WP_REST_Request $req ) {
	$c     = calidad_connect_change( (int) $req['id'] );
	$scope = $c ? calidad_connect_change_scope( $c ) : '';
	if ( '' === $scope ) {
		$ok = calidad_connect_verify( $req, array() );
		return true === $ok ? new WP_Error( 'calidad_no_change', 'That change does not exist.', array( 'status' => 404 ) ) : $ok;
	}
	return calidad_connect_verify( $req, array( $scope ) );
}

/**
 * Calidad's view of the log: any approved area; only changes in approved areas are listed.
 *
 * @param WP_REST_Request $req The request.
 * @return true|WP_Error
 */
function calidad_connect_permission_log( WP_REST_Request $req ) {
	return calidad_connect_verify( $req, array_keys( calidad_connect_scopes() ) );
}

/** All routes. */
function calidad_connect_routes() {
	calidad_connect_route(
		'/status',
		'GET',
		'calidad_connect_permission_connection',
		function () {
			$s = calidad_connect_state();
			return array(
				'version'     => CALIDAD_CONNECT_VERSION,
				'wp'          => get_bloginfo( 'version' ),
				'seo_plugin'  => calidad_connect_seo_plugin(),
				'woocommerce' => post_type_exists( 'product' ),
				'scopes'      => isset( $s['scopes'] ) ? array_values( (array) $s['scopes'] ) : array(),
				'types'       => calidad_connect_types(),
				'home'        => home_url( '/' ),
			);
		}
	);
	calidad_connect_route(
		'/structure',
		'GET',
		'calidad_connect_permission_structure',
		function ( $req ) {
			return calidad_connect_structure( (string) $req->get_param( 'what' ), (int) ( $req->get_param( 'page' ) ?? 1 ), (int) ( $req->get_param( 'per_page' ) ?? 50 ), (string) ( $req->get_param( 'taxonomy' ) ?? 'category' ) );
		}
	);
	calidad_connect_route(
		'/item/(?P<id>\d+)',
		'GET',
		'calidad_connect_permission_item',
		function ( $req ) {
			return calidad_connect_item( (int) $req['id'] );
		}
	);
	calidad_connect_route(
		'/seo/(?P<id>\d+)',
		'POST',
		'calidad_connect_permission_seo',
		function ( $req, $in ) {
			$p = calidad_connect_item_post( (int) $req['id'] );
			if ( is_wp_error( $p ) ) {
				return $p;
			}
			$fields = array_intersect_key( (array) ( $in['fields'] ?? array() ), array_flip( CALIDAD_CONNECT_SEO_FIELDS ) );
			if ( ! $fields ) {
				return new WP_Error( 'calidad_nothing', 'Nothing to change.', array( 'status' => 400 ) );
			}
			$before = array_intersect_key( calidad_connect_seo_get( $p->ID ), $fields );
			$r      = calidad_connect_seo_put( $p->ID, $fields );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$after = array_intersect_key( calidad_connect_seo_get( $p->ID ), $fields );
			return array(
				'ok'        => true,
				'seo'       => calidad_connect_seo_get( $p->ID ),
				'change_id' => calidad_connect_record( 'seo', $p->post_type, $p->ID, sprintf( 'SEO: %s', $p->post_title ), $before, $after ),
			);
		}
	);
	calidad_connect_route(
		'/content/(?P<id>\d+)',
		'POST',
		'calidad_connect_permission_content',
		function ( $req, $in ) {
			return calidad_connect_content_put( (int) $req['id'], $in );
		}
	);
	calidad_connect_route(
		'/alt',
		'POST',
		'calidad_connect_permission_media',
		function ( $req, $in ) {
			return calidad_connect_alt_put( (array) ( $in['images'] ?? array() ) );
		}
	);
	calidad_connect_route(
		'/media',
		'POST',
		'calidad_connect_permission_media',
		function ( $req, $in ) {
			return calidad_connect_media_add( (string) ( $in['url'] ?? '' ), (string) ( $in['alt'] ?? '' ), (string) ( $in['title'] ?? '' ) );
		}
	);
	calidad_connect_route(
		'/schema/(?P<id>\d+)',
		'POST',
		'calidad_connect_permission_schema',
		function ( $req, $in ) {
			$p = calidad_connect_item_post( (int) $req['id'] );
			if ( is_wp_error( $p ) ) {
				return $p;
			}
			$s = calidad_connect_schema_clean( $in['schema'] ?? '' );
			if ( is_wp_error( $s ) ) {
				return $s;
			}
			$old = (string) get_post_meta( $p->ID, '_calidad_schema', true );
			calidad_connect_set_meta( $p->ID, '_calidad_schema', $s );
			return array(
				'ok'        => true,
				'change_id' => calidad_connect_record( 'schema', $p->post_type, $p->ID, sprintf( 'Schema: %s', $p->post_title ), array( '_calidad_schema' => $old ), array( '_calidad_schema' => $s ) ),
			);
		}
	);
	calidad_connect_route(
		'/schema/site',
		'POST',
		'calidad_connect_permission_schema',
		function ( $req, $in ) {
			$s = calidad_connect_schema_clean( $in['schema'] ?? '' );
			return is_wp_error( $s ) ? $s : calidad_connect_site_option( 'site_schema', 'calidad_connect_site_schema', $s );
		}
	);
	calidad_connect_route(
		'/posts',
		'POST',
		'calidad_connect_permission_posts',
		function ( $req, $in ) {
			return calidad_connect_post_put( 0, $in );
		}
	);
	calidad_connect_route(
		'/posts/(?P<id>\d+)',
		'POST',
		'calidad_connect_permission_post_update',
		function ( $req, $in ) {
			return calidad_connect_post_put( (int) $req['id'], $in );
		}
	);
	calidad_connect_route(
		'/posts/(?P<id>\d+)',
		'DELETE',
		'calidad_connect_permission_posts',
		function ( $req ) {
			return calidad_connect_post_trash( (int) $req['id'] );
		}
	);
	calidad_connect_route(
		'/redirects',
		'GET',
		'calidad_connect_permission_site',
		function () {
			return array( 'items' => calidad_connect_redirects() );
		}
	);
	calidad_connect_route(
		'/redirects',
		'POST',
		'calidad_connect_permission_site',
		function ( $req, $in ) {
			return calidad_connect_redirect_add( (string) ( $in['from'] ?? '' ), (string) ( $in['to'] ?? '' ), (int) ( $in['code'] ?? 301 ) );
		}
	);
	calidad_connect_route(
		'/redirects/delete',
		'POST',
		'calidad_connect_permission_site',
		function ( $req, $in ) {
			return calidad_connect_redirect_delete( (string) ( $in['from'] ?? '' ) );
		}
	);
	calidad_connect_route(
		'/sitemap',
		'POST',
		'calidad_connect_permission_site',
		function ( $req, $in ) {
			return calidad_connect_sitemap_put( (array) ( $in['urls'] ?? array() ) );
		}
	);
	calidad_connect_route(
		'/llms',
		'POST',
		'calidad_connect_permission_site',
		function ( $req, $in ) {
			return calidad_connect_llms_put( (string) ( $in['text'] ?? '' ) );
		}
	);
	calidad_connect_route(
		'/undo/(?P<id>\d+)',
		'POST',
		'calidad_connect_permission_undo',
		function ( $req ) {
			$r = calidad_connect_undo( (int) $req['id'] );
			return is_wp_error( $r ) ? $r : array( 'ok' => true );
		}
	);
	calidad_connect_route(
		'/disconnect',
		'POST',
		'calidad_connect_permission_connection',
		function () {
			calidad_connect_disconnect( false );   // Calidad ended the connection: the site forgets the key at once
			return array( 'ok' => true );
		}
	);
	calidad_connect_route(
		'/log',
		'GET',
		'calidad_connect_permission_log',
		function ( $req ) {
			return calidad_connect_changes( (int) ( $req->get_param( 'page' ) ?? 1 ), (int) ( $req->get_param( 'per_page' ) ?? 20 ), calidad_connect_approved_kinds() );
		}
	);
}

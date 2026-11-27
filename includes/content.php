<?php
/**
 * The site's content as Calidad may see and change it: the structure (pages, posts, products, terms, images), one item, body and
 * heading edits (only when the text is still what Calidad last read), image alt texts, blog posts with a featured image.
 * No user, plugin, theme, file or setting is touched. HTML is filtered with wp_kses_post (no scripts, no iframes).
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CALIDAD_CONNECT_MEDIA_MAX = 10485760;

/**
 * The post types Calidad may read and edit: post, page, and product when WooCommerce is active.
 *
 * @return string[]
 */
function calidad_connect_types() {
	$t = array( 'post', 'page' );
	if ( post_type_exists( 'product' ) ) {
		$t[] = 'product';
	}
	return $t;
}

/**
 * Did Calidad make this blog post (through the "Blog posts" area)?
 *
 * @param int $id The post.
 * @return bool
 */
function calidad_connect_is_ours( $id ) {
	return 'post' === get_post_type( (int) $id ) && (bool) get_post_meta( (int) $id, '_calidad_created', true );
}

/**
 * The areas that may read a list: what = page | product | post | attachment | terms (+ taxonomy).
 *
 * @param string $what     The list.
 * @param string $taxonomy For terms.
 * @return string[] Empty = nothing may read it.
 */
function calidad_connect_structure_areas( $what, $taxonomy = 'category' ) {
	if ( 'attachment' === $what ) {
		return array( 'media', 'content' );
	}
	if ( 'post' === $what || ( 'terms' === $what && 'product_cat' !== $taxonomy ) ) {
		return array( 'seo', 'content', 'schema', 'posts' );
	}
	if ( in_array( $what, array( 'page', 'product', 'terms' ), true ) ) {
		return array( 'seo', 'content', 'schema' );
	}
	return array();
}

/**
 * May Calidad see this item with the approved areas? Never private or password-protected items. A published item: an area that
 * works on its type (SEO, texts, schema; for a post Calidad made also "Blog posts"). A draft, pending or scheduled item: "Page
 * and post texts", or "Blog posts" for a post Calidad made.
 *
 * @param WP_Post $p The item.
 * @return true|WP_Error
 */
function calidad_connect_item_access( WP_Post $p ) {
	$ours = calidad_connect_is_ours( $p->ID );
	if ( 'private' === $p->post_status || '' !== (string) $p->post_password ) {
		return new WP_Error( 'calidad_not_found', 'Not found.', array( 'status' => 404 ) );
	}
	if ( 'publish' === $p->post_status ) {
		$areas = $ours ? array( 'seo', 'content', 'schema', 'posts' ) : array( 'seo', 'content', 'schema' );
	} else {
		$areas = $ours ? array( 'content', 'posts' ) : array( 'content' );
	}
	foreach ( $areas as $a ) {
		if ( calidad_connect_scope_ok( $a ) ) {
			return true;
		}
	}
	return new WP_Error( 'calidad_not_found', 'Not found.', array( 'status' => 404 ) );
}

/**
 * A post of an allowed type that Calidad may see with the approved areas (calidad_connect_item_access), or an error.
 *
 * @param int $id The item.
 * @return WP_Post|WP_Error
 */
function calidad_connect_item_post( $id ) {
	$p = get_post( (int) $id );
	if ( ! $p || ! in_array( $p->post_type, calidad_connect_types(), true ) || in_array( $p->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return new WP_Error( 'calidad_not_found', 'Not found.', array( 'status' => 404 ) );
	}
	$ok = calidad_connect_item_access( $p );
	return true === $ok ? $p : $ok;
}

/**
 * The fingerprint of a body, so an edit only lands on the text Calidad read.
 *
 * @param string $content The body.
 * @return string
 */
function calidad_connect_hash( $content ) {
	return hash( 'sha256', (string) $content );
}

/**
 * One page of the site's structure.
 *
 * @param string $what     post | page | product | attachment | terms.
 * @param int    $page     From 1.
 * @param int    $per_page At most 100.
 * @param string $taxonomy For terms: category, post_tag, product_cat.
 * @return array|WP_Error
 */
function calidad_connect_structure( $what, $page, $per_page, $taxonomy = 'category' ) {
	$ok = false;
	foreach ( calidad_connect_structure_areas( $what, $taxonomy ) as $a ) {
		$ok = $ok || calidad_connect_scope_ok( $a );
	}
	if ( ! $ok && in_array( $what, array( 'page', 'product', 'post', 'attachment', 'terms' ), true ) ) {
		return new WP_Error( 'calidad_scope', 'This area was not approved on the site.', array( 'status' => 403 ) );
	}
	$per_page = max( 1, min( 100, (int) $per_page ) );
	$page     = max( 1, (int) $page );
	if ( 'terms' === $what ) {
		$allowed = array_filter( array( 'category', 'post_tag', 'product_cat' ), 'taxonomy_exists' );
		if ( ! in_array( $taxonomy, $allowed, true ) ) {
			return new WP_Error( 'calidad_taxonomy', 'Unknown taxonomy.', array( 'status' => 400 ) );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => $per_page,
				'offset'     => ( $page - 1 ) * $per_page,
			)
		);
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $t ) {
			$out[] = array(
				'id'     => $t->term_id,
				'name'   => $t->name,
				'slug'   => $t->slug,
				'parent' => $t->parent,
				'count'  => $t->count,
				'link'   => get_term_link( $t ),
			);
		}
		return array(
			'items' => $out,
			'total' => (int) wp_count_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false ) ),
		);
	}
	if ( 'attachment' === $what ) {
		$q   = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => false,
			)
		);
		$out = array();
		foreach ( $q->posts as $a ) {
			$m     = wp_get_attachment_metadata( $a->ID );
			$out[] = array(
				'id'     => $a->ID,
				'url'    => wp_get_attachment_url( $a->ID ),
				'alt'    => (string) get_post_meta( $a->ID, '_wp_attachment_image_alt', true ),
				'title'  => $a->post_title,
				'mime'   => $a->post_mime_type,
				'width'  => isset( $m['width'] ) ? (int) $m['width'] : null,
				'height' => isset( $m['height'] ) ? (int) $m['height'] : null,
				'parent' => $a->post_parent,
			);
		}
		return array(
			'items' => $out,
			'total' => (int) $q->found_posts,
		);
	}
	if ( ! in_array( $what, calidad_connect_types(), true ) ) {
		return new WP_Error( 'calidad_type', 'Unknown type.', array( 'status' => 400 ) );
	}
	// Published items for the areas that work on them; drafts, pending and scheduled ones only with "Page and post texts".
	// With "Blog posts" as the only area for posts: the posts Calidad made, any status. Never private or password-protected.
	$args = array(
		'post_type'      => $what,
		'post_status'    => calidad_connect_scope_ok( 'content' ) ? array( 'publish', 'future', 'draft', 'pending' ) : array( 'publish' ),
		'has_password'   => false,
		'posts_per_page' => $per_page,
		'paged'          => $page,
		'orderby'        => 'ID',
		'order'          => 'ASC',
	);
	if ( 'post' === $what && ! calidad_connect_scope_ok( 'content' ) && ! calidad_connect_scope_ok( 'seo' ) && ! calidad_connect_scope_ok( 'schema' ) ) {
		$args['post_status'] = array( 'publish', 'future', 'draft', 'pending' );
		$args['meta_key']    = '_calidad_created'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only the posts Calidad made.
	}
	$q   = new WP_Query( $args );
	$out = array();
	foreach ( $q->posts as $p ) {
		$out[] = array(
			'id'       => $p->ID,
			'type'     => $p->post_type,
			'status'   => $p->post_status,
			'title'    => $p->post_title,
			'link'     => get_permalink( $p ),
			'parent'   => $p->post_parent,
			'modified' => $p->post_modified_gmt,
			'front'    => (int) get_option( 'page_on_front' ) === $p->ID,
		);
	}
	return array(
		'items'     => $out,
		'total'     => (int) $q->found_posts,
		'home'      => home_url( '/' ),
		'permalink' => (string) get_option( 'permalink_structure' ),
	);
}

/**
 * One item: title and link, and what the approved areas need: the raw body (+ its fingerprint) and excerpt, the SEO fields,
 * schema, the pictures in the body with their alt texts.
 *
 * @param int $id The item.
 * @return array|WP_Error
 */
function calidad_connect_item( $id ) {
	$p = calidad_connect_item_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	$imgs = array();
	if ( preg_match_all( '/<img\b[^>]*>/i', $p->post_content, $m ) ) {
		foreach ( $m[0] as $tag ) {
			$src = preg_match( '/\ssrc=("|\')([^"\']+)\1/i', $tag, $s ) ? $s[2] : '';
			$alt = preg_match( '/\salt=("|\')([^"\']*)\1/i', $tag, $a ) ? html_entity_decode( $a[2], ENT_QUOTES ) : null;
			$aid = preg_match( '/wp-image-(\d+)/', $tag, $w ) ? (int) $w[1] : 0;
			$imgs[] = array(
				'src'           => $src,
				'alt'           => $alt,
				'attachment_id' => $aid,
				'library_alt'   => $aid ? (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ) : null,
			);
		}
	}
	$thumb = (int) get_post_thumbnail_id( $p );
	$out   = array(
		'id'         => $p->ID,
		'type'       => $p->post_type,
		'status'     => $p->post_status,
		'link'       => get_permalink( $p ),
		'title'      => $p->post_title,
		'modified'   => $p->post_modified_gmt,
		'seo_plugin' => calidad_connect_seo_plugin(),
	);
	// Only what the approved areas need: the text of a published item is public (SEO and schema are written from it); the text of
	// a draft only with "Page and post texts", or "Blog posts" for a post Calidad made.
	$ours = calidad_connect_is_ours( $p->ID );
	$text = calidad_connect_scope_ok( 'content' ) || ( $ours && calidad_connect_scope_ok( 'posts' ) )
		|| ( 'publish' === $p->post_status && ( calidad_connect_scope_ok( 'seo' ) || calidad_connect_scope_ok( 'schema' ) ) );
	if ( $text ) {
		$out['content']      = $p->post_content;
		$out['content_hash'] = calidad_connect_hash( $p->post_content );
		$out['excerpt']      = $p->post_excerpt;
	}
	if ( calidad_connect_scope_ok( 'seo' ) ) {
		$out['seo'] = calidad_connect_seo_get( $p->ID );
	}
	if ( calidad_connect_scope_ok( 'schema' ) ) {
		$out['schema'] = (string) get_post_meta( $p->ID, '_calidad_schema', true );
	}
	if ( $text || calidad_connect_scope_ok( 'media' ) ) {
		$out['images']   = $imgs;
		$out['featured'] = $thumb ? array(
			'id'  => $thumb,
			'url' => wp_get_attachment_url( $thumb ),
			'alt' => (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ),
		) : null;
	}
	return $out;
}

/**
 * Changes the title (the page's H1), body and/or excerpt of an item. The body only when 'expected_hash' matches the current body.
 *
 * @param int   $id The item.
 * @param array $in title, content, excerpt, expected_hash.
 * @return array|WP_Error
 */
function calidad_connect_content_put( $id, array $in ) {
	$p = calidad_connect_item_post( $id );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	if ( array_key_exists( 'content', $in ) && ( ! isset( $in['expected_hash'] ) || ! hash_equals( calidad_connect_hash( $p->post_content ), (string) $in['expected_hash'] ) ) ) {
		return new WP_Error( 'calidad_changed_since', 'The text was changed on the site after Calidad read it. Read it again first.', array( 'status' => 409 ) );
	}
	$map    = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
	);
	$fields = array( 'ID' => $p->ID );
	$before = array();
	$after  = array();
	foreach ( $map as $k => $f ) {
		if ( ! array_key_exists( $k, $in ) ) {
			continue;
		}
		$v            = 'content' === $k ? wp_kses_post( (string) $in[ $k ] ) : sanitize_text_field( (string) $in[ $k ] );
		$before[ $f ] = $p->$f;
		$fields[ $f ] = $v;
	}
	if ( count( $fields ) < 2 ) {
		return new WP_Error( 'calidad_nothing', 'Nothing to change.', array( 'status' => 400 ) );
	}
	$r = wp_update_post( wp_slash( $fields ), true );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$now = get_post( $p->ID );
	foreach ( array_keys( $before ) as $f ) {
		$after[ $f ] = $now->$f;
	}
	$cid = calidad_connect_record( 'content', $p->post_type, $p->ID, sprintf( 'Text: %s', $now->post_title ), $before, $after );
	return array(
		'ok'           => true,
		'change_id'    => $cid,
		'content_hash' => calidad_connect_hash( $now->post_content ),
	);
}

/**
 * Alt texts of images in the media library: [{id, alt}], at most 100 per call. One change per image (each undoable).
 *
 * @param array $list The images.
 * @return array|WP_Error
 */
function calidad_connect_alt_put( array $list ) {
	$done = array();
	foreach ( array_slice( $list, 0, 100 ) as $x ) {
		$aid = isset( $x['id'] ) ? (int) $x['id'] : 0;
		if ( $aid <= 0 || 'attachment' !== get_post_type( $aid ) || ! wp_attachment_is_image( $aid ) ) {
			continue;
		}
		$old = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
		$new = mb_substr( sanitize_text_field( (string) ( $x['alt'] ?? '' ) ), 0, 250 );
		if ( $old === $new ) {
			continue;
		}
		calidad_connect_set_meta( $aid, '_wp_attachment_image_alt', $new );
		$done[] = array(
			'id'        => $aid,
			'change_id' => calidad_connect_record( 'alt', 'attachment', $aid, sprintf( 'Alt text: %s', get_the_title( $aid ) ), array( '_wp_attachment_image_alt' => $old ), array( '_wp_attachment_image_alt' => $new ) ),
		);
	}
	return array(
		'ok'   => true,
		'done' => $done,
	);
}

/**
 * Creates or updates a blog post (post type post only). Author = the administrator who approved Calidad. Updating a post
 * Calidad did not make needs the "Page and post texts" area as well.
 *
 * @param int   $id 0 = new.
 * @param array $in title, content, excerpt, status (draft|publish|future), date_gmt (Y-m-d H:i:s, for future), categories (ids),
 *                  tags (names), featured_media (id).
 * @return array|WP_Error
 */
function calidad_connect_post_put( $id, array $in ) {
	$author = calidad_connect_approver();
	$status = isset( $in['status'] ) ? (string) $in['status'] : ( $id > 0 ? null : 'draft' );
	if ( null !== $status && ! in_array( $status, array( 'draft', 'publish', 'future' ), true ) ) {
		return new WP_Error( 'calidad_status', 'Unknown status.', array( 'status' => 400 ) );
	}
	$fields = array( 'post_type' => 'post' );
	if ( null !== $status ) {
		$fields['post_status'] = $status;
	}
	if ( isset( $in['title'] ) ) {
		$fields['post_title'] = sanitize_text_field( (string) $in['title'] );
	}
	if ( isset( $in['content'] ) ) {
		$fields['post_content'] = wp_kses_post( (string) $in['content'] );
	}
	if ( isset( $in['excerpt'] ) ) {
		$fields['post_excerpt'] = sanitize_textarea_field( (string) $in['excerpt'] );
	}
	if ( 'future' === $status ) {
		$ts = isset( $in['date_gmt'] ) ? strtotime( (string) $in['date_gmt'] . ' UTC' ) : false;
		if ( ! $ts || $ts <= time() ) {
			return new WP_Error( 'calidad_date', 'A scheduled post needs a time in the future.', array( 'status' => 400 ) );
		}
		$fields['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $ts );
		$fields['post_date']     = get_date_from_gmt( $fields['post_date_gmt'] );
	}
	if ( isset( $in['categories'] ) ) {
		$fields['post_category'] = array_values( array_filter( array_map( 'intval', (array) $in['categories'] ), 'term_exists' ) );
	}
	if ( isset( $in['category_name'] ) && '' !== trim( (string) $in['category_name'] ) ) {
		$name = sanitize_text_field( (string) $in['category_name'] );
		$term = get_term_by( 'name', $name, 'category' );
		if ( ! $term ) {
			$made = wp_insert_term( $name, 'category' );
			$term = is_wp_error( $made ) ? null : get_term( (int) $made['term_id'], 'category' );
		}
		if ( $term ) {
			$fields['post_category'] = array( (int) $term->term_id );
		}
	}
	if ( isset( $in['tags'] ) ) {
		$fields['tags_input'] = array_slice( array_map( 'sanitize_text_field', (array) $in['tags'] ), 0, 20 );
	}
	$thumb = isset( $in['featured_media'] ) ? (int) $in['featured_media'] : null;
	if ( $thumb && ( 'attachment' !== get_post_type( $thumb ) || ! wp_attachment_is_image( $thumb ) ) ) {
		return new WP_Error( 'calidad_media', 'The featured image does not exist.', array( 'status' => 400 ) );
	}
	if ( $id > 0 ) {
		$p = get_post( $id );
		if ( ! $p || 'post' !== $p->post_type || in_array( $p->post_status, array( 'trash', 'private' ), true ) || '' !== (string) $p->post_password ) {
			return new WP_Error( 'calidad_not_found', 'Not found.', array( 'status' => 404 ) );
		}
		if ( ! calidad_connect_is_ours( $p->ID ) && ! calidad_connect_scope_ok( 'content' ) ) {
			return new WP_Error( 'calidad_scope', 'Changing a post Calidad did not make needs the "Page and post texts" area.', array( 'status' => 403 ) );
		}
		$before = array(
			'post_title'    => $p->post_title,
			'post_content'  => $p->post_content,
			'post_excerpt'  => $p->post_excerpt,
			'post_status'   => $p->post_status,
			'post_date'     => $p->post_date,
			'post_date_gmt' => $p->post_date_gmt,
			'_thumbnail_id' => get_post_thumbnail_id( $p ) ? (int) get_post_thumbnail_id( $p ) : null,
		);
		$fields['ID'] = $id;
		$r            = wp_update_post( wp_slash( $fields ), true );
	} else {
		if ( $author <= 0 ) {
			return new WP_Error( 'calidad_approver', 'No approving administrator.', array( 'status' => 403 ) );
		}
		$fields['post_author'] = $author;
		$r                     = wp_insert_post( wp_slash( $fields ), true );
	}
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$pid = (int) $r;
	if ( null !== $thumb ) {
		if ( $thumb > 0 ) {
			set_post_thumbnail( $pid, $thumb );
		} else {
			delete_post_thumbnail( $pid );
		}
	}
	$now = get_post( $pid );
	if ( $id > 0 ) {
		$after = array(
			'post_title'   => $now->post_title,
			'post_content' => $now->post_content,
			'post_excerpt' => $now->post_excerpt,
		);
		$cid   = calidad_connect_record( 'post_update', 'post', $pid, sprintf( 'Blog post changed: %s', $now->post_title ), $before, $after );
	} else {
		update_post_meta( $pid, '_calidad_created', 1 );
		$cid = calidad_connect_record( 'post_create', 'post', $pid, sprintf( 'New blog post: %s', $now->post_title ), null, array( 'post_status' => $now->post_status ) );
	}
	return array(
		'ok'        => true,
		'id'        => $pid,
		'status'    => $now->post_status,
		'link'      => get_permalink( $now ),
		'change_id' => $cid,
	);
}

/**
 * Moves a blog post Calidad made to the trash (never anything else).
 *
 * @param int $id The post.
 * @return array|WP_Error
 */
function calidad_connect_post_trash( $id ) {
	$p = get_post( $id );
	if ( ! $p || 'post' !== $p->post_type || ! get_post_meta( $p->ID, '_calidad_created', true ) ) {
		return new WP_Error( 'calidad_not_ours', 'Only blog posts Calidad made can be taken down.', array( 'status' => 403 ) );
	}
	$before = array( 'post_status' => $p->post_status );
	if ( 'trash' !== $p->post_status && ! wp_trash_post( $p->ID ) ) {
		return new WP_Error( 'calidad_trash', 'The post could not be moved to the trash.', array( 'status' => 500 ) );
	}
	return array(
		'ok'        => true,
		'change_id' => calidad_connect_record( 'post_trash', 'post', $p->ID, sprintf( 'Blog post taken down: %s', $p->post_title ), $before, array( 'post_status' => 'trash' ) ),
	);
}

/**
 * The hosts images may be fetched from: Calidad's own (filterable for a test install).
 *
 * @return string[]
 */
function calidad_connect_media_hosts() {
	return (array) apply_filters( 'calidad_connect_media_hosts', array( 'calidad.se' ) );
}

/**
 * Adds an image to the media library from Calidad's https address (jpeg, png, webp, gif; at most 10 MB).
 *
 * @param string $url   The image.
 * @param string $alt   Its alt text.
 * @param string $title Its title.
 * @return array|WP_Error
 */
function calidad_connect_media_add( $url, $alt, $title ) {
	$u    = wp_parse_url( $url );
	$host = isset( $u['host'] ) ? strtolower( $u['host'] ) : '';
	$ok   = false;
	foreach ( calidad_connect_media_hosts() as $h ) {
		$h  = strtolower( (string) $h );
		$ok = $ok || $host === $h || substr( $host, -strlen( '.' . $h ) ) === '.' . $h;
	}
	$https = 'https' === ( $u['scheme'] ?? '' ) || ( 'http' === ( $u['scheme'] ?? '' ) && apply_filters( 'calidad_connect_media_allow_http', false ) );
	if ( ! $ok || ! $https ) {
		return new WP_Error( 'calidad_media_host', 'Images are only taken from Calidad.', array( 'status' => 400 ) );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$tmp = download_url( $url, 30 );
	if ( is_wp_error( $tmp ) ) {
		return $tmp;
	}
	$size = (int) filesize( $tmp );
	$type = wp_get_image_mime( $tmp );
	if ( $size <= 0 || $size > CALIDAD_CONNECT_MEDIA_MAX || ! in_array( $type, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
		wp_delete_file( $tmp );
		return new WP_Error( 'calidad_media_type', 'Only jpeg, png, webp or gif images up to 10 MB.', array( 'status' => 400 ) );
	}
	$ext  = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	)[ $type ];
	$name = sanitize_file_name( ( '' !== $title ? $title : 'calidad' ) ) . '.' . $ext;
	$aid  = media_handle_sideload(
		array(
			'name'     => $name,
			'tmp_name' => $tmp,
		),
		0,
		sanitize_text_field( $title )
	);
	if ( is_wp_error( $aid ) ) {
		wp_delete_file( $tmp );
		return $aid;
	}
	if ( '' !== $alt ) {
		update_post_meta( $aid, '_wp_attachment_image_alt', mb_substr( sanitize_text_field( $alt ), 0, 250 ) );
	}
	return array(
		'ok'        => true,
		'id'        => (int) $aid,
		'url'       => wp_get_attachment_url( $aid ),
		'change_id' => calidad_connect_record( 'media', 'attachment', (int) $aid, sprintf( 'New image: %s', $name ), null, array( 'id' => (int) $aid ) ),
	);
}

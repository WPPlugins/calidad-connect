<?php
/**
 * The log of everything Calidad changed on this site: before and after per change, shown under Settings -> Calidad, and undone
 * from there or by Calidad. The plugin's own tables: {prefix}calidad_changes, {prefix}calidad_redirects and {prefix}calidad_nonces
 * (the used request nonces, kept 10 minutes, and the write lock).
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Creates or updates the plugin's three tables (on activation and on every update). */
function calidad_connect_install_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$cs = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$wpdb->prefix}calidad_changes (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			kind varchar(32) NOT NULL,
			object_type varchar(32) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			summary varchar(255) NOT NULL DEFAULT '',
			before_json longtext NULL,
			after_json longtext NULL,
			status varchar(16) NOT NULL DEFAULT 'done',
			undone_at datetime NULL,
			PRIMARY KEY  (id),
			KEY object (object_type, object_id),
			KEY created_at (created_at)
		) $cs;"
	);
	dbDelta(
		"CREATE TABLE {$wpdb->prefix}calidad_redirects (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			from_path varchar(191) NOT NULL,
			to_url varchar(2048) NOT NULL,
			code smallint(5) unsigned NOT NULL DEFAULT 301,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY from_path (from_path)
		) $cs;"
	);
	dbDelta(
		"CREATE TABLE {$wpdb->prefix}calidad_nonces (
			nonce_hash varchar(64) NOT NULL,
			seen_at int(10) unsigned NOT NULL,
			PRIMARY KEY  (nonce_hash),
			KEY seen_at (seen_at)
		) $cs;"
	);
}

/**
 * The area a logged change belongs to (an undo from Calidad needs it to be approved still). A change to a blog post Calidad did
 * not make belongs to "Page and post texts".
 *
 * @param array $c The change (calidad_connect_change).
 * @return string '' when unknown.
 */
function calidad_connect_change_scope( array $c ) {
	$map = array(
		'seo'             => 'seo',
		'content'         => 'content',
		'alt'             => 'media',
		'media'           => 'media',
		'schema'          => 'schema',
		'site_schema'     => 'schema',
		'post_create'     => 'posts',
		'post_trash'      => 'posts',
		'post_update'     => 'posts',
		'redirect_add'    => 'site',
		'redirect_delete' => 'site',
		'sitemap'         => 'site',
		'llms'            => 'site',
	);
	$scope = $map[ (string) $c['kind'] ] ?? '';
	if ( 'post_update' === $c['kind'] && ! calidad_connect_is_ours( (int) $c['object_id'] ) ) {
		$scope = 'content';
	}
	return $scope;
}

/**
 * The kinds of change in the areas that are approved now (Calidad's view of the log shows only these).
 *
 * @return string[]
 */
function calidad_connect_approved_kinds() {
	$kinds = array(
		'seo'     => array( 'seo' ),
		'content' => array( 'content', 'post_update' ),
		'media'   => array( 'alt', 'media' ),
		'schema'  => array( 'schema', 'site_schema' ),
		'posts'   => array( 'post_create', 'post_trash', 'post_update' ),
		'site'    => array( 'redirect_add', 'redirect_delete', 'sitemap', 'llms' ),
	);
	$out   = array();
	foreach ( $kinds as $scope => $list ) {
		if ( calidad_connect_scope_ok( $scope ) ) {
			$out = array_merge( $out, $list );
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Records one change and returns its id.
 *
 * @param string $kind        seo | content | alt | schema | site_schema | post_create | post_update | media | redirect_add | redirect_delete | sitemap | llms.
 * @param string $object_type post, page, product, attachment, site.
 * @param int    $object_id   The item, 0 for the site.
 * @param string $summary     A short line for the log.
 * @param mixed  $before      What it was (enough to undo).
 * @param mixed  $after       What it became.
 * @return int
 */
function calidad_connect_record( $kind, $object_type, $object_id, $summary, $before, $after ) {
	global $wpdb;
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
		$wpdb->prefix . 'calidad_changes',
		array(
			'created_at'  => current_time( 'mysql', true ),
			'kind'        => $kind,
			'object_type' => $object_type,
			'object_id'   => (int) $object_id,
			'summary'     => mb_substr( $summary, 0, 255 ),
			'before_json' => wp_json_encode( $before ),
			'after_json'  => wp_json_encode( $after ),
			'status'      => 'done',
		)
	);
	return (int) $wpdb->insert_id;
}

/**
 * One change, decoded, or null.
 *
 * @param int $id The change.
 * @return array|null
 */
function calidad_connect_change( $id ) {
	global $wpdb;
	$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}calidad_changes WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
	if ( ! $r ) {
		return null;
	}
	$r['before'] = json_decode( (string) $r['before_json'], true );
	$r['after']  = json_decode( (string) $r['after_json'], true );
	return $r;
}

/**
 * The latest changes, newest first.
 *
 * @param int           $page     From 1.
 * @param int           $per_page At most 100.
 * @param string[]|null $kinds    Only these kinds (Calidad's view: the approved areas); null = all (the log page).
 * @return array{items:array,total:int}
 */
function calidad_connect_changes( $page = 1, $per_page = 20, $kinds = null ) {
	global $wpdb;
	$per_page = max( 1, min( 100, (int) $per_page ) );
	$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;
	if ( null !== $kinds ) {
		$kinds = array_values( array_filter( array_map( 'sanitize_key', (array) $kinds ) ) );
		if ( ! $kinds ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$in    = implode( ', ', array_fill( 0, count( $kinds ), '%s' ) );
		$items = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, kind, object_type, object_id, summary, status, undone_at FROM {$wpdb->prefix}calidad_changes WHERE kind IN ($in) ORDER BY id DESC LIMIT %d OFFSET %d", ...array_merge( $kinds, array( $per_page, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table; $in is one %s per kind.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}calidad_changes WHERE kind IN ($in)", ...$kinds ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table; $in is one %s per kind.
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}
	$items    = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, kind, object_type, object_id, summary, status, undone_at FROM {$wpdb->prefix}calidad_changes ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
	$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}calidad_changes" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
	return array(
		'items' => is_array( $items ) ? $items : array(),
		'total' => $total,
	);
}

/**
 * Undoes one change (from the log page or from Calidad). Content that changed again since is not overwritten. The callers hold
 * the write lock (calidad_connect_lock); Calidad's undo route also checks that the change's area is still approved.
 *
 * @param int $id The change.
 * @return true|WP_Error
 */
function calidad_connect_undo( $id ) {
	global $wpdb;
	$c = calidad_connect_change( $id );
	if ( ! $c ) {
		return new WP_Error( 'calidad_no_change', __( 'That change does not exist.', 'calidad-connect' ), array( 'status' => 404 ) );
	}
	if ( 'done' !== $c['status'] ) {
		return new WP_Error( 'calidad_already_undone', __( 'That change is already undone.', 'calidad-connect' ), array( 'status' => 409 ) );
	}
	$b   = is_array( $c['before'] ) ? $c['before'] : array();
	$a   = is_array( $c['after'] ) ? $c['after'] : array();
	$oid = (int) $c['object_id'];
	switch ( $c['kind'] ) {
		case 'seo':
			$r = calidad_connect_seo_put( $oid, $b );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			break;
		case 'alt':
		case 'schema':
			foreach ( $b as $key => $val ) {
				calidad_connect_set_meta( $oid, (string) $key, $val );
			}
			break;
		case 'content':
		case 'post_update':
			$post = get_post( $oid );
			if ( ! $post ) {
				return new WP_Error( 'calidad_gone', __( 'The page no longer exists.', 'calidad-connect' ), array( 'status' => 404 ) );
			}
			foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $f ) {
				if ( isset( $a[ $f ] ) && (string) $post->$f !== (string) $a[ $f ] ) {
					return new WP_Error( 'calidad_changed_since', __( 'The page was changed again after Calidad, so it is not undone automatically.', 'calidad-connect' ), array( 'status' => 409 ) );
				}
			}
			$fields = array( 'ID' => $oid );
			foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_date_gmt' ) as $f ) {
				if ( array_key_exists( $f, $b ) ) {
					$fields[ $f ] = $b[ $f ];
				}
			}
			$r = wp_update_post( wp_slash( $fields ), true );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			if ( array_key_exists( '_thumbnail_id', $b ) ) {
				calidad_connect_set_meta( $oid, '_thumbnail_id', $b['_thumbnail_id'] );
			}
			break;
		case 'post_trash':
			if ( get_post( $oid ) && ! wp_untrash_post( $oid ) ) {
				return new WP_Error( 'calidad_untrash', __( 'The post could not be restored.', 'calidad-connect' ) );
			}
			if ( isset( $b['post_status'] ) && 'trash' !== $b['post_status'] ) {
				wp_update_post( array( 'ID' => $oid, 'post_status' => $b['post_status'] ) );
			}
			break;
		case 'post_create':
			if ( get_post( $oid ) && ! wp_trash_post( $oid ) ) {
				return new WP_Error( 'calidad_trash', __( 'The post could not be moved to the trash.', 'calidad-connect' ) );
			}
			break;
		case 'media':
			if ( get_post( $oid ) && 'attachment' === get_post_type( $oid ) ) {
				wp_delete_attachment( $oid, true );
			}
			break;
		case 'site_schema':
		case 'sitemap':
		case 'llms':
			$opt = isset( $b['option'] ) ? (string) $b['option'] : '';
			if ( in_array( $opt, array( 'calidad_connect_site_schema', 'calidad_connect_sitemap', 'calidad_connect_llms' ), true ) ) {
				if ( null === $b['value'] ) {
					delete_option( $opt );
				} else {
					update_option( $opt, $b['value'], false );
				}
			}
			break;
		case 'redirect_add':
			$wpdb->delete( $wpdb->prefix . 'calidad_redirects', array( 'from_path' => (string) ( $a['from_path'] ?? '' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
			if ( ! empty( $b['from_path'] ) ) {
				calidad_connect_redirect_put( (string) $b['from_path'], (string) $b['to_url'], (int) $b['code'] );
			}
			break;
		case 'redirect_delete':
			if ( ! empty( $b['from_path'] ) ) {
				calidad_connect_redirect_put( (string) $b['from_path'], (string) $b['to_url'], (int) $b['code'] );
			}
			break;
		default:
			return new WP_Error( 'calidad_cannot_undo', __( 'This change cannot be undone.', 'calidad-connect' ) );
	}
	$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API for it.
		$wpdb->prefix . 'calidad_changes',
		array(
			'status'    => 'undone',
			'undone_at' => current_time( 'mysql', true ),
		),
		array(
			'id'     => (int) $id,
			'status' => 'done',
		)
	);
	return true;
}

/**
 * Sets or deletes one post meta value (null = delete); used by the writes and by undo.
 *
 * @param int    $post_id The item.
 * @param string $key     The meta key.
 * @param mixed  $value   The value, null to delete.
 */
function calidad_connect_set_meta( $post_id, $key, $value ) {
	if ( null === $value || '' === $value ) {
		delete_post_meta( $post_id, $key );
	} else {
		update_post_meta( $post_id, $key, wp_slash( $value ) );
	}
}

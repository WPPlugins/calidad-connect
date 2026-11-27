<?php
/**
 * SEO fields per page / post / product: SEO title, meta description, canonical, noindex, nofollow, og:title, og:description.
 * With Yoast SEO, Rank Math or All in One SEO the fields are written where that plugin keeps them, so its own screens show them.
 * Without one, the plugin keeps its own fields and prints them in <head>. Schema (JSON-LD) is always printed by this plugin.
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CALIDAD_CONNECT_SEO_FIELDS = array( 'title', 'description', 'canonical', 'noindex', 'nofollow', 'og_title', 'og_description' );

/**
 * The active SEO plugin: 'yoast', 'rankmath', 'aioseo' or null.
 *
 * @return string|null
 */
function calidad_connect_seo_plugin() {
	if ( defined( 'WPSEO_VERSION' ) ) {
		return 'yoast';
	}
	if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
		return 'rankmath';
	}
	if ( defined( 'AIOSEO_VERSION' ) && class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
		return 'aioseo';
	}
	return null;
}

/**
 * Meta keys of the text fields for Yoast, Rank Math and the plugin's own storage.
 *
 * @param string|null $p The SEO plugin.
 * @return array<string,string>
 */
function calidad_connect_seo_keys( $p ) {
	if ( 'yoast' === $p ) {
		return array(
			'title'          => '_yoast_wpseo_title',
			'description'    => '_yoast_wpseo_metadesc',
			'canonical'      => '_yoast_wpseo_canonical',
			'og_title'       => '_yoast_wpseo_opengraph-title',
			'og_description' => '_yoast_wpseo_opengraph-description',
		);
	}
	if ( 'rankmath' === $p ) {
		return array(
			'title'          => 'rank_math_title',
			'description'    => 'rank_math_description',
			'canonical'      => 'rank_math_canonical_url',
			'og_title'       => 'rank_math_facebook_title',
			'og_description' => 'rank_math_facebook_description',
		);
	}
	return array(
		'title'          => '_calidad_seo_title',
		'description'    => '_calidad_seo_description',
		'canonical'      => '_calidad_canonical',
		'og_title'       => '_calidad_og_title',
		'og_description' => '_calidad_og_description',
	);
}

/**
 * All SEO fields of one item, as Calidad sees them (noindex / nofollow as booleans).
 *
 * @param int $id The item.
 * @return array
 */
function calidad_connect_seo_get( $id ) {
	$p   = calidad_connect_seo_plugin();
	$out = array();
	if ( 'aioseo' === $p ) {
		$m   = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
		$out = array(
			'title'          => (string) $m->title,
			'description'    => (string) $m->description,
			'canonical'      => (string) $m->canonical_url,
			'noindex'        => (bool) $m->robots_noindex,
			'nofollow'       => (bool) $m->robots_nofollow,
			'og_title'       => (string) $m->og_title,
			'og_description' => (string) $m->og_description,
		);
		return $out;
	}
	foreach ( calidad_connect_seo_keys( $p ) as $f => $k ) {
		$out[ $f ] = (string) get_post_meta( $id, $k, true );
	}
	if ( 'yoast' === $p ) {
		$out['noindex']  = '1' === (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true );
		$out['nofollow'] = '1' === (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-nofollow', true );
	} elseif ( 'rankmath' === $p ) {
		$r               = (array) get_post_meta( $id, 'rank_math_robots', true );
		$out['noindex']  = in_array( 'noindex', $r, true );
		$out['nofollow'] = in_array( 'nofollow', $r, true );
	} else {
		$r               = explode( ',', (string) get_post_meta( $id, '_calidad_robots', true ) );
		$out['noindex']  = in_array( 'noindex', $r, true );
		$out['nofollow'] = in_array( 'nofollow', $r, true );
	}
	return $out;
}

/**
 * Writes SEO fields of one item (only the ones given). Text is sanitized; canonical must be an http(s) address.
 *
 * @param int   $id     The item.
 * @param array $fields field => value.
 * @return true|WP_Error
 */
function calidad_connect_seo_put( $id, array $fields ) {
	$clean = array();
	foreach ( $fields as $f => $v ) {
		if ( ! in_array( $f, CALIDAD_CONNECT_SEO_FIELDS, true ) ) {
			continue;
		}
		if ( 'noindex' === $f || 'nofollow' === $f ) {
			$clean[ $f ] = (bool) $v;
		} elseif ( 'canonical' === $f ) {
			$u = esc_url_raw( (string) $v, array( 'http', 'https' ) );
			if ( '' !== (string) $v && '' === $u ) {
				return new WP_Error( 'calidad_bad_canonical', 'The canonical address is not valid.', array( 'status' => 400 ) );
			}
			$clean[ $f ] = $u;
		} else {
			$clean[ $f ] = sanitize_text_field( (string) $v );
		}
	}
	$p = calidad_connect_seo_plugin();
	if ( 'aioseo' === $p ) {
		$map = array(
			'title'          => 'title',
			'description'    => 'description',
			'canonical'      => 'canonical_url',
			'noindex'        => 'robots_noindex',
			'nofollow'       => 'robots_nofollow',
			'og_title'       => 'og_title',
			'og_description' => 'og_description',
		);
		$m   = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
		if ( ! $m->exists() ) {
			$m->post_id = $id;
		}
		foreach ( $clean as $f => $v ) {
			$m->{ $map[ $f ] } = $v;
			if ( 'noindex' === $f || 'nofollow' === $f ) {
				$m->robots_default = 0;
			}
		}
		$m->save();
		return true;
	}
	$keys = calidad_connect_seo_keys( $p );
	foreach ( $clean as $f => $v ) {
		if ( isset( $keys[ $f ] ) ) {
			calidad_connect_set_meta( $id, $keys[ $f ], $v );
		}
	}
	if ( array_key_exists( 'noindex', $clean ) || array_key_exists( 'nofollow', $clean ) ) {
		$cur = calidad_connect_seo_get( $id );
		$ni  = array_key_exists( 'noindex', $clean ) ? $clean['noindex'] : $cur['noindex'];
		$nf  = array_key_exists( 'nofollow', $clean ) ? $clean['nofollow'] : $cur['nofollow'];
		if ( 'yoast' === $p ) {
			calidad_connect_set_meta( $id, '_yoast_wpseo_meta-robots-noindex', $ni ? '1' : null );
			calidad_connect_set_meta( $id, '_yoast_wpseo_meta-robots-nofollow', $nf ? '1' : null );
		} elseif ( 'rankmath' === $p ) {
			calidad_connect_set_meta( $id, 'rank_math_robots', array( $ni ? 'noindex' : 'index', $nf ? 'nofollow' : 'follow' ) );
		} else {
			calidad_connect_set_meta( $id, '_calidad_robots', implode( ',', array_filter( array( $ni ? 'noindex' : '', $nf ? 'nofollow' : '' ) ) ) );
		}
	}
	clean_post_cache( $id );
	return true;
}

// Without an SEO plugin, the plugin's own fields go into <head>. Schema always does.
add_filter( 'pre_get_document_title', 'calidad_connect_document_title', 20 );
add_filter( 'get_canonical_url', 'calidad_connect_canonical', 20, 2 );
add_filter( 'wp_robots', 'calidad_connect_robots', 20 );
add_action( 'wp_head', 'calidad_connect_head', 5 );

/**
 * The page title from the plugin's own field.
 *
 * @param string $title What WordPress would use.
 * @return string
 */
function calidad_connect_document_title( $title ) {
	if ( calidad_connect_seo_plugin() || ! is_singular() ) {
		return $title;
	}
	$t = (string) get_post_meta( get_queried_object_id(), '_calidad_seo_title', true );
	return '' !== $t ? $t : $title;
}

/**
 * The canonical address from the plugin's own field.
 *
 * @param string  $url  What WordPress would use.
 * @param WP_Post $post The item.
 * @return string
 */
function calidad_connect_canonical( $url, $post ) {
	if ( calidad_connect_seo_plugin() || ! $post ) {
		return $url;
	}
	$c = (string) get_post_meta( $post->ID, '_calidad_canonical', true );
	return '' !== $c ? $c : $url;
}

/**
 * Noindex / nofollow from the plugin's own field.
 *
 * @param array $robots What WordPress would print.
 * @return array
 */
function calidad_connect_robots( $robots ) {
	if ( calidad_connect_seo_plugin() || ! is_singular() ) {
		return $robots;
	}
	$r = explode( ',', (string) get_post_meta( get_queried_object_id(), '_calidad_robots', true ) );
	if ( in_array( 'noindex', $r, true ) ) {
		$robots['noindex'] = true;
		unset( $robots['max-image-preview'] );
	}
	if ( in_array( 'nofollow', $r, true ) ) {
		$robots['nofollow'] = true;
	}
	return $robots;
}

/** Meta description and og fields (own storage only), then schema: the item's, and the site's on the front page. */
function calidad_connect_head() {
	$blocks = array();
	if ( is_singular() ) {
		$id = get_queried_object_id();
		if ( ! calidad_connect_seo_plugin() ) {
			$v = (string) get_post_meta( $id, '_calidad_seo_description', true );
			if ( '' !== $v ) {
				echo '<meta name="description" content="' . esc_attr( $v ) . '">' . "\n";
			}
			foreach ( array( 'og:title' => '_calidad_og_title', 'og:description' => '_calidad_og_description' ) as $prop => $k ) {
				$v = (string) get_post_meta( $id, $k, true );
				if ( '' !== $v ) {
					echo '<meta property="' . esc_attr( $prop ) . '" content="' . esc_attr( $v ) . '">' . "\n";
				}
			}
		}
		$blocks[] = (string) get_post_meta( $id, '_calidad_schema', true );
	}
	if ( is_front_page() ) {
		$blocks[] = (string) get_option( 'calidad_connect_site_schema', '' );
	}
	foreach ( $blocks as $s ) {
		$j = '' !== $s ? json_decode( $s, true ) : null;
		if ( is_array( $j ) ) {
			echo '<script type="application/ld+json">' . wp_json_encode( $j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n";
		}
	}
}

/**
 * Checks schema JSON and returns it re-encoded (or '' to remove), or an error.
 *
 * @param mixed $raw A JSON string or an array.
 * @return string|WP_Error
 */
function calidad_connect_schema_clean( $raw ) {
	if ( is_array( $raw ) ) {
		$j = $raw;
	} else {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		$j = json_decode( $raw, true );
	}
	if ( ! is_array( $j ) || ( ! isset( $j['@context'] ) && ! isset( $j['@graph'] ) && ! isset( $j[0] ) ) ) {
		return new WP_Error( 'calidad_bad_schema', 'The schema is not valid JSON-LD.', array( 'status' => 400 ) );
	}
	$s = wp_json_encode( $j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( strlen( $s ) > 65536 ) {
		return new WP_Error( 'calidad_schema_big', 'The schema is too big.', array( 'status' => 400 ) );
	}
	return $s;
}

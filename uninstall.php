<?php
/**
 * Uninstall: the plugin's options and its three tables go. What Calidad wrote into pages and SEO fields stays (it is the site's content).
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
foreach ( array( 'calidad_connect', 'calidad_connect_welcome', 'calidad_connect_db', 'calidad_connect_site_schema', 'calidad_connect_sitemap', 'calidad_connect_llms' ) as $calidad_connect_opt ) {
	delete_option( $calidad_connect_opt );
}
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}calidad_changes" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, on uninstall.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}calidad_redirects" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, on uninstall.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}calidad_nonces" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, on uninstall.
flush_rewrite_rules( false );

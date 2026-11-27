<?php
/**
 * Plugin Name:       Calidad Connect
 * Plugin URI:        https://calidad.se/calidad-automation/
 * Description:       Lets Calidad, the marketing agency, improve your site's SEO and content: SEO fields, texts, image alt texts, schema, blog posts, redirects and llms.txt. Only what you approve, through signed requests, every change logged here and undoable. No user account or password is created or shared.
 * Version:           3.0.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Calidad
 * Author URI:        https://calidad.se/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       calidad-connect
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CALIDAD_CONNECT_VERSION', '3.0.1' );
define( 'CALIDAD_CONNECT_FILE', __FILE__ );
define( 'CALIDAD_CONNECT_DIR', plugin_dir_path( __FILE__ ) );

require_once CALIDAD_CONNECT_DIR . 'includes/auth.php';
require_once CALIDAD_CONNECT_DIR . 'includes/changes.php';
require_once CALIDAD_CONNECT_DIR . 'includes/seo.php';
require_once CALIDAD_CONNECT_DIR . 'includes/content.php';
require_once CALIDAD_CONNECT_DIR . 'includes/files.php';
require_once CALIDAD_CONNECT_DIR . 'includes/rest.php';
require_once CALIDAD_CONNECT_DIR . 'includes/connect.php';

if ( is_admin() ) {
	require_once CALIDAD_CONNECT_DIR . 'includes/admin.php';
}

register_activation_hook( __FILE__, 'calidad_connect_activate' );
// On init after the plugin's rewrite rules (priority 10): the rewrite API does not exist yet on plugins_loaded.
add_action( 'init', 'calidad_connect_maybe_upgrade', 20 );

/** Activation: the plugin's own tables, the rewrite rules for llms.txt and the sitemap, the one welcome notice. */
function calidad_connect_activate() {
	calidad_connect_install_tables();
	calidad_connect_remove_v2_keys();
	calidad_connect_rewrite_rules();
	flush_rewrite_rules( false );
	if ( ! calidad_connect_is_connected() ) {
		update_option( 'calidad_connect_welcome', 1, false );
	}
	update_option( 'calidad_connect_db', CALIDAD_CONNECT_VERSION, false );
}

/** After an update (activation does not run then): the same tables and rules, once per version. Runs on init (before any REST request). */
function calidad_connect_maybe_upgrade() {
	if ( get_option( 'calidad_connect_db' ) === CALIDAD_CONNECT_VERSION ) {
		return;
	}
	calidad_connect_install_tables();
	calidad_connect_remove_v2_keys();
	calidad_connect_rewrite_rules();
	flush_rewrite_rules( false );
	update_option( 'calidad_connect_db', CALIDAD_CONNECT_VERSION, false );
}

/**
 * Version 2.0 connected through an application password ("Calidad Automation"). 3.0 never uses one: any left from 2.0 is revoked
 * here, on activation and on update. The user 2.0 made (if any) is left for the administrator to remove under Users.
 */
function calidad_connect_remove_v2_keys() {
	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		return;
	}
	$users = get_users(
		array(
			'meta_key' => '_application_passwords', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, on activation / update.
			'fields'   => 'ID',
		)
	);
	foreach ( $users as $uid ) {
		foreach ( WP_Application_Passwords::get_user_application_passwords( (int) $uid ) as $ap ) {
			if ( isset( $ap['app_id'] ) && '6f0d6c2e-2b1a-4f6e-9a77-ca11dad0c0de' === $ap['app_id'] ) {
				WP_Application_Passwords::delete_application_password( (int) $uid, $ap['uuid'] );
			}
		}
	}
	$old = get_option( 'calidad_connect' );
	if ( is_array( $old ) && isset( $old['uuid'] ) && empty( $old['secret'] ) ) {
		delete_option( 'calidad_connect' );
	}
}

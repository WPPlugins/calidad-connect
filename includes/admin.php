<?php
/**
 * Settings -> Calidad: connect (code + what Calidad may do), and when connected: status, the approved areas, Disconnect, and the
 * activity log with Undo. Plus the Settings link on the Plugins screen, one dismissible notice after activation and the suggested
 * privacy policy text. Every form has a nonce and needs manage_options.
 *
 * @package Calidad_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CALIDAD_CONNECT_PAGE = 'calidad-connect';

add_action( 'admin_menu', 'calidad_connect_menu' );
add_action( 'admin_enqueue_scripts', 'calidad_connect_assets' );
add_action( 'admin_post_calidad_connect_connect', 'calidad_connect_handle_connect' );
add_action( 'admin_post_calidad_connect_disconnect', 'calidad_connect_handle_disconnect' );
add_action( 'admin_post_calidad_connect_scopes', 'calidad_connect_handle_scopes' );
add_action( 'admin_post_calidad_connect_undo', 'calidad_connect_handle_undo' );
add_action( 'admin_post_calidad_connect_dismiss', 'calidad_connect_handle_dismiss' );
add_action( 'admin_notices', 'calidad_connect_welcome_notice' );
add_action( 'admin_init', 'calidad_connect_privacy_text' );
add_filter( 'plugin_action_links_' . plugin_basename( CALIDAD_CONNECT_FILE ), 'calidad_connect_action_links' );

/** Settings -> Calidad. */
function calidad_connect_menu() {
	add_options_page( 'Calidad Connect', 'Calidad', 'manage_options', CALIDAD_CONNECT_PAGE, 'calidad_connect_render' );
}

/**
 * The page's own CSS, on this page only.
 *
 * @param string $hook The admin page.
 */
function calidad_connect_assets( $hook ) {
	if ( 'settings_page_' . CALIDAD_CONNECT_PAGE === $hook ) {
		wp_enqueue_style( 'calidad-connect-admin', plugin_dir_url( CALIDAD_CONNECT_FILE ) . 'assets/admin.css', array(), CALIDAD_CONNECT_VERSION );
	}
}

/**
 * The page address.
 *
 * @param array $args Extra query arguments.
 * @return string
 */
function calidad_connect_page_url( array $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => CALIDAD_CONNECT_PAGE ), $args ), admin_url( 'options-general.php' ) );
}

/**
 * Back to the page with a message.
 *
 * @param string $kind ok | warn | error.
 * @param string $text The message.
 */
function calidad_connect_back( $kind, $text ) {
	set_transient( 'calidad_connect_notice_' . get_current_user_id(), array( $kind, $text ), 60 );
	wp_safe_redirect( calidad_connect_page_url() );
	exit;
}

/** The page. */
function calidad_connect_render() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notice = get_transient( 'calidad_connect_notice_' . get_current_user_id() );
	delete_transient( 'calidad_connect_notice_' . get_current_user_id() );
	$mark = plugin_dir_url( CALIDAD_CONNECT_FILE ) . 'assets/calidad-mark.svg';
	?>
	<div class="wrap cc-wrap">
		<div class="cc-head">
			<img src="<?php echo esc_url( $mark ); ?>" alt="" width="40" height="40">
			<div><h1><?php esc_html_e( 'Calidad Connect', 'calidad-connect' ); ?></h1>
			<p class="cc-sub"><?php esc_html_e( 'Calidad improves the SEO and content of your site, only in the areas you approve. Every change is listed here and can be undone.', 'calidad-connect' ); ?></p></div>
		</div>
		<?php if ( is_array( $notice ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( 'ok' === $notice[0] ? 'success' : ( 'warn' === $notice[0] ? 'warning' : 'error' ) ); ?>"><p><?php echo esc_html( $notice[1] ); ?></p></div>
		<?php endif; ?>
		<?php
		if ( calidad_connect_is_connected() ) {
			calidad_connect_render_connected();
		} else {
			calidad_connect_render_connect();
		}
		?>
	</div>
	<?php
}

/**
 * The list of areas as checkboxes.
 *
 * @param string[] $checked The ticked areas.
 */
function calidad_connect_scope_boxes( array $checked ) {
	echo '<ul class="cc-scopes">';
	foreach ( calidad_connect_scopes() as $k => $s ) {
		printf(
			'<li><label><input type="checkbox" name="scopes[]" value="%1$s" %2$s> %3$s</label></li>',
			esc_attr( $k ),
			checked( in_array( $k, $checked, true ), true, false ),
			esc_html( $s[0] )
		);
	}
	echo '</ul>';
}

/** Not connected: the code, what Calidad may do, what is sent, the button. */
function calidad_connect_render_connect() {
	?>
	<section class="cc-card">
		<h2><?php esc_html_e( 'Connect to Calidad', 'calidad-connect' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="calidad_connect_connect">
			<?php wp_nonce_field( 'calidad_connect_connect' ); ?>
			<p><label for="cc-code"><?php esc_html_e( 'The code you got from Calidad (12 letters and digits):', 'calidad-connect' ); ?></label><br>
			<input type="text" id="cc-code" name="code" class="regular-text cc-code" autocomplete="off" spellcheck="false" placeholder="ABCD-EFGH-JKLM" required></p>
			<h3><?php esc_html_e( 'What Calidad may do on this site', 'calidad-connect' ); ?></h3>
			<?php calidad_connect_scope_boxes( array_keys( calidad_connect_scopes() ) ); ?>
			<p class="cc-small"><?php esc_html_e( 'Calidad can never create or change users, install or change plugins or themes, edit files or code, or change settings other than this plugin\'s own. You can change the ticks or disconnect at any time.', 'calidad-connect' ); ?></p>
			<h3><?php esc_html_e( 'What happens when you click', 'calidad-connect' ); ?></h3>
			<ul class="cc-list">
				<li><?php esc_html_e( 'The plugin makes a new secret key for this site and sends it once to Calidad over HTTPS, together with the code, the site address, the ticked areas, the WordPress and plugin versions and the name of your SEO plugin.', 'calidad-connect' ); ?></li>
				<li><?php esc_html_e( 'From then on, Calidad signs every request with that key. The plugin refuses anything that is not signed, is too old, was already used, or is outside the ticked areas.', 'calidad-connect' ); ?></li>
				<li><?php esc_html_e( 'You are listed as the approving administrator: new blog posts get you as author, and if you lose your administrator rights, Calidad stops.', 'calidad-connect' ); ?></li>
				<li><?php esc_html_e( 'No user account and no password is created or sent.', 'calidad-connect' ); ?></li>
			</ul>
			<?php submit_button( __( 'Connect to Calidad', 'calidad-connect' ) ); ?>
		</form>
	</section>
	<?php
}

/** Connected: status, areas, disconnect, the log. */
function calidad_connect_render_connected() {
	$s        = calidad_connect_state();
	$approver = get_userdata( (int) ( $s['approver'] ?? 0 ) );
	?>
	<section class="cc-card">
		<h2><?php esc_html_e( 'Connected', 'calidad-connect' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: company name at Calidad, 2: date, 3: administrator's display name */
				esc_html__( 'Connected to Calidad for %1$s since %2$s, approved by %3$s.', 'calidad-connect' ),
				esc_html( '' !== (string) ( $s['company'] ?? '' ) ? (string) $s['company'] : home_url() ),
				esc_html( wp_date( get_option( 'date_format' ), (int) ( $s['connected_at'] ?? time() ) ) ),
				esc_html( $approver ? $approver->display_name : __( '(user removed - Calidad is stopped)', 'calidad-connect' ) )
			);
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="calidad_connect_scopes">
			<?php wp_nonce_field( 'calidad_connect_scopes' ); ?>
			<h3><?php esc_html_e( 'What Calidad may do', 'calidad-connect' ); ?></h3>
			<?php calidad_connect_scope_boxes( (array) ( $s['scopes'] ?? array() ) ); ?>
			<?php submit_button( __( 'Save', 'calidad-connect' ), 'secondary', 'submit', false ); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cc-disconnect">
			<input type="hidden" name="action" value="calidad_connect_disconnect">
			<?php wp_nonce_field( 'calidad_connect_disconnect' ); ?>
			<label><input type="checkbox" name="sure" value="1" required> <?php esc_html_e( 'Yes, stop Calidad now (the key is deleted at once; the changes already made stay, and can still be undone below).', 'calidad-connect' ); ?></label>
			<?php submit_button( __( 'Disconnect', 'calidad-connect' ), 'delete', 'submit', false ); ?>
		</form>
	</section>
	<?php
	calidad_connect_render_log();
}

/** The activity log, 20 per page, each with Undo while it can be undone. */
function calidad_connect_render_log() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page number in a read-only list.
	$page  = isset( $_GET['cc_page'] ) ? max( 1, absint( wp_unslash( $_GET['cc_page'] ) ) ) : 1;
	$log   = calidad_connect_changes( $page, 20 );
	$pages = (int) ceil( $log['total'] / 20 );
	?>
	<section class="cc-card">
		<h2><?php esc_html_e( 'Activity', 'calidad-connect' ); ?></h2>
		<?php if ( ! $log['items'] ) : ?>
			<p><?php esc_html_e( 'No changes yet. Everything Calidad changes on the site shows up here.', 'calidad-connect' ); ?></p>
		<?php else : ?>
			<table class="widefat striped cc-log">
				<thead><tr><th><?php esc_html_e( 'When', 'calidad-connect' ); ?></th><th><?php esc_html_e( 'Change', 'calidad-connect' ); ?></th><th><?php esc_html_e( 'Status', 'calidad-connect' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $log['items'] as $c ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' H:i', strtotime( $c['created_at'] . ' UTC' ) ) ); ?></td>
						<td>
							<?php echo esc_html( $c['summary'] ); ?>
							<?php if ( (int) $c['object_id'] > 0 && 'attachment' !== $c['object_type'] && get_edit_post_link( (int) $c['object_id'] ) ) : ?>
								&middot; <a href="<?php echo esc_url( get_edit_post_link( (int) $c['object_id'] ) ); ?>"><?php esc_html_e( 'Open', 'calidad-connect' ); ?></a>
							<?php endif; ?>
						</td>
						<td><?php echo 'undone' === $c['status'] ? esc_html__( 'Undone', 'calidad-connect' ) : esc_html__( 'Done', 'calidad-connect' ); ?></td>
						<td>
							<?php if ( 'done' === $c['status'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="calidad_connect_undo">
									<input type="hidden" name="change" value="<?php echo esc_attr( (string) $c['id'] ); ?>">
									<?php wp_nonce_field( 'calidad_connect_undo' ); ?>
									<button type="submit" class="button button-small"><?php esc_html_e( 'Undo', 'calidad-connect' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $pages > 1 ) : ?>
				<p class="cc-pages">
				<?php for ( $i = 1; $i <= $pages; $i++ ) : ?>
					<?php if ( $i === $page ) : ?>
						<strong><?php echo esc_html( (string) $i ); ?></strong>
					<?php else : ?>
						<a href="<?php echo esc_url( calidad_connect_page_url( array( 'cc_page' => $i ) ) ); ?>"><?php echo esc_html( (string) $i ); ?></a>
					<?php endif; ?>
				<?php endfor; ?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
	</section>
	<?php
}

/** The connect form. */
function calidad_connect_handle_connect() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'calidad-connect' ), 403 );
	}
	check_admin_referer( 'calidad_connect_connect' );
	$code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
	$scopes = isset( $_POST['scopes'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['scopes'] ) ) : array();
	$r      = calidad_connect_connect( $code, $scopes );
	if ( is_wp_error( $r ) ) {
		calidad_connect_back( 'error', $r->get_error_message() );
	}
	calidad_connect_back( 'ok', __( 'Connected. Calidad can now work in the areas you ticked.', 'calidad-connect' ) );
}

/** The areas form. */
function calidad_connect_handle_scopes() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'calidad-connect' ), 403 );
	}
	check_admin_referer( 'calidad_connect_scopes' );
	$scopes = isset( $_POST['scopes'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['scopes'] ) ) : array();
	$r      = calidad_connect_set_scopes( $scopes );
	if ( is_wp_error( $r ) ) {
		calidad_connect_back( 'error', $r->get_error_message() );
	}
	calidad_connect_back( 'ok', __( 'Saved.', 'calidad-connect' ) );
}

/** The disconnect form. */
function calidad_connect_handle_disconnect() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'calidad-connect' ), 403 );
	}
	check_admin_referer( 'calidad_connect_disconnect' );
	if ( empty( $_POST['sure'] ) ) {
		calidad_connect_back( 'warn', __( 'Tick the box to confirm.', 'calidad-connect' ) );
	}
	calidad_connect_disconnect( true );
	calidad_connect_back( 'ok', __( 'Disconnected. Calidad can no longer change anything on this site.', 'calidad-connect' ) );
}

/** Undo from the log. */
function calidad_connect_handle_undo() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'calidad-connect' ), 403 );
	}
	check_admin_referer( 'calidad_connect_undo' );
	$id = isset( $_POST['change'] ) ? absint( wp_unslash( $_POST['change'] ) ) : 0;
	if ( ! calidad_connect_lock() ) {
		calidad_connect_back( 'error', __( 'Another change is being made. Try again in a moment.', 'calidad-connect' ) );
	}
	try {
		$r = calidad_connect_undo( $id );
	} finally {
		calidad_connect_unlock();
	}
	if ( is_wp_error( $r ) ) {
		calidad_connect_back( 'error', $r->get_error_message() );
	}
	calidad_connect_back( 'ok', __( 'Undone.', 'calidad-connect' ) );
}

/** Hides the welcome notice. */
function calidad_connect_handle_dismiss() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'calidad-connect' ), 403 );
	}
	check_admin_referer( 'calidad_connect_dismiss' );
	delete_option( 'calidad_connect_welcome' );
	wp_safe_redirect( admin_url( 'plugins.php' ) );
	exit;
}

/** One notice on the Plugins screen after activation, while not connected. */
function calidad_connect_welcome_notice() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) || ! get_option( 'calidad_connect_welcome' ) || calidad_connect_is_connected() ) {
		return;
	}
	$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=calidad_connect_dismiss' ), 'calidad_connect_dismiss' );
	printf(
		'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a> &middot; <a href="%4$s">%5$s</a></p></div>',
		esc_html__( 'Calidad Connect is active. Connect it with the code you got from Calidad.', 'calidad-connect' ),
		esc_url( calidad_connect_page_url() ),
		esc_html__( 'Connect now', 'calidad-connect' ),
		esc_url( $dismiss ),
		esc_html__( 'Hide', 'calidad-connect' )
	);
}

/**
 * The Settings link on the Plugins screen.
 *
 * @param string[] $links The links.
 * @return string[]
 */
function calidad_connect_action_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( calidad_connect_page_url() ) . '">' . esc_html__( 'Settings', 'calidad-connect' ) . '</a>' );
	return $links;
}

/** The suggested text for the site's privacy policy. */
function calidad_connect_privacy_text() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	wp_add_privacy_policy_content(
		'Calidad Connect',
		wp_kses_post(
			'<p>' . __( 'This site uses Calidad, a marketing agency, to improve its content and SEO. When an administrator connects the site, the site address, the plugin\'s secret key and technical versions are sent to Calidad. Calidad then reads the site\'s public content (pages, posts, products, images) to suggest and make changes. No information about visitors or customers is sent to Calidad.', 'calidad-connect' ) . '</p>'
		)
	);
}

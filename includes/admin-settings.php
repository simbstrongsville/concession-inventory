<?php
/** wp-admin: "Inventory" menu (opens the page) and its Settings screen. */

defined( 'ABSPATH' ) || exit;

add_action(
	'admin_menu',
	function () {
		add_menu_page( __( 'Inventory', 'concession-inventory' ), __( 'Inventory', 'concession-inventory' ), CINV_CAP, 'cinv', '__return_null', 'dashicons-clipboard', 27 );
		add_submenu_page( 'cinv', __( 'Inventory', 'concession-inventory' ), __( 'Open inventory', 'concession-inventory' ), CINV_CAP, 'cinv', '__return_null' );
		add_submenu_page( 'cinv', __( 'Inventory items', 'concession-inventory' ), __( 'Items', 'concession-inventory' ), CINV_CAP, 'cinv-items', 'cinv_items_page' );
		add_submenu_page( 'cinv', __( 'Inventory settings', 'concession-inventory' ), __( 'Settings', 'concession-inventory' ), CINV_CAP, 'cinv-settings', 'cinv_settings_page' );
	}
);

add_action(
	'admin_init',
	function () {
		if ( isset( $_GET['page'] ) && 'cinv' === $_GET['page'] && current_user_can( CINV_CAP ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( cinv_page_url() );
			exit;
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( CINV_FILE ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=cinv-settings' ) ) . '">' . esc_html__( 'Settings', 'concession-inventory' ) . '</a>' );
		return $links;
	}
);

add_action(
	'admin_post_cinv_settings',
	function () {
		if ( ! current_user_can( CINV_CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'concession-inventory' ) );
		}
		check_admin_referer( 'cinv_settings' );
		$s     = cinv_settings();
		$token = isset( $_POST['access_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['access_token'] ) ) ) : '';
		if ( '' !== $token ) {
			$s['access_token'] = $token;
		} elseif ( ! empty( $_POST['forget_token'] ) ) {
			$s['access_token'] = '';
		}
		if ( isset( $_POST['has_locations'] ) ) { // Not shown (and not changed) when Square can't be reached.
			$s['location_ids'] = isset( $_POST['location_ids'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['location_ids'] ) ) : array();
		}
		$s['send_low'] = empty( $_POST['send_low'] ) ? 0 : 1;
		$s['email_to'] = isset( $_POST['email_to'] ) ? sanitize_email( wp_unslash( $_POST['email_to'] ) ) : '';
		update_option( 'cinv_settings', $s, false );
		delete_transient( 'cinv_locations' );
		delete_transient( 'cinv_products' );
		if ( '' !== cinv_square_auth()['token'] ) {
			cinv_sync_sales();
		}
		wp_safe_redirect( admin_url( 'admin.php?page=cinv-settings&saved=1' ) );
		exit;
	}
);

function cinv_settings_page() {
	$s         = cinv_settings();
	$auth      = cinv_square_auth();
	$locations = $auth['token'] ? cinv_square_locations() : null;
	$used      = is_array( $locations ) ? cinv_location_ids() : array();
	$used      = is_wp_error( $used ) ? array() : $used;
	$sync      = get_option( 'cinv_sync', array() );
	$sources   = array(
		'constant'   => __( 'Connected with the token in wp-config.php.', 'concession-inventory' ),
		'own'        => __( 'Connected with the token saved here.', 'concession-inventory' ),
		'menu-board' => __( 'Connected through the Concession Menu Board plugin. Nothing to set up.', 'concession-inventory' ),
		''           => __( 'Not connected. Counts and deliveries work, but sales will not lower the expected amounts.', 'concession-inventory' ),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Inventory settings', 'concession-inventory' ); ?></h1>
		<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'concession-inventory' ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! empty( $sync['error'] ) && $auth['token'] ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $sync['error'] ); ?></p></div>
		<?php endif; ?>
		<p><a class="button button-primary" href="<?php echo esc_url( cinv_page_url() ); ?>"><?php esc_html_e( 'Open inventory', 'concession-inventory' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cinv_settings">
			<?php wp_nonce_field( 'cinv_settings' ); ?>
			<h2><?php esc_html_e( 'Square', 'concession-inventory' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection', 'concession-inventory' ); ?></th>
					<td>
						<p><?php echo esc_html( $sources[ $auth['source'] ] ); ?></p>
						<?php if ( ! empty( $sync['at'] ) ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date and time */ __( 'Sales last read %s. Square is only read, never changed.', 'concession-inventory' ), wp_date( 'M j, g:i A', $sync['at'] ) ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( 'constant' !== $auth['source'] ) : ?>
				<tr>
					<th scope="row"><label for="cinv-token"><?php esc_html_e( 'Access token', 'concession-inventory' ); ?></label></th>
					<td>
						<input type="password" id="cinv-token" name="access_token" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['access_token'] ? esc_attr__( 'Saved. Leave empty to keep it.', 'concession-inventory' ) : ''; ?>">
						<?php if ( $s['access_token'] ) : ?>
							<p><label><input type="checkbox" name="forget_token" value="1"> <?php esc_html_e( 'Remove the saved token', 'concession-inventory' ); ?></label></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'Only needed if this site does not run the Concession Menu Board plugin, or to use a different Square account.', 'concession-inventory' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<?php endif; ?>
				<?php if ( is_array( $locations ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Count sales from', 'concession-inventory' ); ?></th>
					<td><fieldset>
						<input type="hidden" name="has_locations" value="1">
						<?php foreach ( $locations as $l ) : ?>
							<label><input type="checkbox" name="location_ids[]" value="<?php echo esc_attr( $l['id'] ); ?>" <?php checked( in_array( $l['id'], $used, true ) ); ?>> <?php echo esc_html( $l['name'] ); ?></label><br>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Tick every location that sells from this stock.', 'concession-inventory' ); ?></p>
					</fieldset></td>
				</tr>
				<?php endif; ?>
			</table>
			<h2><?php esc_html_e( 'Low-stock email', 'concession-inventory' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'After each count', 'concession-inventory' ); ?></th>
					<td><label><input type="checkbox" name="send_low" value="1" <?php checked( $s['send_low'] ); ?>> <?php esc_html_e( 'Send an email with the low items. Unticked, no emails go out; the Reorder page still lists them.', 'concession-inventory' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="cinv-email"><?php esc_html_e( 'Send to', 'concession-inventory' ); ?></label></th>
					<td>
						<input type="email" id="cinv-email" name="email_to" class="regular-text" value="<?php echo esc_attr( $s['email_to'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Empty = the site administrator address shown in grey.', 'concession-inventory' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

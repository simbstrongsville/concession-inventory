<?php
/**
 * The inventory page: https://your-site/concession-inventory/
 * (without pretty links: https://your-site/?cinv=1)
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	function () {
		add_rewrite_rule( '^concession-inventory/?$', 'index.php?cinv=1', 'top' );
	}
);
add_filter(
	'query_vars',
	function ( $vars ) {
		$vars[] = 'cinv';
		return $vars;
	}
);
add_filter(
	'redirect_canonical',
	function ( $redirect ) {
		return get_query_var( 'cinv' ) ? false : $redirect;
	}
);

function cinv_page_url() {
	return get_option( 'permalink_structure' ) ? home_url( '/concession-inventory/' ) : add_query_arg( 'cinv', '1', home_url( '/' ) );
}

add_action(
	'template_redirect',
	function () {
		if ( ! get_query_var( 'cinv' ) ) {
			return;
		}
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( cinv_page_url() ) );
			exit;
		}
		if ( ! current_user_can( CINV_CAP_USE ) ) {
			wp_die( esc_html__( 'Your account can\'t open the inventory. Ask an administrator to give you the Concessions Lead role.', 'concession-inventory' ), '', array( 'response' => 403 ) );
		}
		cinv_output_page();
		exit;
	},
	4
);

// "Inventory" in the menu board's ☰ menu, last, for people who can open it.
add_filter(
	'cmb_nav_links',
	function ( $links ) {
		if ( current_user_can( CINV_CAP_USE ) ) {
			$links[] = array(
				'id'    => 'cinv',
				'label' => __( 'Inventory', 'concession-inventory' ),
				'url'   => cinv_page_url(),
			);
		}
		return $links;
	},
	20
);

function cinv_output_page() {
	header( 'Content-Type: text/html; charset=utf-8' );
	$ver  = '?ver=' . rawurlencode( CINV_VERSION );
	$boot = array(
		'api'      => rest_url( 'cinv/v1' ),
		'nonce'    => wp_create_nonce( 'wp_rest' ),
		// Links into wp-admin, only for those who can open them.
		'items'    => current_user_can( CINV_CAP ) ? admin_url( 'admin.php?page=cinv-items' ) : '',
		'settings' => current_user_can( CINV_CAP ) ? admin_url( 'admin.php?page=cinv-settings' ) : '',
	);
	?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#10261a">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Inventory">
<title><?php esc_html_e( 'Concession inventory', 'concession-inventory' ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( CINV_URL . 'assets/app.css' . $ver ); ?>">
<?php
// The menu board's ☰ menu. Before 0.12.0 it could only open from the right.
if ( function_exists( 'cmb_nav_button' ) ) {
	cmb_nav_assets( 'cinv' );
}
?>
</head>
<body>
<div id="app"><p class="empty"><?php esc_html_e( 'Loading…', 'concession-inventory' ); ?></p></div>
<div id="sheet"></div>
<div id="toast" role="status"></div>
<script>window.CINV = <?php echo wp_json_encode( $boot ); ?>;</script>
<script src="<?php echo esc_url( CINV_URL . 'assets/app.js' . $ver ); ?>"></script>
</body>
</html>
	<?php
}

<?php
/**
 * Plugin Name:       Concession Inventory
 * Description:       Simple inventory for the concession stand. Count on a phone after each game, enter deliveries, let Square sales lower the expected amounts, and get a reorder list and low-stock email.
 * Version:           0.4.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/simbstrongsville/concession-inventory
 * Plugin URI:        https://github.com/simbstrongsville/concession-inventory
 * Text Domain:       concession-inventory
 */

defined( 'ABSPATH' ) || exit;

define( 'CINV_VERSION', '0.4.0' );
define( 'CINV_DB_VERSION', '4' ); // Bump whenever a table changes.
define( 'CINV_FILE', __FILE__ );
define( 'CINV_DIR', plugin_dir_path( __FILE__ ) );
define( 'CINV_URL', plugin_dir_url( __FILE__ ) );
define( 'CINV_CAP', 'cinv_manage' ); // Items and settings in wp-admin. Administrators only.
define( 'CINV_CAP_USE', 'cinv_use' ); // The phone page. Administrators, and the menu board's Concessions Lead role.

require_once CINV_DIR . 'includes/install.php';
require_once CINV_DIR . 'includes/square.php';
require_once CINV_DIR . 'includes/data.php';
require_once CINV_DIR . 'includes/mail.php';
require_once CINV_DIR . 'includes/rest.php';
require_once CINV_DIR . 'includes/page.php';
require_once CINV_DIR . 'includes/updater.php';

if ( is_admin() ) {
	require_once CINV_DIR . 'includes/admin-items.php';
	require_once CINV_DIR . 'includes/admin-settings.php';
}

register_activation_hook( __FILE__, 'cinv_install_tables' );
register_deactivation_hook( __FILE__, 'cinv_deactivate' );

function cinv_deactivate() {
	wp_clear_scheduled_hook( 'cinv_hourly' );
	delete_option( 'cinv_rewrite_version' );
	flush_rewrite_rules();
}

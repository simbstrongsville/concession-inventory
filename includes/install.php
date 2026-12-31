<?php
/**
 * Tables, access, settings defaults and upgrade steps.
 *
 * Upgrade-only work runs off version checks on every load, not activation,
 * because updating a plugin does not re-run activation.
 */

defined( 'ABSPATH' ) || exit;

function cinv_table( $name ) {
	global $wpdb;
	return $wpdb->prefix . 'cinv_' . $name;
}

function cinv_settings() {
	$saved = get_option( 'cinv_settings', array() );
	return wp_parse_args(
		is_array( $saved ) ? $saved : array(),
		array(
			'access_token' => '',      // '' = borrow the menu board plugin's connection, if there is one.
			'location_ids' => array(), // Empty = the menu board's locations, else every active one.
			'send_low'     => 0,       // Low-stock email after a count. Off since 0.4.2; the old key, low_email, was on and is ignored.
			'email_to'     => '',      // '' = the site's admin email.
		)
	);
}

/** Current time as a unix timestamp. Filterable so tests can time-travel. */
function cinv_now() {
	return (int) apply_filters( 'cinv_now', time() );
}

/** All stored times are UTC 'Y-m-d H:i:s'. */
function cinv_utc( $ts ) {
	return gmdate( 'Y-m-d H:i:s', $ts );
}

/** Stored UTC time -> ISO for the phone page, which shows it in local time. */
function cinv_iso( $utc ) {
	return $utc ? str_replace( ' ', 'T', $utc ) . 'Z' : null;
}

function cinv_install_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();

	// low_level is in single units; NULL = never listed as low. sort = place in
	// its section, 0 while nobody has dragged that section (then it's A to Z).
	dbDelta(
		'CREATE TABLE ' . cinv_table( 'items' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT '',
  category varchar(100) NOT NULL DEFAULT '',
  unit varchar(40) NOT NULL DEFAULT '',
  case_size int(11) NOT NULL DEFAULT 0,
  low_level decimal(12,2) NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  sort int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id)
) $charset;"
	);

	// What a Square sale uses up. One item can have many products and one
	// product can use many items (nachos: a tray and a bag of chips).
	dbDelta(
		'CREATE TABLE ' . cinv_table( 'links' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_id varchar(64) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  per_sale decimal(10,2) NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY item_id (item_id),
  KEY variation_id (variation_id)
) $charset;"
	);

	// One saved count or delivery.
	dbDelta(
		'CREATE TABLE ' . cinv_table( 'batches' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL DEFAULT '',
  at datetime NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(190) NOT NULL DEFAULT '',
  client_key varchar(64) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY client_key (client_key)
) $charset;"
	);

	// One item in a batch. expected/sold/received are only for counts:
	// expected NULL = first count, sold NULL = not tied to Square.
	dbDelta(
		'CREATE TABLE ' . cinv_table( 'moves' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(10) NOT NULL DEFAULT '',
  at datetime NULL,
  qty decimal(12,2) NOT NULL DEFAULT 0,
  expected decimal(12,2) NULL,
  sold decimal(12,2) NULL,
  received decimal(12,2) NULL,
  PRIMARY KEY  (id),
  KEY batch_id (batch_id),
  KEY item_kind (item_id,kind)
) $charset;"
	);

	// Lines sold in Square (returns are negative). line_key stops doubles.
	dbDelta(
		'CREATE TABLE ' . cinv_table( 'sales' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  line_key varchar(150) NOT NULL DEFAULT '',
  variation_id varchar(64) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  qty decimal(12,3) NOT NULL DEFAULT 0,
  closed_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY line_key (line_key),
  KEY variation_closed (variation_id,closed_at),
  KEY closed_at (closed_at)
) $charset;"
	);

	// 0.3.1 (tables version 3) wrote "each" into every empty "Counted by"; 0.3.2 undoes it.
	if ( '3' === (string) get_option( 'cinv_db_version' ) ) {
		$wpdb->query( 'UPDATE ' . cinv_table( 'items' ) . " SET unit = '' WHERE unit = 'each'" ); // phpcs:ignore WordPress.DB
	}

	update_option( 'cinv_db_version', CINV_DB_VERSION );
}

add_action(
	'init',
	function () {
		if ( get_option( 'cinv_db_version' ) !== CINV_DB_VERSION ) {
			cinv_install_tables();
		}
		if ( ! wp_next_scheduled( 'cinv_hourly' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'cinv_hourly' );
		}
	},
	1
);

// After every plugin has added its rules.
add_action(
	'init',
	function () {
		if ( get_option( 'cinv_rewrite_version' ) !== CINV_VERSION ) {
			flush_rewrite_rules();
			update_option( 'cinv_rewrite_version', CINV_VERSION );
		}
	},
	99
);

// Administrators get everything. The menu board plugin's Concessions Lead role
// (the concessions head and assistant) carries CINV_CAP_USE itself.
add_filter(
	'user_has_cap',
	function ( $allcaps ) {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ CINV_CAP ]     = true;
			$allcaps[ CINV_CAP_USE ] = true;
		}
		return $allcaps;
	}
);

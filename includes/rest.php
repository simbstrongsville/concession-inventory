<?php
/**
 * /wp-json/cinv/v1/*: everything the inventory page uses. Every route needs
 * the cinv_manage capability (logged-in cookie + nonce).
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'rest_api_init',
	function () {
		$routes = array(
			array( 'GET', '/state', 'cinv_rest_state' ),
			array( 'POST', '/items', 'cinv_rest_save_item' ),
			array( 'POST', '/items/bulk', 'cinv_rest_bulk_items' ),
			array( 'GET', '/items/removed', 'cinv_rest_removed_items' ),
			array( 'POST', '/items/(?P<id>\d+)', 'cinv_rest_save_item' ),
			array( 'POST', '/items/(?P<id>\d+)/active', 'cinv_rest_item_active' ),
			array( 'POST', '/(?P<kind>count|receive)', 'cinv_rest_save_batch' ),
			array( 'POST', '/sections', 'cinv_rest_sections' ),
			array( 'GET', '/history', 'cinv_rest_history' ),
			array( 'GET', '/history/(?P<id>\d+)', 'cinv_rest_batch' ),
			array( 'DELETE', '/history/(?P<id>\d+)', 'cinv_rest_delete_batch' ),
			array( 'GET', '/products', 'cinv_rest_products' ),
		);
		foreach ( $routes as $r ) {
			register_rest_route(
				'cinv/v1',
				$r[1],
				array(
					'methods'             => $r[0],
					'callback'            => $r[2],
					'permission_callback' => function () {
						return current_user_can( CINV_CAP );
					},
				)
			);
		}
	}
);

function cinv_rest_ok( $data ) {
	$res = new WP_REST_Response( $data );
	$res->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
	return $res;
}

/** @param bool $sync Ask Square for new sales first (at most once a minute). */
function cinv_state( $sync = false ) {
	$auth = cinv_square_auth();
	if ( $sync && '' !== $auth['token'] ) {
		cinv_sync_sales( 60 );
	}
	$log = get_option( 'cinv_sync', array() );
	return array(
		'items'  => cinv_items(),
		'untied' => cinv_untied_sales(),
		'square' => array(
			'connected' => '' !== $auth['token'],
			'synced_at' => empty( $log['at'] ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', $log['at'] ),
			'error'     => isset( $log['error'] ) ? $log['error'] : '',
		),
	);
}

function cinv_rest_state() {
	return cinv_rest_ok( cinv_state( true ) );
}

function cinv_rest_save_item( WP_REST_Request $req ) {
	$in = (array) $req->get_json_params();
	$new = ! $req['id'];
	$id  = cinv_save_item( (int) $req['id'], $in );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	if ( $new && isset( $in['on_hand'] ) && is_numeric( $in['on_hand'] ) ) {
		cinv_save_batch( 'count', array( array( 'item_id' => $id, 'qty' => $in['on_hand'] ) ), __( 'Starting amount', 'concession-inventory' ) );
	}
	return cinv_rest_ok( cinv_state() );
}

function cinv_rest_bulk_items( WP_REST_Request $req ) {
	$in = (array) $req->get_json_params();
	foreach ( isset( $in['items'] ) && is_array( $in['items'] ) ? array_slice( $in['items'], 0, 300 ) : array() as $item ) {
		$id = cinv_save_item( 0, (array) $item );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
	}
	return cinv_rest_ok( cinv_state() );
}

function cinv_rest_sections( WP_REST_Request $req ) {
	$in = (array) $req->get_json_params();
	cinv_save_section_order( isset( $in['order'] ) && is_array( $in['order'] ) ? $in['order'] : array() );
	return cinv_rest_ok( cinv_state() );
}

function cinv_rest_removed_items() {
	return cinv_rest_ok( cinv_items( false ) );
}

/** Items are switched off, never deleted, so history keeps their names. */
function cinv_rest_item_active( WP_REST_Request $req ) {
	global $wpdb;
	$in = (array) $req->get_json_params();
	$wpdb->update( cinv_table( 'items' ), array( 'active' => empty( $in['active'] ) ? 0 : 1 ), array( 'id' => (int) $req['id'] ) ); // phpcs:ignore WordPress.DB
	return cinv_rest_ok( cinv_state() );
}

function cinv_rest_save_batch( WP_REST_Request $req ) {
	$in = (array) $req->get_json_params();
	if ( 'count' === $req['kind'] && '' !== cinv_square_auth()['token'] ) {
		cinv_sync_sales(); // So the gap includes sales up to this minute.
	}
	$saved = cinv_save_batch(
		$req['kind'],
		isset( $in['entries'] ) && is_array( $in['entries'] ) ? $in['entries'] : array(),
		isset( $in['note'] ) && is_string( $in['note'] ) ? $in['note'] : '',
		isset( $in['key'] ) && is_string( $in['key'] ) ? $in['key'] : ''
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$state = cinv_state();
	$email = 'count' === $req['kind'] && ! $saved['repeat'] ? cinv_send_low_email( $state['items'] ) : '';
	return cinv_rest_ok(
		$state + array(
			'batch'    => cinv_batch( $saved['id'] ),
			'email'    => $email,
			'email_to' => cinv_email_to(),
		)
	);
}

function cinv_rest_history() {
	return cinv_rest_ok( cinv_history() );
}

function cinv_rest_batch( WP_REST_Request $req ) {
	$b = cinv_batch( (int) $req['id'] );
	return $b ? cinv_rest_ok( $b ) : new WP_Error( 'cinv_missing', __( 'That entry no longer exists.', 'concession-inventory' ), array( 'status' => 404 ) );
}

function cinv_rest_delete_batch( WP_REST_Request $req ) {
	cinv_delete_batch( (int) $req['id'] );
	return cinv_rest_ok( cinv_state() );
}

function cinv_rest_products( WP_REST_Request $req ) {
	$p = cinv_square_products( ! empty( $req['refresh'] ) );
	if ( is_wp_error( $p ) ) {
		$p->add_data( array( 'status' => 502 ) );
		return $p;
	}
	return cinv_rest_ok( $p );
}

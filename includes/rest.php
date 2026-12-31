<?php
/**
 * /wp-json/cinv/v1/*: everything the phone page uses. Items
 * are changed in wp-admin (admin-items.php), not here. Every route needs
 * the cinv_use capability (logged-in cookie + nonce).
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'rest_api_init',
	function () {
		$routes = array(
			array( 'GET', '/state', 'cinv_rest_state' ),
			array( 'POST', '/(?P<kind>count|receive)', 'cinv_rest_save_batch' ),
			array( 'POST', '/email-list', 'cinv_rest_email_list' ),
			array( 'GET', '/history', 'cinv_rest_history' ),
			array( 'GET', '/history/(?P<id>\d+)', 'cinv_rest_batch' ),
			array( 'DELETE', '/history/(?P<id>\d+)', 'cinv_rest_delete_batch' ),
		);
		foreach ( $routes as $r ) {
			register_rest_route(
				'cinv/v1',
				$r[1],
				array(
					'methods'             => $r[0],
					'callback'            => $r[2],
					'permission_callback' => function () {
						return current_user_can( CINV_CAP_USE );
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

/** "Email this list to me": to the address on the login that tapped it, nobody else. */
function cinv_rest_email_list() {
	$to = wp_get_current_user()->user_email;
	if ( ! is_email( $to ) ) {
		return new WP_Error( 'cinv_no_email', __( 'Your login has no email address. Add one to your WordPress profile.', 'concession-inventory' ), array( 'status' => 400 ) );
	}
	$state = cinv_state( true );
	$sent  = cinv_mail_low_list( $state['items'], $to );
	if ( 'failed' === $sent ) {
		return new WP_Error( 'cinv_mail', __( 'The email could not be sent. Try again.', 'concession-inventory' ), array( 'status' => 500 ) );
	}
	return cinv_rest_ok( $state + array( 'email' => $sent, 'email_to' => $to ) );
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

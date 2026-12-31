<?php
/**
 * DEV ONLY must-use plugin: answers Square calls and catches email.
 * Options: cinv_dev_orders (array of Square orders), cinv_dev_fail ('1' =
 * Square is down), cinv_dev_mails (what would have been sent).
 */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false === strpos( $url, 'connect.squareup' ) ) {
		return $pre;
	}
	$reply = function ( $code, $body ) {
		return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => json_encode( $body ), 'headers' => array(), 'cookies' => array() );
	};
	if ( get_option( 'cinv_dev_fail' ) || 'Bearer test-token' !== $args['headers']['Authorization'] ) {
		return $reply( 401, array( 'errors' => array( array( 'detail' => 'This request could not be authorized.' ) ) ) );
	}
	if ( strpos( $url, '/v2/locations' ) ) {
		return $reply( 200, array( 'locations' => array( array( 'id' => 'LOC1', 'name' => 'Stand', 'status' => 'ACTIVE' ), array( 'id' => 'LOC2', 'name' => 'Fundraising', 'status' => 'ACTIVE' ) ) ) );
	}
	if ( strpos( $url, '/v2/orders/search' ) ) {
		$q    = json_decode( $args['body'], true );
		$r    = $q['query']['filter']['date_time_filter']['closed_at'];
		$hits = array_values( array_filter( (array) get_option( 'cinv_dev_orders', array() ), function ( $o ) use ( $q, $r ) {
			$t = strtotime( $o['closed_at'] );
			return in_array( $o['location_id'], $q['location_ids'], true ) && $t >= strtotime( $r['start_at'] ) && $t <= strtotime( $r['end_at'] );
		} ) );
		$from = isset( $q['cursor'] ) ? (int) $q['cursor'] : 0; // Pages of 2, to exercise paging.
		$out  = array( 'orders' => array_slice( $hits, $from, 2 ) );
		if ( count( $hits ) > $from + 2 ) {
			$out['cursor'] = (string) ( $from + 2 );
		}
		return $reply( 200, $out );
	}
	$cats = array( 'CAT1' => 'Drinks', 'CAT2' => 'Candy', 'CAT3' => 'Food' );
	$objs = array();
	foreach ( $cats as $id => $n ) {
		$objs[] = array( 'type' => 'CATEGORY', 'id' => $id, 'category_data' => array( 'name' => $n ) );
	}
	foreach ( array( 'WATER' => array( 'Water', 'CAT1' ), 'COKE' => array( 'Coke : Regular', 'CAT1' ), 'AIR' => array( 'Airheads (3 for $1)', 'CAT2' ), 'TWIX' => array( 'Twix', 'CAT2' ), 'HOTDOG' => array( 'Hotdog', 'CAT3' ), 'VOLDOG' => array( 'Vol - Hotdog', 'CAT3' ), 'NACHO' => array( 'Nachos & Cheese', 'CAT3' ), 'POP' => array( 'Popcorn', 'CAT3' ) ) as $id => $d ) {
		$objs[] = array( 'type' => 'ITEM', 'id' => 'I' . $id, 'present_at_all_locations' => false, 'present_at_location_ids' => array( 'LOC1' ), 'item_data' => array( 'name' => $d[0], 'reporting_category' => array( 'id' => $d[1] ), 'variations' => array( array( 'id' => $id, 'present_at_all_locations' => false, 'present_at_location_ids' => array( 'LOC1' ), 'item_variation_data' => array( 'name' => 'Regular' ) ) ) ) );
	}
	return $reply( 200, array( 'objects' => $objs ) );
}, 10, 3 );

add_filter( 'pre_wp_mail', function ( $null, $atts ) {
	$all   = (array) get_option( 'cinv_dev_mails', array() );
	$all[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] );
	update_option( 'cinv_dev_mails', $all, false );
	return true;
}, 10, 2 );

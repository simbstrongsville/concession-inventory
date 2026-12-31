<?php
/**
 * Square, read-only: the product list (to tie items to) and completed sales.
 *
 * Token: CINV_SQUARE_ACCESS_TOKEN in wp-config.php, else this plugin's
 * setting, else the Concession Menu Board plugin's token when that plugin is
 * active on the same site. Needs ITEMS_READ, MERCHANT_PROFILE_READ and
 * ORDERS_READ. Nothing is ever written to Square.
 */

defined( 'ABSPATH' ) || exit;

define( 'CINV_SQUARE_API_VERSION', '2025-10-16' );
define( 'CINV_SYNC_OVERLAP', 3 * DAY_IN_SECONDS ); // Offline card sales can reach Square days late.

/** @return array { token, source: constant|own|menu-board|'' , base } */
function cinv_square_auth() {
	$own = cinv_settings();
	$out = array(
		'token'  => '',
		'source' => '',
		'base'   => 'https://connect.squareup.com',
	);
	if ( defined( 'CINV_SQUARE_ACCESS_TOKEN' ) && CINV_SQUARE_ACCESS_TOKEN ) {
		$out['token']  = (string) CINV_SQUARE_ACCESS_TOKEN;
		$out['source'] = 'constant';
	} elseif ( '' !== $own['access_token'] ) {
		$out['token']  = $own['access_token'];
		$out['source'] = 'own';
	} elseif ( function_exists( 'cmb_square_token' ) && '' !== cmb_square_token() ) {
		$out['token']  = cmb_square_token();
		$out['source'] = 'menu-board';
		if ( function_exists( 'cmb_square_base_url' ) ) {
			$out['base'] = cmb_square_base_url();
		}
	}
	return $out;
}

/**
 * One Square call. $body null = GET; an array = a POST search, which only reads.
 *
 * @return array|WP_Error
 */
function cinv_square_request( $path, $body = null ) {
	$auth = cinv_square_auth();
	if ( '' === $auth['token'] ) {
		return new WP_Error( 'cinv_no_token', __( 'Square is not connected yet.', 'concession-inventory' ) );
	}
	$args = array(
		'method'  => null === $body ? 'GET' : 'POST',
		'timeout' => 20,
		'headers' => array(
			'Authorization'  => 'Bearer ' . $auth['token'],
			'Square-Version' => CINV_SQUARE_API_VERSION,
			'Accept'         => 'application/json',
			'Content-Type'   => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	$res = wp_remote_request( $auth['base'] . $path, $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
		$detail = isset( $data['errors'][0]['detail'] ) ? $data['errors'][0]['detail'] : 'HTTP ' . $code;
		/* translators: %s: error from Square */
		return new WP_Error( 'cinv_square', sprintf( __( 'Square said: %s', 'concession-inventory' ), $detail ) );
	}
	return $data;
}

/** @return array|WP_Error [ { id, name, active } ], cached 6 hours. */
function cinv_square_locations( $force = false ) {
	$cached = get_transient( 'cinv_locations' );
	if ( ! $force && is_array( $cached ) ) {
		return $cached;
	}
	$data = cinv_square_request( '/v2/locations' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$out = array();
	foreach ( isset( $data['locations'] ) ? $data['locations'] : array() as $l ) {
		$out[] = array(
			'id'     => $l['id'],
			'name'   => isset( $l['name'] ) ? $l['name'] : $l['id'],
			'active' => ! isset( $l['status'] ) || 'INACTIVE' !== $l['status'],
		);
	}
	set_transient( 'cinv_locations', $out, 6 * HOUR_IN_SECONDS );
	return $out;
}

/** Location ids whose sales count: ours, else the menu board's, else all active (Square allows 10). */
function cinv_location_ids() {
	$own = cinv_settings();
	$ids = array_values( array_filter( (array) $own['location_ids'] ) );
	if ( ! $ids && 'menu-board' === cinv_square_auth()['source'] && function_exists( 'cmb_settings' ) ) {
		$cmb = cmb_settings();
		$ids = array_values( array_filter( (array) $cmb['location_ids'] ) );
	}
	if ( ! $ids ) {
		$all = cinv_square_locations();
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		foreach ( $all as $l ) {
			if ( $l['active'] ) {
				$ids[] = $l['id'];
			}
		}
	}
	$ids = array_slice( $ids, 0, 10 );
	return $ids ? $ids : new WP_Error( 'cinv_no_locations', __( 'No Square locations found.', 'concession-inventory' ) );
}

function cinv_present_at( array $obj, array $ids ) {
	$all  = ! empty( $obj['present_at_all_locations'] );
	$list = $all ? ( isset( $obj['absent_at_location_ids'] ) ? $obj['absent_at_location_ids'] : array() )
		: ( isset( $obj['present_at_location_ids'] ) ? $obj['present_at_location_ids'] : array() );
	foreach ( $ids as $id ) {
		if ( in_array( $id, $list, true ) !== $all ) {
			return true;
		}
	}
	return false;
}

function cinv_product_name( $name, $variation ) {
	$variation = trim( (string) $variation );
	return '' === $variation || 0 === strcasecmp( $variation, 'Regular' ) ? trim( $name ) : trim( $name ) . ' (' . $variation . ')';
}

/**
 * Everything sold at our locations, for the "tie to Square" pickers.
 *
 * @return array|WP_Error [ { id, name, category } ], cached 10 minutes.
 */
function cinv_square_products( $force = false ) {
	$cached = get_transient( 'cinv_products' );
	if ( ! $force && is_array( $cached ) ) {
		return $cached;
	}
	$ids = cinv_location_ids();
	if ( is_wp_error( $ids ) ) {
		return $ids;
	}
	$items  = array();
	$cats   = array();
	$cursor = '';
	$pages  = 0;
	do {
		$data = cinv_square_request( '/v2/catalog/list?types=ITEM,CATEGORY' . ( $cursor ? '&cursor=' . rawurlencode( $cursor ) : '' ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		foreach ( isset( $data['objects'] ) ? $data['objects'] : array() as $o ) {
			if ( 'CATEGORY' === $o['type'] ) {
				$cats[ $o['id'] ] = isset( $o['category_data']['name'] ) ? $o['category_data']['name'] : '';
			} elseif ( 'ITEM' === $o['type'] && empty( $o['is_deleted'] ) && empty( $o['item_data']['is_archived'] ) && cinv_present_at( $o, $ids ) ) {
				$items[] = $o['item_data'];
			}
		}
		$cursor = isset( $data['cursor'] ) ? $data['cursor'] : '';
	} while ( $cursor && ++$pages < 100 );

	$out = array();
	foreach ( $items as $d ) {
		$cat = isset( $d['reporting_category']['id'] ) ? $d['reporting_category']['id'] : ( isset( $d['categories'][0]['id'] ) ? $d['categories'][0]['id'] : '' );
		foreach ( isset( $d['variations'] ) ? $d['variations'] : array() as $v ) {
			if ( ! empty( $v['is_deleted'] ) || ! cinv_present_at( $v, $ids ) ) {
				continue;
			}
			$out[] = array(
				'id'       => $v['id'],
				'name'     => cinv_product_name( isset( $d['name'] ) ? $d['name'] : '', isset( $v['item_variation_data']['name'] ) ? $v['item_variation_data']['name'] : '' ),
				'category' => isset( $cats[ $cat ] ) ? $cats[ $cat ] : '',
			);
		}
	}
	usort(
		$out,
		function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		}
	);
	set_transient( 'cinv_products', $out, 10 * MINUTE_IN_SECONDS );
	return $out;
}

/** Square lines in one order: [ line_key, variation_id, name, qty ]. */
function cinv_order_lines( array $order ) {
	$out = array();
	$add = function ( $lines, $sign, $tag ) use ( &$out, $order ) {
		foreach ( $lines as $i => $li ) {
			$qty = isset( $li['quantity'] ) ? (float) $li['quantity'] : 0;
			if ( $qty <= 0 || empty( $li['catalog_object_id'] ) ) {
				continue; // Custom amounts can't be tied to an item.
			}
			$out[] = array(
				'line_key'     => $order['id'] . '|' . $tag . '|' . ( isset( $li['uid'] ) ? $li['uid'] : $i ),
				'variation_id' => $li['catalog_object_id'],
				'name'         => mb_substr( cinv_product_name( isset( $li['name'] ) ? $li['name'] : '', isset( $li['variation_name'] ) ? $li['variation_name'] : '' ), 0, 190 ),
				'qty'          => $sign * $qty,
			);
		}
	};
	$add( isset( $order['line_items'] ) ? $order['line_items'] : array(), 1, 's' );
	foreach ( isset( $order['returns'] ) ? $order['returns'] : array() as $n => $ret ) {
		$add( isset( $ret['return_line_items'] ) ? $ret['return_line_items'] : array(), -1, 'r' . $n );
	}
	return $out;
}

/**
 * Copy new completed sales into our table.
 *
 * Only sales that are not there yet are added, looking back a few days for
 * late arrivals. If the locations changed, everything since the oldest
 * "last count" is fetched again.
 *
 * @param int $max_age Skip when the last good sync is newer than this many seconds.
 * @return true|WP_Error
 */
function cinv_sync_sales( $max_age = 0 ) {
	global $wpdb;
	$now  = cinv_now();
	$sync = wp_parse_args( get_option( 'cinv_sync', array() ), array( 'at' => 0, 'upto' => 0, 'sig' => '', 'rebuild' => 0, 'error' => '' ) );
	$ids  = cinv_location_ids();

	if ( ! is_wp_error( $ids ) ) {
		$sorted = $ids;
		sort( $sorted );
		$sig = md5( cinv_square_auth()['base'] . '|' . implode( ',', $sorted ) );
		if ( $max_age && $sig === $sync['sig'] && '' === $sync['error'] && $now - $sync['at'] < $max_age ) {
			return true;
		}
		if ( $sig !== $sync['sig'] ) {
			$wpdb->query( 'DELETE FROM ' . cinv_table( 'sales' ) ); // phpcs:ignore WordPress.DB
			$oldest = $wpdb->get_var( 'SELECT MIN(t.m) FROM (SELECT MAX(at) AS m FROM ' . cinv_table( 'moves' ) . " WHERE kind = 'count' GROUP BY item_id) t" ); // phpcs:ignore WordPress.DB
			// Nothing counted yet: a month of sales, so the setup page can suggest products.
			$sync['upto']    = $oldest ? max( strtotime( $oldest . ' UTC' ), $now - 365 * DAY_IN_SECONDS ) : $now - 27 * DAY_IN_SECONDS;
			$sync['sig']     = $sig;
			$sync['rebuild'] = 1;
			update_option( 'cinv_sync', $sync, false );
		}
		$res = cinv_fetch_sales( $ids, $sync['upto'] - CINV_SYNC_OVERLAP, $now + 60 );
	} else {
		$res = $ids;
	}

	if ( is_wp_error( $res ) ) {
		$sync['error'] = $res->get_error_message();
		update_option( 'cinv_sync', $sync, false );
		return $res;
	}
	$sync['at']    = $now;
	$sync['upto']  = $res['complete'] ? $now : max( $sync['upto'], $res['last'] );
	$sync['error'] = '';
	$rebuild       = $sync['rebuild'];
	if ( $res['complete'] ) {
		$sync['rebuild'] = 0;
	}
	update_option( 'cinv_sync', $sync, false );

	// Sales that show up after a count was saved belong to that count's gap.
	// Not after a rebuild: it doesn't reach back far enough for older counts.
	if ( ! $rebuild && $res['first_new'] ) {
		cinv_recalc_counts_since( $res['first_new'] );
	}
	return true;
}
add_action( 'cinv_hourly', function () {
	if ( '' !== cinv_square_auth()['token'] ) {
		cinv_sync_sales();
	}
} );

/** @return array|WP_Error { complete, last (unix), first_new ('' or UTC time) } */
function cinv_fetch_sales( array $ids, $from, $to ) {
	global $wpdb;
	$table  = cinv_table( 'sales' );
	$known  = array_flip( $wpdb->get_col( $wpdb->prepare( "SELECT line_key FROM $table WHERE closed_at >= %s", cinv_utc( $from ) ) ) ); // phpcs:ignore WordPress.DB
	$out    = array( 'complete' => true, 'last' => $from, 'first_new' => '' );
	$cursor = '';
	$pages  = 0;
	do {
		$body = array(
			'location_ids' => $ids,
			'limit'        => 500,
			'query'        => array(
				'filter' => array(
					'state_filter'     => array( 'states' => array( 'COMPLETED' ) ),
					'date_time_filter' => array(
						'closed_at' => array(
							'start_at' => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
							'end_at'   => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
						),
					),
				),
				'sort'   => array( 'sort_field' => 'CLOSED_AT', 'sort_order' => 'ASC' ),
			),
		);
		if ( $cursor ) {
			$body['cursor'] = $cursor;
		}
		$data = cinv_square_request( '/v2/orders/search', $body );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		foreach ( isset( $data['orders'] ) ? $data['orders'] : array() as $order ) {
			$ts = isset( $order['closed_at'] ) ? strtotime( $order['closed_at'] ) : 0;
			if ( ! $ts || empty( $order['id'] ) ) {
				continue;
			}
			$out['last'] = max( $out['last'], $ts );
			foreach ( cinv_order_lines( $order ) as $line ) {
				if ( isset( $known[ $line['line_key'] ] ) ) {
					continue;
				}
				$known[ $line['line_key'] ] = 1;
				$at = cinv_utc( $ts );
				// INSERT IGNORE: two phones syncing at once can't double a sale.
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (line_key, variation_id, name, qty, closed_at) VALUES (%s, %s, %s, %f, %s)", $line['line_key'], $line['variation_id'], $line['name'], $line['qty'], $at ) ); // phpcs:ignore WordPress.DB
				if ( '' === $out['first_new'] || $at < $out['first_new'] ) {
					$out['first_new'] = $at;
				}
			}
		}
		$cursor = isset( $data['cursor'] ) ? $data['cursor'] : '';
	} while ( $cursor && ++$pages < 40 );
	$out['complete'] = ! $cursor;
	return $out;
}

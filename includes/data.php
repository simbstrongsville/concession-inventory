<?php
/**
 * Items, counts, deliveries and the "expected" amount.
 *
 * expected = last count + deliveries since - what Square sales used since.
 * Worked out on every read, never stored, except on a saved count, which
 * keeps its expected / sold / received so history doesn't change later.
 * Order between counts and deliveries is by move id; sales go by time.
 */

defined( 'ABSPATH' ) || exit;

function cinv_num( $v ) {
	return null === $v ? null : round( (float) $v, 2 );
}

/**
 * Where an item should stand, now or just before one saved count.
 *
 * @param int         $item_id Item.
 * @param object|null $move    A count row (id, at); null = now.
 * @return array { expected, sold, received, counted_at } expected null = never
 *               counted or received; sold null = not tied to Square.
 */
function cinv_calc( $item_id, $move = null ) {
	global $wpdb;
	$moves  = cinv_table( 'moves' );
	$before = $move ? (int) $move->id : PHP_INT_MAX;
	$to     = $move ? $move->at : '9999-12-31 00:00:00';
	// phpcs:disable WordPress.DB
	$linked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cinv_table( 'links' ) . ' WHERE item_id = %d', $item_id ) );
	$base   = $wpdb->get_row( $wpdb->prepare( "SELECT id, at, qty FROM $moves WHERE item_id = %d AND kind = 'count' AND id < %d ORDER BY id DESC LIMIT 1", $item_id, $before ) );
	$out    = array( 'expected' => null, 'sold' => null, 'received' => 0.0, 'counted_at' => $base ? $base->at : null );
	$start  = $base;
	if ( ! $base ) { // Never counted: start from the first delivery, if any.
		$start = $wpdb->get_row( $wpdb->prepare( "SELECT id, at FROM $moves WHERE item_id = %d AND kind = 'receive' AND id < %d ORDER BY id ASC LIMIT 1", $item_id, $before ) );
		if ( ! $start ) {
			return $out;
		}
	}
	$out['received'] = cinv_num( $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(qty),0) FROM $moves WHERE item_id = %d AND kind = 'receive' AND id >= %d AND id < %d", $item_id, $start->id, $before ) ) );
	if ( $linked ) {
		$out['sold'] = cinv_num(
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT COALESCE(SUM(s.qty * l.per_sale),0) FROM ' . cinv_table( 'links' ) . ' l JOIN ' . cinv_table( 'sales' ) . ' s ON s.variation_id = l.variation_id WHERE l.item_id = %d AND s.closed_at > %s AND s.closed_at <= %s',
					$item_id,
					$start->at,
					$to
				)
			)
		);
	}
	// phpcs:enable
	$out['expected'] = cinv_num( ( $base ? (float) $base->qty : 0 ) + $out['received'] - (float) $out['sold'] );
	return $out;
}

/** Work a saved count's expected / sold / received out again. */
function cinv_recalc_count( $move ) {
	global $wpdb;
	$c = cinv_calc( (int) $move->item_id, $move );
	$wpdb->update( // phpcs:ignore WordPress.DB
		cinv_table( 'moves' ),
		array(
			'expected' => $c['expected'],
			'sold'     => null === $c['expected'] ? null : $c['sold'],
			'received' => $c['received'],
		),
		array( 'id' => $move->id )
	);
}

function cinv_recalc_counts_since( $utc ) {
	global $wpdb;
	foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cinv_table( 'moves' ) . " WHERE kind = 'count' AND at >= %s", $utc ) ) as $m ) { // phpcs:ignore WordPress.DB
		cinv_recalc_count( $m );
	}
}

/** All items with their current numbers, by section then name. */
function cinv_items( $active = true ) {
	global $wpdb;
	// phpcs:disable WordPress.DB
	$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cinv_table( 'items' ) . ' WHERE active = %d', $active ? 1 : 0 ) );
	$links = array();
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . cinv_table( 'links' ) . ' ORDER BY name' ) as $l ) {
		$links[ $l->item_id ][] = array(
			'variation_id' => $l->variation_id,
			'name'         => $l->name,
			'per_sale'     => cinv_num( $l->per_sale ),
		);
	}
	// phpcs:enable
	$out = array();
	foreach ( $rows as $r ) {
		$calc  = $active ? cinv_calc( (int) $r->id ) : array( 'expected' => null, 'sold' => null, 'received' => 0, 'counted_at' => null );
		$low   = cinv_num( $r->low_level );
		$out[] = array(
			'id'         => (int) $r->id,
			'name'       => $r->name,
			'category'   => $r->category,
			'sort'       => (int) $r->sort,
			'unit'       => $r->unit,
			'case_size'  => (int) $r->case_size,
			'low_level'  => $low,
			'links'      => isset( $links[ $r->id ] ) ? $links[ $r->id ] : array(),
			'expected'   => $calc['expected'],
			'sold'       => $calc['sold'],
			'received'   => $calc['received'],
			'counted_at' => cinv_iso( $calc['counted_at'] ),
			'low'        => null !== $low && null !== $calc['expected'] && $calc['expected'] <= $low,
		);
	}
	return cinv_sort( $out );
}

/** Rows with category + name, in Bob's section order. Sections without a place go last, A to Z. */
function cinv_sort( array $rows ) {
	$place = array_flip( array_values( (array) get_option( 'cinv_section_order', array() ) ) );
	usort(
		$rows,
		function ( $a, $b ) use ( $place ) {
			$pa = isset( $place[ $a['category'] ] ) ? $place[ $a['category'] ] : PHP_INT_MAX;
			$pb = isset( $place[ $b['category'] ] ) ? $place[ $b['category'] ] : PHP_INT_MAX;
			return $pa <=> $pb ?: strcasecmp( $a['category'], $b['category'] ) ?: strcmp( $a['category'], $b['category'] ) ?: $a['sort'] <=> $b['sort'] ?: strnatcasecmp( $a['name'], $b['name'] );
		}
	);
	return $rows;
}

/** Save the order of one section's items, by id. */
function cinv_save_item_order( array $ids ) {
	global $wpdb;
	foreach ( array_values( $ids ) as $n => $id ) {
		$wpdb->update( cinv_table( 'items' ), array( 'sort' => $n + 1 ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB
	}
}

/** Save the section order. Sections not in the list (all their items removed) keep a place after it. */
function cinv_save_section_order( array $names ) {
	$clean = array();
	foreach ( array_slice( $names, 0, 200 ) as $n ) {
		if ( is_string( $n ) ) {
			$clean[] = mb_substr( sanitize_text_field( $n ), 0, 100 );
		}
	}
	update_option( 'cinv_section_order', array_values( array_unique( array_merge( $clean, (array) get_option( 'cinv_section_order', array() ) ) ) ), false );
}

/**
 * Add or change an item.
 *
 * @return int|WP_Error Item id.
 */
function cinv_save_item( $id, array $in ) {
	global $wpdb;
	$name = isset( $in['name'] ) && is_string( $in['name'] ) ? mb_substr( sanitize_text_field( $in['name'] ), 0, 190 ) : '';
	if ( '' === $name ) {
		return new WP_Error( 'cinv_name', __( 'Give the item a name.', 'concession-inventory' ), array( 'status' => 400 ) );
	}
	$text = function ( $key, $max ) use ( $in ) {
		return isset( $in[ $key ] ) && is_string( $in[ $key ] ) ? mb_substr( sanitize_text_field( $in[ $key ] ), 0, $max ) : '';
	};
	$low = isset( $in['low_level'] ) && is_numeric( $in['low_level'] ) ? max( 0, round( (float) $in['low_level'], 2 ) ) : null;
	$row = array(
		'name'      => $name,
		'category'  => $text( 'category', 100 ),
		'unit'      => '' === $text( 'unit', 40 ) ? 'each' : $text( 'unit', 40 ),
		'case_size' => isset( $in['case_size'] ) && (int) $in['case_size'] > 1 ? min( 100000, (int) $in['case_size'] ) : 0,
		'low_level' => $low,
	);
	// phpcs:disable WordPress.DB
	// New in a section that has been dragged into an order: last. Else A to Z.
	$top  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sort) FROM ' . cinv_table( 'items' ) . ' WHERE category = %s', $row['category'] ) );
	$last = $top ? $top + 1 : 0;
	if ( $id ) {
		$old = $wpdb->get_row( $wpdb->prepare( 'SELECT category FROM ' . cinv_table( 'items' ) . ' WHERE id = %d', $id ) );
		if ( ! $old ) {
			return new WP_Error( 'cinv_missing', __( 'That item no longer exists.', 'concession-inventory' ), array( 'status' => 404 ) );
		}
		if ( $old->category !== $row['category'] ) {
			$row['sort'] = $last;
		}
		$wpdb->update( cinv_table( 'items' ), $row, array( 'id' => $id ) );
	} else {
		$wpdb->insert( cinv_table( 'items' ), $row + array( 'sort' => $last ) );
		$id = (int) $wpdb->insert_id;
	}
	if ( isset( $in['links'] ) && is_array( $in['links'] ) ) {
		$wpdb->delete( cinv_table( 'links' ), array( 'item_id' => $id ) );
		$seen = array();
		foreach ( $in['links'] as $l ) {
			$vid = isset( $l['variation_id'] ) && is_string( $l['variation_id'] ) ? preg_replace( '/[^A-Za-z0-9_#-]/', '', $l['variation_id'] ) : '';
			$per = isset( $l['per_sale'] ) && is_numeric( $l['per_sale'] ) ? round( (float) $l['per_sale'], 2 ) : 1;
			if ( '' === $vid || isset( $seen[ $vid ] ) || $per <= 0 ) {
				continue;
			}
			$seen[ $vid ] = 1;
			$wpdb->insert(
				cinv_table( 'links' ),
				array(
					'item_id'      => $id,
					'variation_id' => $vid,
					'name'         => isset( $l['name'] ) && is_string( $l['name'] ) ? mb_substr( sanitize_text_field( $l['name'] ), 0, 190 ) : '',
					'per_sale'     => $per,
				)
			);
		}
	}
	// phpcs:enable
	return $id;
}

/**
 * Save a count or a delivery.
 *
 * @param string $kind       'count' or 'receive'.
 * @param array  $entries    [ { item_id, qty } ] in single units.
 * @param string $client_key Same key again (a retry on bad wifi) returns the first save.
 * @return array|WP_Error { id, repeat }
 */
function cinv_save_batch( $kind, array $entries, $note = '', $client_key = '' ) {
	global $wpdb;
	// phpcs:disable WordPress.DB
	$client_key = substr( preg_replace( '/[^A-Za-z0-9-]/', '', (string) $client_key ), 0, 64 );
	if ( '' !== $client_key ) {
		$had = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . cinv_table( 'batches' ) . ' WHERE client_key = %s', $client_key ) );
		if ( $had ) {
			return array( 'id' => $had, 'repeat' => true );
		}
	}
	$active = array_flip( $wpdb->get_col( 'SELECT id FROM ' . cinv_table( 'items' ) . ' WHERE active = 1' ) );
	$clean  = array();
	foreach ( $entries as $e ) {
		if ( ! isset( $e['item_id'], $e['qty'] ) || ! is_numeric( $e['qty'] ) || ! isset( $active[ (int) $e['item_id'] ] ) ) {
			continue;
		}
		$qty = round( (float) $e['qty'], 2 );
		if ( $qty < 0 || $qty > 1000000 || ( 'receive' === $kind && 0.0 === $qty ) ) {
			continue;
		}
		$clean[ (int) $e['item_id'] ] = $qty;
	}
	if ( ! $clean ) {
		return new WP_Error( 'cinv_empty', __( 'Nothing was filled in.', 'concession-inventory' ), array( 'status' => 400 ) );
	}
	$at = cinv_utc( cinv_now() );
	$wpdb->insert(
		cinv_table( 'batches' ),
		array(
			'kind'       => $kind,
			'at'         => $at,
			'user_id'    => get_current_user_id(),
			'note'       => mb_substr( sanitize_text_field( (string) $note ), 0, 190 ),
			'client_key' => $client_key,
		)
	);
	$batch = (int) $wpdb->insert_id;
	foreach ( $clean as $item_id => $qty ) {
		$wpdb->insert(
			cinv_table( 'moves' ),
			array(
				'batch_id' => $batch,
				'item_id'  => $item_id,
				'kind'     => $kind,
				'at'       => $at,
				'qty'      => $qty,
			)
		);
		if ( 'count' === $kind ) {
			cinv_recalc_count( (object) array( 'id' => (int) $wpdb->insert_id, 'item_id' => $item_id, 'at' => $at ) );
		}
	}
	// phpcs:enable
	return array( 'id' => $batch, 'repeat' => false );
}

/** Undo a saved count or delivery; later counts are worked out again. */
function cinv_delete_batch( $id ) {
	global $wpdb;
	$moves = cinv_table( 'moves' );
	// phpcs:disable WordPress.DB
	$gone = $wpdb->get_results( $wpdb->prepare( "SELECT id, item_id FROM $moves WHERE batch_id = %d", $id ) );
	$wpdb->delete( $moves, array( 'batch_id' => $id ) );
	$wpdb->delete( cinv_table( 'batches' ), array( 'id' => $id ) );
	foreach ( $gone as $g ) {
		$next = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $moves WHERE item_id = %d AND kind = 'count' AND id > %d ORDER BY id ASC LIMIT 1", $g->item_id, $g->id ) );
		if ( $next ) {
			cinv_recalc_count( $next );
		}
	}
	// phpcs:enable
}

function cinv_history( $limit = 100 ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT b.*, (SELECT COUNT(*) FROM ' . cinv_table( 'moves' ) . ' m WHERE m.batch_id = b.id) AS items FROM ' . cinv_table( 'batches' ) . ' b ORDER BY b.id DESC LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB
	$out  = array();
	foreach ( $rows as $r ) {
		$out[] = array(
			'id'    => (int) $r->id,
			'kind'  => $r->kind,
			'at'    => cinv_iso( $r->at ),
			'note'  => $r->note,
			'items' => (int) $r->items,
		);
	}
	return $out;
}

/** One count or delivery with its lines, or null. */
function cinv_batch( $id ) {
	global $wpdb;
	// phpcs:disable WordPress.DB
	$b = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cinv_table( 'batches' ) . ' WHERE id = %d', $id ) );
	if ( ! $b ) {
		return null;
	}
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT m.*, i.name, i.category, i.sort, i.unit, i.case_size FROM ' . cinv_table( 'moves' ) . ' m JOIN ' . cinv_table( 'items' ) . ' i ON i.id = m.item_id WHERE m.batch_id = %d', $id ) );
	// phpcs:enable
	$lines = array();
	foreach ( $rows as $r ) {
		$lines[] = array(
			'item_id'   => (int) $r->item_id,
			'name'      => $r->name,
			'category'  => $r->category,
			'sort'      => (int) $r->sort,
			'unit'      => $r->unit,
			'case_size' => (int) $r->case_size,
			'qty'       => cinv_num( $r->qty ),
			'expected'  => cinv_num( $r->expected ),
			'sold'      => cinv_num( $r->sold ),
			'received'  => cinv_num( $r->received ),
		);
	}
	return array( 'id' => (int) $b->id, 'kind' => $b->kind, 'at' => cinv_iso( $b->at ), 'note' => $b->note, 'lines' => cinv_sort( $lines ) );
}

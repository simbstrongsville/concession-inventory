<?php
/**
 * The low-stock email: one after each count, only when something is low
 * and only when it's switched on in Settings (off unless Bob turns it on).
 * wp_mail() only (the site uses WP Mail SMTP); no hard-coded From.
 */

defined( 'ABSPATH' ) || exit;

/** 62 -> "62 (2 cases + 14)", 3 bags, 40. Same rules as fmt() in app.js. */
function cinv_fmt( $qty, $unit, $case_size ) {
	$num    = function ( $n ) {
		return rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' );
	};
	$plural = function ( $n, $word ) {
		if ( 1.0 === (float) $n || '' === $word || preg_match( '/[^s]s$/i', $word ) ) { // "bags" is already plural.
			return $word;
		}
		return $word . ( preg_match( '/(s|x|ch|sh)$/i', $word ) ? 'es' : 's' );
	};
	$qty   = round( (float) $qty, 2 );
	$total = trim( $num( $qty ) . ' ' . $plural( $qty, 'each' === strtolower( $unit ) ? '' : $unit ) );
	if ( $case_size > 1 && $qty >= $case_size ) {
		$cases = floor( $qty / $case_size );
		$rest  = round( $qty - $cases * $case_size, 2 );
		return $total . ' (' . $num( $cases ) . ' ' . $plural( $cases, 'case' ) . ( $rest > 0 ? ' + ' . $num( $rest ) : '' ) . ')';
	}
	return $total;
}

function cinv_email_to() {
	$s = cinv_settings();
	return is_email( $s['email_to'] ) ? $s['email_to'] : get_option( 'admin_email' );
}

/**
 * @param array $items cinv_items().
 * @return string '' = off, 'none' = nothing low, 'sent' or 'failed'.
 */
function cinv_send_low_email( array $items ) {
	$s = cinv_settings();
	if ( ! $s['send_low'] ) {
		return '';
	}
	$low = array_values( array_filter( $items, function ( $i ) {
		return $i['low'];
	} ) );
	if ( ! $low ) {
		return 'none';
	}
	$td   = 'style="padding:8px 12px;border-bottom:1px solid #dfe5e1;text-align:left"';
	$rows = '';
	foreach ( $low as $i ) {
		$rows .= "<tr><td $td><strong>" . esc_html( $i['name'] ) . "</strong></td><td $td>" . esc_html( cinv_fmt( $i['expected'], $i['unit'], $i['case_size'] ) ) . "</td><td $td>" . esc_html( cinv_fmt( $i['low_level'], $i['unit'], $i['case_size'] ) ) . '</td></tr>';
	}
	$html = '<div style="font:16px/1.45 Arial,sans-serif;color:#15201a"><p>These concession items are at or below their low level:</p>'
		. "<table style=\"border-collapse:collapse\"><tr><th $td>Item</th><th $td>On hand</th><th $td>Low level</th></tr>" . $rows . '</table>'
		. '<p><a href="' . esc_url( cinv_page_url() . '#reorder' ) . '">Open the reorder list</a></p></div>';
	/* translators: %d: number of items */
	$subject = sprintf( _n( 'Concession stand: %d item is low', 'Concession stand: %d items are low', count( $low ), 'concession-inventory' ), count( $low ) );
	return wp_mail( cinv_email_to(), $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) ? 'sent' : 'failed';
}

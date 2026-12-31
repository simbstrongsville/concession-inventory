<?php
/** wp eval-file dev-tests/test-flow.php : the numbers. WIPES all inventory data. Needs square-mock.php. */
global $wpdb, $cinv_t, $fails;
$fails  = 0;
$cinv_t = strtotime( '2026-01-10 12:00:00 UTC' );
add_filter( 'cinv_now', function () { global $cinv_t; return $cinv_t; } );
function ok( $label, $got, $want ) {
	global $fails;
	$same = is_numeric( $want ) && is_numeric( $got ) ? abs( $got - $want ) < 0.001 : $got === $want;
	if ( ! $same ) { $fails++; }
	echo ( $same ? 'PASS ' : 'FAIL ' ) . $label . ( $same ? '' : ' got ' . json_encode( $got ) . ' want ' . json_encode( $want ) ) . "\n";
}
function hours( $h ) { global $cinv_t; $cinv_t += (int) ( $h * 3600 ); }
function sell( $id, $lines, $loc = 'LOC1', $at = null, $return = false ) {
	global $cinv_t;
	$li = array();
	foreach ( $lines as $vid => $q ) { $li[] = array( 'uid' => 'u' . $vid, 'catalog_object_id' => $vid, 'name' => ucfirst( strtolower( $vid ) ), 'variation_name' => 'Regular', 'quantity' => (string) $q ); }
	$o   = array( 'id' => $id, 'location_id' => $loc, 'closed_at' => gmdate( 'Y-m-d\TH:i:s.123\Z', $at ? $at : $cinv_t ) );
	$o  += $return ? array( 'returns' => array( array( 'return_line_items' => $li ) ) ) : array( 'line_items' => $li );
	update_option( 'cinv_dev_orders', array_merge( (array) get_option( 'cinv_dev_orders', array() ), array( $o ) ) );
}
function st( $id ) { foreach ( cinv_items() as $i ) { if ( $i['id'] === $id ) { return $i; } } }
function line( $batch, $id ) { foreach ( cinv_batch( $batch )['lines'] as $l ) { if ( $l['item_id'] === $id ) { return $l; } } }
function cnt( $e, $kind = 'count', $key = '' ) { $x = array(); foreach ( $e as $id => $q ) { $x[] = array( 'item_id' => $id, 'qty' => $q ); } return cinv_save_batch( $kind, $x, '', $key )['id']; }

foreach ( array( 'items', 'links', 'batches', 'moves', 'sales' ) as $t ) { $wpdb->query( 'DELETE FROM ' . cinv_table( $t ) ); }
foreach ( array( 'cinv_section_order', 'cinv_sync', 'cinv_dev_orders', 'cinv_dev_fail', 'cinv_dev_mails' ) as $o ) { delete_option( $o ); }
delete_transient( 'cinv_products' ); delete_transient( 'cinv_locations' );
update_option( 'cinv_settings', array( 'access_token' => 'test-token', 'location_ids' => array( 'LOC1' ) ) );

$dog  = cinv_save_item( 0, array( 'name' => 'Hot dogs', 'category' => 'Food', 'case_size' => 48, 'low_level' => 48, 'links' => array( array( 'variation_id' => 'HOTDOG', 'name' => 'Hotdog', 'per_sale' => 1 ), array( 'variation_id' => 'VOLDOG', 'name' => 'Vol - Hotdog', 'per_sale' => 1 ) ) ) );
$air  = cinv_save_item( 0, array( 'name' => 'Airheads', 'links' => array( array( 'variation_id' => 'AIR', 'name' => 'Airheads', 'per_sale' => 3 ) ) ) );
$tray = cinv_save_item( 0, array( 'name' => 'Trays', 'low_level' => 20, 'links' => array( array( 'variation_id' => 'NACHO', 'name' => 'Nachos', 'per_sale' => 1 ), array( 'variation_id' => 'HOTDOG', 'name' => 'Hotdog', 'per_sale' => 1 ) ) ) );
$nap  = cinv_save_item( 0, array( 'name' => 'Napkins', 'unit' => 'pack' ) );
ok( 'never counted = unknown', st( $dog )['expected'], null );
ok( 'unknown is not low', st( $dog )['low'], false );

sell( 'old', array( 'HOTDOG' => 9 ) );
hours( 1 );
cinv_sync_sales();
$c1 = cnt( array( $dog => 110, $air => 100, $tray => 60, $nap => 10 ) );
ok( 'sales before the first count ignored', st( $dog )['expected'], 110 );
hours( 5 );
sell( 'a', array( 'HOTDOG' => 20, 'AIR' => 4 ) );
sell( 'b', array( 'VOLDOG' => 5, 'NACHO' => 10 ) );
sell( 'c', array( 'HOTDOG' => 1 ) );
sell( 'elsewhere', array( 'HOTDOG' => 50 ), 'LOC2' );
sell( 'd', array( 'HOTDOG' => 2 ), 'LOC1', null, true );
hours( 1 );
cinv_sync_sales();
cinv_sync_sales();
ok( 'two products lower one item, return adds back, no doubles', st( $dog )['expected'], 110 - 24 );
ok( '3 per sale', st( $air )['expected'], 88 );
ok( 'one product uses two items', st( $tray )['expected'], 60 - 19 - 10 );
ok( 'not tied stays', st( $nap )['expected'], 10 );
cnt( array( $dog => 48 ), 'receive' );
ok( 'delivery adds', st( $dog )['expected'], 134 );
$c2 = cnt( array( $dog => 126, $nap => 7 ), 'count', 'k1' );
ok( 'gap: expected', line( $c2, $dog )['expected'], 134 );
ok( 'gap: sold', line( $c2, $dog )['sold'], 24 );
ok( 'gap: received', line( $c2, $dog )['received'], 48 );
ok( 'not tied: sold is empty', line( $c2, $nap )['sold'], null );
ok( 'count resets expected', st( $dog )['expected'], 126 );
ok( 'skipped item untouched', st( $air )['expected'], 88 );
ok( 'same key again does not save twice', cnt( array( $dog => 1 ), 'count', 'k1' ), $c2 );

sell( 'late', array( 'HOTDOG' => 3 ), 'LOC1', $cinv_t - 1800 );
hours( 10 );
cinv_sync_sales();
ok( 'late sale fixes that count', line( $c2, $dog )['expected'], 131 );
ok( 'late sale does not lower stock now', st( $dog )['expected'], 126 );

update_option( 'cinv_dev_fail', '1' );
sell( 'e', array( 'HOTDOG' => 80 ) );
hours( 200 );
ok( 'Square down is reported', is_wp_error( cinv_sync_sales() ), true );
ok( 'and kept for the page', get_option( 'cinv_sync' )['error'] !== '', true );
delete_option( 'cinv_dev_fail' );
cinv_sync_sales();
ok( 'catches up after a week down', st( $dog )['expected'], 46 );
ok( 'low', st( $dog )['low'], true );
update_option( 'cinv_settings', array( 'low_email' => 1 ) + get_option( 'cinv_settings' ) ); // Saved by 0.4.1 or older.
ok( 'no email unless switched on', array( cinv_send_low_email( cinv_items() ), get_option( 'cinv_dev_mails' ) ), array( '', false ) );
update_option( 'cinv_settings', array( 'send_low' => 1 ) + get_option( 'cinv_settings' ) );
ok( 'email sent', cinv_send_low_email( cinv_items() ), 'sent' );
$m = get_option( 'cinv_dev_mails' )[0];
ok( 'email lists only low items', strpos( $m['message'], 'Hot dogs' ) && ! strpos( $m['message'], 'Napkins' ), true );
echo '     ' . $m['subject'] . "\n";

update_option( 'cinv_settings', array( 'access_token' => 'test-token', 'location_ids' => array( 'LOC1', 'LOC2' ) ) );
$before = line( $c2, $dog );
cinv_sync_sales();
ok( 'adding a location keeps saved counts', line( $c2, $dog ), $before );
ok( 'adding a location refetches for items counted earlier', st( $tray )['expected'], 60 - 19 - 10 - 50 - 80 - 3 );
ok( 'and not for sales before the last count', st( $dog )['expected'], 46 );

cinv_delete_batch( $c2 );
ok( 'undo a count goes back to the one before', st( $dog )['counted_at'], cinv_batch( $c1 )['at'] );
ok( 'undo keeps the delivery', st( $dog )['received'], 48 );
cinv_delete_batch( $c1 );
ok( 'only a delivery: starts from it', st( $dog )['expected'], 48 - 80 );
ok( 'nothing to save is refused', is_wp_error( cinv_save_batch( 'count', array( array( 'item_id' => $dog, 'qty' => '' ) ) ) ), true );
ok( 'zero is a real count', st( $dog )['expected'] !== 0 && cnt( array( $dog => 0 ) ) > 0 ? st( $dog )['expected'] : 'x', 0 );
ok( 'format cases', cinv_fmt( 110, '', 48 ), '110 (2 cases + 14)' );
ok( 'format one case', cinv_fmt( 48, '', 48 ), '48 (1 case)' );
ok( 'format unit', cinv_fmt( 3, 'box', 0 ), '3 boxes' );
ok( 'format a unit typed as a plural', cinv_fmt( 3, 'bags', 0 ), '3 bags' );
ok( 'format each', cinv_fmt( 3, 'each', 0 ), '3' );
ok( 'sections A to Z at first', array_values( array_unique( array_column( cinv_items(), 'category' ) ) ), array( '', 'Food' ) );
cinv_save_item( 0, array( 'name' => 'Cola', 'category' => 'Drinks' ) );
cinv_save_section_order( array( 'Food', '' ) );
ok( 'moved sections first, new ones last', array_values( array_unique( array_column( cinv_items(), 'category' ) ) ), array( 'Food', '', 'Drinks' ) );
$abc = array();
foreach ( array( 'A', 'B', 'C' ) as $n ) { $abc[ $n ] = cinv_save_item( 0, array( 'name' => $n, 'category' => 'Letters' ) ); }
$names = function ( $c ) { return implode( ',', array_column( array_filter( cinv_items(), function ( $i ) use ( $c ) { return $i['category'] === $c; } ), 'name' ) ); };
ok( 'items A to Z at first', $names( 'Letters' ), 'A,B,C' );
cinv_save_item_order( array( $abc['C'], $abc['A'], $abc['B'] ) );
ok( 'dragged order', $names( 'Letters' ), 'C,A,B' );
cinv_save_item( 0, array( 'name' => 'AA', 'category' => 'Letters' ) );
ok( 'a new item goes last', $names( 'Letters' ), 'C,A,B,AA' );
cinv_save_item( $abc['C'], array( 'name' => 'C2', 'category' => 'Letters' ) );
ok( 'editing keeps the place', $names( 'Letters' ), 'C2,A,B,AA' );
cinv_save_item( $abc['A'], array( 'name' => 'A', 'category' => 'Drinks' ) );
ok( 'moved to a section nobody dragged: A to Z', $names( 'Drinks' ), 'A,Cola' );
ok( 'blank Counted by stays blank', st( $dog )['unit'], '' );
$wpdb->update( cinv_table( 'items' ), array( 'unit' => 'each' ), array( 'id' => $dog ) );
cinv_install_tables();
ok( 'each is left alone when not coming from 0.3.1', st( $dog )['unit'], 'each' );
update_option( 'cinv_db_version', '3' );
cinv_install_tables();
ok( 'coming from 0.3.1 it goes back to blank', st( $dog )['unit'], '' );
ok( 'other units stay', st( $nap )['unit'], 'pack' );
$p = cinv_square_products( true );
ok( 'products', count( $p ), 8 );
ok( 'product category', $p[0], array( 'id' => 'AIR', 'name' => 'Airheads (3 for $1)', 'category' => 'Candy' ) );
echo $fails ? "$fails FAILED\n" : "ALL PASS\n";

<?php
/**
 * wp-admin Inventory > Items: the only place items are added, changed,
 * removed, brought back or put in order. The phone page only counts and receives.
 */

defined( 'ABSPATH' ) || exit;

function cinv_items_url( array $args = array() ) {
	return add_query_arg( array( 'page' => 'cinv-items' ) + $args, admin_url( 'admin.php' ) );
}

/** "Airheads (3 for $1)" uses 3 per sale. */
function cinv_per_sale( $name ) {
	return preg_match( '/\b(\d+)\s+for\s+\$/i', $name, $m ) ? max( 1, (int) $m[1] ) : 1;
}

/** Check access and nonce for a form or link handled here. */
function cinv_items_guard( $action ) {
	if ( ! current_user_can( CINV_CAP ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'concession-inventory' ) );
	}
	check_admin_referer( $action );
}

function cinv_items_redirect( array $args ) {
	wp_safe_redirect( cinv_items_url( array_map( 'rawurlencode', $args ) ) );
	exit;
}

/* ---------- saving ---------- */

add_action(
	'admin_post_cinv_item_save',
	function () {
		cinv_items_guard( 'cinv_item_save' );
		$in   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security -- cinv_save_item() cleans every field.
		$id   = isset( $in['id'] ) ? (int) $in['id'] : 0;
		$size = isset( $in['case_size'] ) ? (int) $in['case_size'] : 0;
		$low  = isset( $in['low_level'] ) && is_numeric( $in['low_level'] ) ? (float) $in['low_level'] : null;
		if ( null !== $low && $size > 1 && isset( $in['low_unit'] ) && 'case' === $in['low_unit'] ) {
			$low *= $size;
		}
		$item = array(
			'name'      => isset( $in['name'] ) ? $in['name'] : '',
			'category'  => isset( $in['category'] ) ? $in['category'] : '',
			'unit'      => isset( $in['unit'] ) ? $in['unit'] : '',
			'case_size' => $size,
			'low_level' => $low,
		);
		if ( isset( $in['has_ties'] ) ) { // Not on the form (and not changed) when Square isn't connected.
			$names = array();
			foreach ( cinv_items() as $i ) {
				foreach ( $i['links'] as $l ) {
					$names[ $l['variation_id'] ] = $l['name'];
				}
			}
			$products = cinv_square_products();
			foreach ( is_wp_error( $products ) ? array() : $products as $p ) {
				$names[ $p['id'] ] = $p['name'];
			}
			$item['links'] = array();
			$per           = isset( $in['tie_per'] ) ? array_values( (array) $in['tie_per'] ) : array();
			foreach ( isset( $in['tie_id'] ) ? array_values( (array) $in['tie_id'] ) : array() as $n => $vid ) {
				if ( is_string( $vid ) && isset( $names[ $vid ] ) ) {
					$item['links'][] = array(
						'variation_id' => $vid,
						'name'         => $names[ $vid ],
						'per_sale'     => isset( $per[ $n ] ) && is_numeric( $per[ $n ] ) ? $per[ $n ] : cinv_per_sale( $names[ $vid ] ),
					);
				}
			}
		}
		$saved = cinv_save_item( $id, $item );
		if ( is_wp_error( $saved ) ) {
			wp_die( esc_html( $saved->get_error_message() ), '', array( 'back_link' => true ) );
		}
		if ( ! $id && isset( $in['on_hand'] ) && is_numeric( $in['on_hand'] ) ) {
			cinv_save_batch( 'count', array( array( 'item_id' => $saved, 'qty' => $in['on_hand'] ) ), __( 'Starting amount', 'concession-inventory' ) );
		}
		$args = array( 'saved' => sanitize_text_field( $item['name'] ) );
		if ( isset( $in['another'] ) ) {
			// Usually the next one goes in the same section.
			$args += array( 'edit' => 'new', 'section' => sanitize_text_field( $item['category'] ) );
		}
		cinv_items_redirect( $args );
	}
);

add_action(
	'admin_post_cinv_item_bulk',
	function () {
		cinv_items_guard( 'cinv_item_bulk' );
		$ids      = isset( $_POST['products'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['products'] ) ) : array();
		$products = cinv_square_products();
		$added    = 0;
		foreach ( is_wp_error( $products ) ? array() : $products as $p ) {
			if ( in_array( $p['id'], $ids, true ) ) {
				cinv_save_item(
					0,
					array(
						'name'     => preg_replace( '/\s*\(\d+\s+for\s+\$[^)]*\)/i', '', $p['name'] ),
						'category' => $p['category'] ? $p['category'] : 'Food',
						'links'    => array( array( 'variation_id' => $p['id'], 'name' => $p['name'], 'per_sale' => cinv_per_sale( $p['name'] ) ) ),
					)
				);
				$added++;
			}
		}
		cinv_items_redirect( array( 'added' => (string) $added ) );
	}
);

/** Remove (active=0) or bring back (active=1). Never deleted, so history keeps the names. */
add_action(
	'admin_post_cinv_item_active',
	function () {
		global $wpdb;
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		cinv_items_guard( 'cinv_item_active_' . $id );
		$active = empty( $_GET['active'] ) ? 0 : 1;
		$wpdb->update( cinv_table( 'items' ), array( 'active' => $active ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		cinv_items_redirect( $active ? array( 'back' => '1' ) : array( 'gone' => (string) $id ) );
	}
);

function cinv_item_active_url( $id, $active ) {
	return wp_nonce_url( admin_url( 'admin-post.php?action=cinv_item_active&id=' . $id . '&active=' . $active ), 'cinv_item_active_' . $id );
}

/** A drop on the Items screen: sections[] (names) or items[] (one section's ids). */
add_action(
	'wp_ajax_cinv_order',
	function () {
		check_ajax_referer( 'cinv_order' );
		if ( ! current_user_can( CINV_CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		if ( isset( $_POST['sections'] ) ) {
			cinv_save_section_order( (array) wp_unslash( $_POST['sections'] ) ); // phpcs:ignore WordPress.Security -- Cleaned there.
		} elseif ( isset( $_POST['items'] ) ) {
			cinv_save_item_order( array_map( 'intval', (array) $_POST['items'] ) );
		} else {
			wp_send_json_error( null, 400 );
		}
		wp_send_json_success();
	}
);

add_action(
	'admin_enqueue_scripts',
	function () {
		if ( ! isset( $_GET['page'] ) || 'cinv-items' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		wp_enqueue_style( 'cinv-items', CINV_URL . 'assets/admin-items.css', array(), CINV_VERSION );
		wp_enqueue_script( 'cinv-items', CINV_URL . 'assets/admin-items.js', array( 'jquery-ui-sortable', 'jquery-touch-punch' ), CINV_VERSION, true );
		wp_localize_script( 'cinv-items', 'CINV_ITEMS', array( 'nonce' => wp_create_nonce( 'cinv_order' ) ) );
	}
);

/* ---------- screens ---------- */

function cinv_items_page() {
	// phpcs:disable WordPress.Security.NonceVerification
	echo '<div class="wrap">';
	if ( isset( $_GET['edit'] ) ) {
		cinv_item_form( 'new' === $_GET['edit'] ? 0 : (int) $_GET['edit'] );
	} elseif ( isset( $_GET['square'] ) ) {
		cinv_items_from_square();
	} else {
		cinv_items_list( isset( $_GET['removed'] ) );
	}
	echo '</div>';
	// phpcs:enable
}

function cinv_items_notice() {
	// phpcs:disable WordPress.Security.NonceVerification
	$msg = '';
	if ( isset( $_GET['saved'] ) ) {
		/* translators: %s: item name */
		$msg = esc_html( sprintf( __( 'Saved %s.', 'concession-inventory' ), sanitize_text_field( wp_unslash( $_GET['saved'] ) ) ) );
	} elseif ( isset( $_GET['added'] ) ) {
		$n = (int) $_GET['added'];
		/* translators: %d: number of items */
		$msg = esc_html( $n ? sprintf( _n( 'Added %d item. Edit it to set the case size and low level.', 'Added %d items. Edit each one to set its case size and low level.', $n, 'concession-inventory' ), $n ) : __( 'Nothing was ticked, so nothing was added.', 'concession-inventory' ) );
	} elseif ( isset( $_GET['gone'] ) ) {
		$msg = esc_html__( 'Item removed. Its history is kept.', 'concession-inventory' ) . ' <a href="' . esc_url( cinv_item_active_url( (int) $_GET['gone'], 1 ) ) . '">' . esc_html__( 'Undo', 'concession-inventory' ) . '</a>';
	} elseif ( isset( $_GET['back'] ) ) {
		$msg = esc_html__( 'The item is back.', 'concession-inventory' );
	}
	// phpcs:enable
	if ( $msg ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . $msg . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
	}
}

function cinv_handle( $label ) {
	echo '<button type="button" class="cinv-handle" title="' . esc_attr__( 'Drag to move', 'concession-inventory' ) . '" aria-label="' . esc_attr( $label ) . '"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="7" cy="4" r="1.7"/><circle cx="13" cy="4" r="1.7"/><circle cx="7" cy="10" r="1.7"/><circle cx="13" cy="10" r="1.7"/><circle cx="7" cy="16" r="1.7"/><circle cx="13" cy="16" r="1.7"/></svg></button>';
}

function cinv_items_list( $removed ) {
	$items = cinv_items( ! $removed );
	?>
	<h1 class="wp-heading-inline"><?php echo $removed ? esc_html__( 'Removed items', 'concession-inventory' ) : esc_html__( 'Inventory items', 'concession-inventory' ); ?></h1>
	<?php if ( ! $removed ) : ?>
		<a class="page-title-action" href="<?php echo esc_url( cinv_items_url( array( 'edit' => 'new' ) ) ); ?>"><?php esc_html_e( 'Add item', 'concession-inventory' ); ?></a>
		<?php if ( '' !== cinv_square_auth()['token'] ) : ?>
			<a class="page-title-action" href="<?php echo esc_url( cinv_items_url( array( 'square' => '1' ) ) ); ?>"><?php esc_html_e( 'Add from Square', 'concession-inventory' ); ?></a>
		<?php endif; ?>
	<?php endif; ?>
	<hr class="wp-header-end">
	<?php
	cinv_items_notice();
	if ( $removed ) {
		echo '<p><a href="' . esc_url( cinv_items_url() ) . '">' . esc_html__( 'Back to all items', 'concession-inventory' ) . '</a></p>';
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'None.', 'concession-inventory' ) . '</p>';
			return;
		}
		echo '<div class="cinv-section cinv-removed"><ul class="cinv-rows">';
		foreach ( $items as $i ) {
			echo '<li class="cinv-row"><span class="name">' . esc_html( $i['name'] ) . '</span><span class="acts"><a href="' . esc_url( cinv_item_active_url( $i['id'], 1 ) ) . '">' . esc_html__( 'Bring back', 'concession-inventory' ) . '</a></span></li>';
		}
		echo '</ul></div>';
		return;
	}
	?>
	<p>
		<a href="<?php echo esc_url( cinv_page_url() ); ?>"><?php esc_html_e( 'Open the counting page', 'concession-inventory' ); ?></a> |
		<a href="<?php echo esc_url( cinv_items_url( array( 'removed' => '1' ) ) ); ?>"><?php esc_html_e( 'Removed items', 'concession-inventory' ); ?></a>
	</p>
	<?php
	if ( ! $items ) {
		echo '<p>' . esc_html__( 'No items yet. Use the buttons at the top: "Add from Square" for things you sell as you buy them, "Add item" for supplies like napkins and trays.', 'concession-inventory' ) . '</p>';
		return;
	}
	$sections = array();
	foreach ( $items as $i ) {
		$sections[ 's' . $i['category'] ][] = $i; // The "s" keeps a section named "2027" a string.
	}
	?>
	<p class="description"><?php esc_html_e( 'Drag the dots to move a section, or an item inside its section. The phone page and the low-stock email follow this order.', 'concession-inventory' ); ?></p>
	<p id="cinv-status" role="status"></p>
	<ul class="cinv-sections">
	<?php
	foreach ( $sections as $rows ) :
		$name = $rows[0]['category'] ? $rows[0]['category'] : __( 'Other', 'concession-inventory' );
		?>
		<li class="cinv-section" data-section="<?php echo esc_attr( $rows[0]['category'] ); ?>">
			<header>
				<?php /* translators: %s: section or item name */ cinv_handle( sprintf( __( 'Move %s. Drag, or use the up and down arrow keys.', 'concession-inventory' ), $name ) ); ?>
				<h2><?php echo esc_html( $name ); ?></h2>
			</header>
			<ul class="cinv-rows">
			<?php
			foreach ( $rows as $i ) :
				$edit = cinv_items_url( array( 'edit' => $i['id'] ) );
				$ties = array();
				foreach ( $i['links'] as $l ) {
					$ties[] = $l['name'] . ( 1.0 === $l['per_sale'] ? '' : ' × ' . $l['per_sale'] );
				}
				?>
				<li class="cinv-row" data-id="<?php echo (int) $i['id']; ?>">
					<?php /* translators: %s: section or item name */ cinv_handle( sprintf( __( 'Move %s. Drag, or use the up and down arrow keys.', 'concession-inventory' ), $i['name'] ) ); ?>
					<a class="name" href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $i['name'] ); ?></a>
					<span class="more"><?php echo $i['case_size'] > 1 ? esc_html( sprintf( /* translators: %d: how many */ __( '%d in a case', 'concession-inventory' ), $i['case_size'] ) ) : ''; ?></span>
					<span class="more"><?php echo esc_html( null === $i['low_level'] ? __( 'No low level', 'concession-inventory' ) : sprintf( /* translators: %s: amount */ __( 'Low at %s', 'concession-inventory' ), cinv_fmt( $i['low_level'], $i['unit'], $i['case_size'] ) ) ); ?></span>
					<span class="more"><?php echo $ties ? esc_html( sprintf( /* translators: %s: product names */ __( 'Sells as %s', 'concession-inventory' ), implode( ', ', $ties ) ) ) : ''; ?></span>
					<span class="acts"><a class="edit" href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'concession-inventory' ); ?></a><a class="gone" href="<?php echo esc_url( cinv_item_active_url( $i['id'], 0 ) ); ?>"><?php esc_html_e( 'Remove', 'concession-inventory' ); ?></a></span>
				</li>
			<?php endforeach; ?>
			</ul>
		</li>
	<?php endforeach; ?>
	</ul>
	<?php
}

/** One "Square product + how many" line. $tie null = an empty one. */
function cinv_tie_row( $products, $tie = null ) {
	$id    = $tie ? $tie['variation_id'] : '';
	$found = false;
	echo '<p class="cinv-tie"><select name="tie_id[]" aria-label="' . esc_attr__( 'Square product', 'concession-inventory' ) . '"><option value="">' . esc_html__( 'Choose a product (or none)', 'concession-inventory' ) . '</option>';
	foreach ( $products as $p ) {
		$found = $found || $p['id'] === $id;
		echo '<option value="' . esc_attr( $p['id'] ) . '" data-per="' . (int) cinv_per_sale( $p['name'] ) . '"' . selected( $p['id'], $id, false ) . '>' . esc_html( $p['name'] ) . '</option>';
	}
	if ( $tie && ! $found ) {
		/* translators: %s: product name */
		echo '<option value="' . esc_attr( $id ) . '" selected>' . esc_html( $products ? sprintf( __( '%s (no longer in Square)', 'concession-inventory' ), $tie['name'] ) : $tie['name'] ) . '</option>';
	}
	echo '</select> <label>' . esc_html__( 'uses', 'concession-inventory' ) . ' <input type="number" name="tie_per[]" min="0.01" step="any" class="small-text" value="' . esc_attr( $tie ? $tie['per_sale'] : 1 ) . '"> <span class="cinv-per-unit"></span> ' . esc_html__( 'per sale', 'concession-inventory' ) . '</label></p>';
}

function cinv_item_form( $id ) {
	$i    = array( 'name' => '', 'category' => isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '', 'unit' => '', 'case_size' => 0, 'low_level' => null, 'links' => array() ); // phpcs:ignore WordPress.Security.NonceVerification
	$all  = cinv_items();
	$cats = array_filter( array_unique( array_column( $all, 'category' ) ) );
	if ( $id ) {
		$match = array_values( array_filter( $all, function ( $x ) use ( $id ) {
			return $x['id'] === $id;
		} ) );
		if ( ! $match ) {
			echo '<h1>' . esc_html__( 'That item is not in the list any more.', 'concession-inventory' ) . '</h1><p><a href="' . esc_url( cinv_items_url() ) . '">' . esc_html__( 'Back to all items', 'concession-inventory' ) . '</a></p>';
			return;
		}
		$i = $match[0];
	}
	$in_cases  = $i['case_size'] > 1 && $i['low_level'] > 0 && 0.0 === fmod( $i['low_level'], $i['case_size'] );
	$connected = '' !== cinv_square_auth()['token'];
	$products  = $connected ? cinv_square_products() : array();
	?>
	<h1><?php echo $id ? esc_html__( 'Edit item', 'concession-inventory' ) : esc_html__( 'Add item', 'concession-inventory' ); ?></h1>
	<?php cinv_items_notice(); ?>
	<p><a href="<?php echo esc_url( cinv_items_url() ); ?>"><?php esc_html_e( 'Back to all items', 'concession-inventory' ); ?></a></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="cinv_item_save">
		<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
		<?php wp_nonce_field( 'cinv_item_save' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="cinv-name"><?php esc_html_e( 'Name', 'concession-inventory' ); ?></label></th>
				<td><input id="cinv-name" name="name" class="regular-text" maxlength="190" required <?php echo $id ? '' : 'autofocus'; ?> value="<?php echo esc_attr( $i['name'] ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="cinv-cat"><?php esc_html_e( 'Section', 'concession-inventory' ); ?></label></th>
				<td>
					<input id="cinv-cat" name="category" class="regular-text" maxlength="100" list="cinv-cats" value="<?php echo esc_attr( $i['category'] ); ?>">
					<datalist id="cinv-cats"><?php foreach ( $cats as $c ) { echo '<option value="' . esc_attr( $c ) . '">'; } ?></datalist>
					<p class="description"><?php esc_html_e( 'Pick one you already use, or type a new one.', 'concession-inventory' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cinv-case"><?php esc_html_e( 'How many in a case', 'concession-inventory' ); ?></label></th>
				<td>
					<input id="cinv-case" name="case_size" type="number" min="0" class="small-text" value="<?php echo $i['case_size'] > 1 ? (int) $i['case_size'] : ''; ?>">
					<p class="description"><?php esc_html_e( 'Leave empty if you count it one way, like bags or rolls.', 'concession-inventory' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cinv-unit"><?php esc_html_e( 'Counted by', 'concession-inventory' ); ?></label></th>
				<td>
					<input id="cinv-unit" name="unit" maxlength="40" placeholder="each" value="<?php echo esc_attr( $i['unit'] ); ?>">
					<p class="description"><?php esc_html_e( 'One word, like bag, pack or roll. Leave empty for single pieces.', 'concession-inventory' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cinv-low"><?php esc_html_e( 'Low when it reaches', 'concession-inventory' ); ?></label></th>
				<td>
					<input id="cinv-low" name="low_level" type="number" min="0" step="any" class="small-text" value="<?php echo null === $i['low_level'] ? '' : esc_attr( $in_cases ? $i['low_level'] / $i['case_size'] : $i['low_level'] ); ?>">
					<select name="low_unit" aria-label="<?php esc_attr_e( 'Low level in', 'concession-inventory' ); ?>"><option value="single" class="cinv-units"><?php esc_html_e( 'singles', 'concession-inventory' ); ?></option><option value="case" <?php selected( $in_cases ); ?>><?php esc_html_e( 'cases', 'concession-inventory' ); ?></option></select>
					<p class="description"><?php esc_html_e( 'Leave empty and it is never on the reorder list.', 'concession-inventory' ); ?></p>
				</td>
			</tr>
			<?php if ( ! $id ) : ?>
			<tr>
				<th scope="row"><label for="cinv-hand"><?php esc_html_e( 'On hand now', 'concession-inventory' ); ?></label></th>
				<td>
					<input id="cinv-hand" name="on_hand" type="number" min="0" step="any" class="small-text"> <span class="cinv-units"><?php esc_html_e( 'singles', 'concession-inventory' ); ?></span>
					<p class="description"><?php esc_html_e( 'Optional. You can also count it later on the phone.', 'concession-inventory' ); ?></p>
				</td>
			</tr>
			<?php endif; ?>
			<?php if ( $connected ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Goes down when these sell in Square', 'concession-inventory' ); ?></th>
				<td>
					<input type="hidden" name="has_ties" value="1">
					<?php if ( is_wp_error( $products ) ) : ?>
						<p class="description"><?php echo esc_html( $products->get_error_message() ); ?></p>
					<?php endif; ?>
					<div id="cinv-ties">
						<?php
						$list = is_wp_error( $products ) ? array() : $products;
						foreach ( $i['links'] as $l ) {
							cinv_tie_row( $list, $l );
						}
						if ( $list ) {
							cinv_tie_row( $list );
						}
						?>
					</div>
					<?php if ( $list ) : ?>
						<p><button type="button" class="button" id="cinv-tie-more"><?php esc_html_e( 'Another product', 'concession-inventory' ); ?></button></p>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Optional. The number is how much of this item one sale uses: 0.1 bag means ten sales use up one bag. To untie a product, change it back to "Choose a product".', 'concession-inventory' ); ?></p>
				</td>
			</tr>
			<?php endif; ?>
		</table>
		<p class="submit">
			<?php submit_button( __( 'Save item', 'concession-inventory' ), 'primary', 'save', false ); ?>
			<?php $id ? null : submit_button( __( 'Save and add another', 'concession-inventory' ), 'secondary', 'another', false ); ?>
			<?php if ( $id ) : ?>
				<a class="button-link-delete" style="margin-left:12px" href="<?php echo esc_url( cinv_item_active_url( $id, 0 ) ); ?>"><?php esc_html_e( 'Remove item', 'concession-inventory' ); ?></a>
			<?php endif; ?>
		</p>
	</form>
	<script>
	(function () {
		var box = document.getElementById('cinv-ties'), more = document.getElementById('cinv-tie-more');
		// Name what is being counted: "uses 0.1 bag per sale", "Low when it reaches 2 bags".
		var unit = document.getElementById('cinv-unit');
		function plural(w) { return /[^s]s$/i.test(w) ? w : w + (/(s|x|ch|sh)$/i.test(w) ? 'es' : 's'); } // As in app.js.
		function name() {
			var u = unit.value.trim();
			if (/^each$/i.test(u)) u = '';
			Array.prototype.forEach.call(document.querySelectorAll('.cinv-units'), function (e) { e.textContent = u ? plural(u) : 'singles'; });
			Array.prototype.forEach.call(document.querySelectorAll('.cinv-tie'), function (r) {
				r.querySelector('.cinv-per-unit').textContent = u && Number(r.querySelector('input').value) > 1 ? plural(u) : u;
			});
		}
		unit.addEventListener('input', name);
		name();
		if (!box) return;
		box.addEventListener('input', name);
		if (!more) return;
		more.addEventListener('click', function () {
			var row = box.lastElementChild.cloneNode(true);
			row.querySelector('select').value = '';
			row.querySelector('input').value = 1;
			box.appendChild(row);
			name();
			row.querySelector('select').focus();
		});
		// "3 for $1" products fill in 3.
		box.addEventListener('change', function (e) {
			if (e.target.tagName !== 'SELECT') return;
			var o = e.target.options[e.target.selectedIndex];
			e.target.parentNode.querySelector('input').value = o.getAttribute('data-per') || 1;
			name();
		});
	}());
	</script>
	<?php
}

function cinv_items_from_square() {
	$products = cinv_square_products( true );
	$used     = array();
	foreach ( cinv_items() as $i ) {
		foreach ( $i['links'] as $l ) {
			$used[ $l['variation_id'] ] = 1;
		}
	}
	?>
	<h1><?php esc_html_e( 'Add from Square', 'concession-inventory' ); ?></h1>
	<p><a href="<?php echo esc_url( cinv_items_url() ); ?>"><?php esc_html_e( 'Back to all items', 'concession-inventory' ); ?></a></p>
	<?php
	if ( is_wp_error( $products ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $products->get_error_message() ) . '</p></div>';
		return;
	}
	$left = array_filter( $products, function ( $p ) use ( $used ) {
		return ! isset( $used[ $p['id'] ] );
	} );
	if ( ! $left ) {
		echo '<p>' . esc_html__( 'Everything in Square is already tied to an item.', 'concession-inventory' ) . '</p>';
		return;
	}
	?>
	<p><?php esc_html_e( 'Tick the things you stock as they are sold, like drinks and candy. Each one becomes an item that goes down when it sells. For made food like nachos, add the parts you count instead.', 'concession-inventory' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="cinv_item_bulk">
		<?php wp_nonce_field( 'cinv_item_bulk' ); ?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Square products', 'concession-inventory' ); ?></legend>
			<?php foreach ( $left as $p ) : ?>
				<p><label><input type="checkbox" name="products[]" value="<?php echo esc_attr( $p['id'] ); ?>"> <?php echo esc_html( $p['name'] ); ?>
				<?php if ( cinv_per_sale( $p['name'] ) > 1 ) : ?>
					<span class="description"><?php echo esc_html( sprintf( /* translators: %d: how many */ __( 'uses %d per sale', 'concession-inventory' ), cinv_per_sale( $p['name'] ) ) ); ?></span>
				<?php endif; ?>
				</label></p>
			<?php endforeach; ?>
		</fieldset>
		<?php submit_button( __( 'Add ticked', 'concession-inventory' ) ); ?>
	</form>
	<?php
}

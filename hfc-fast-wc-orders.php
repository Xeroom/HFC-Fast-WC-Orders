<?php
/**
 * Plugin Name: HFC Fast WC Orders
 * Description: Create WooCommerce orders quickly and share a payment link.
 * Version: 1.2.0
 * Requires Plugins: woocommerce
 * GitHub Plugin URI: Xeroom/HFC-Fast-WC-Orders
 * Primary Branch: main
 * Text Domain: hfc-fast-wc-orders
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/updater.php';

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

add_action( 'admin_menu', function () {
	add_submenu_page( 'woocommerce', 'Fast order', 'Fast order', 'manage_woocommerce', 'hfc-fast-order', 'hfc_fast_order_page' );
} );

function hfc_fast_order_product( $id ) {
	$product = wc_get_product( $id );
	if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() || ! in_array( $product->get_type(), array( 'simple', 'variation' ), true ) ) {
		return false;
	}
	if ( $product->is_type( 'variation' ) && in_array( '', $product->get_variation_attributes(), true ) ) {
		return false;
	}
	return $product;
}

function hfc_fast_order_attr_value( $product, $parent, $keys ) {
	$attributes = $product->get_attributes();
	if ( $parent && $parent !== $product ) {
		$attributes = array_merge( $parent->get_attributes(), array_filter( $attributes, 'strlen' ) );
	}
	foreach ( $attributes as $name => $value ) {
		$slug = sanitize_title( str_replace( 'pa_', '', is_object( $value ) ? $value->get_name() : $name ) );
		if ( ! in_array( $slug, $keys, true ) ) {
			continue;
		}
		$taxonomy = is_object( $value ) ? $value->get_name() : $name;
		if ( is_object( $value ) ) {
			$value = implode( ', ', $value->is_taxonomy() ? wc_get_product_terms( $parent ? $parent->get_id() : $product->get_id(), $taxonomy, array( 'fields' => 'names' ) ) : $value->get_options() );
		} elseif ( taxonomy_exists( $taxonomy ) ) {
			$term  = get_term_by( 'slug', $value, $taxonomy );
			$value = $term ? $term->name : $value;
		}
		if ( '' !== (string) $value ) {
			return (string) $value;
		}
	}
	return '';
}

function hfc_fast_order_short_name( $product ) {
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
	$parent = $parent ? $parent : $product;
	$brand  = '';
	foreach ( array( 'product_brand', 'pa_brand', 'pa_brands' ) as $taxonomy ) {
		if ( taxonomy_exists( $taxonomy ) ) {
			$names = wp_get_post_terms( $parent->get_id(), $taxonomy, array( 'fields' => 'names' ) );
			if ( $names && ! is_wp_error( $names ) ) {
				$brand = $names[0];
				break;
			}
		}
	}
	$parts = array(
		$brand ? $brand : hfc_fast_order_attr_value( $product, $parent, array( 'brand', 'brands' ) ),
		hfc_fast_order_attr_value( $product, $parent, array( 'fan-size', 'size' ) ),
		hfc_fast_order_attr_value( $product, $parent, array( 'motor-finish' ) ),
		hfc_fast_order_attr_value( $product, $parent, array( 'blade-colour', 'blade-color', 'blade-finish' ) ),
	);
	if ( preg_match( '/\bLED\b/i', $parent->get_name() . ' ' . $product->get_name() ) || hfc_fast_order_attr_value( $product, $parent, array( 'led' ) ) ) {
		$parts[] = 'LED';
	}
	$parts = array_filter( $parts, 'strlen' );
	$sku   = $product->get_sku();
	$sku   = $sku ? $sku : '#' . $product->get_id();
	return html_entity_decode( wp_strip_all_tags( $sku . ( $parts ? ' - ' . implode( ', ', $parts ) : ' - ' . $parent->get_name() ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
}

function hfc_fast_order_product_data( $product ) {
	return array(
		'id'    => $product->get_id(),
		'name'  => hfc_fast_order_short_name( $product ),
		'price' => html_entity_decode( wp_strip_all_tags( wc_price( wc_get_price_to_display( $product ) ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
	);
}

add_action( 'wp_ajax_hfc_fast_order_customers', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$term = isset( $_GET['term'] ) && is_string( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
	$out  = array();
	if ( strlen( $term ) >= 2 ) {
		$store = new WC_Customer_Data_Store();
		foreach ( array_slice( $store->search_customers( $term, 10 ), 0, 10 ) as $id ) {
			$c = new WC_Customer( $id );
			$out[] = array(
				'id'         => $id,
				'label'      => trim( $c->get_first_name() . ' ' . $c->get_last_name() ) . ' (#' . $id . ' - ' . $c->get_email() . ')',
				'first_name' => $c->get_billing_first_name() ? $c->get_billing_first_name() : $c->get_first_name(),
				'last_name'  => $c->get_billing_last_name() ? $c->get_billing_last_name() : $c->get_last_name(),
				'email'      => $c->get_billing_email() ? $c->get_billing_email() : $c->get_email(),
				'phone'      => $c->get_billing_phone(),
				'address_1'  => $c->get_billing_address_1(),
				'city'       => $c->get_billing_city(),
				'postcode'   => $c->get_billing_postcode(),
				'country'    => $c->get_billing_country(),
				'state'      => $c->get_billing_state(),
			);
		}
	}
	wp_send_json_success( $out );
} );

add_action( 'wp_ajax_hfc_fast_order_products', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$term = isset( $_GET['term'] ) && is_string( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
	if ( '' === $term ) {
		$popular = get_option( 'hfc_fast_order_popular', array() );
		$ids     = is_array( $popular ) ? array_keys( $popular ) : array();
	} else {
		$ids = WC_Data_Store::load( 'product' )->search_products( $term, '', true, false );
	}
	$results = array();
	foreach ( $ids as $id ) {
		$product = hfc_fast_order_product( $id );
		if ( $product ) {
			$results[] = hfc_fast_order_product_data( $product );
		}
		if ( count( $results ) >= 20 ) {
			break;
		}
	}
	wp_send_json_success( $results );
} );

function hfc_fast_order_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	echo '<div class="wrap"><h1>Fast order</h1>';
	hfc_fo_render_update_ui();
	if ( ! class_exists( 'WooCommerce' ) ) {
		echo '<div class="notice notice-error"><p>WooCommerce must be active to create orders.</p></div></div>';
		return;
	}
	$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
	$order    = $order_id ? wc_get_order( $order_id ) : false;
	if ( $order && 'hfc-fast-orders' === $order->get_created_via() ) {
		$url = $order->get_checkout_payment_url();
		echo '<div class="notice notice-success"><p>Order #' . esc_html( $order->get_order_number() ) . ' created. Share this payment link with the customer:</p>';
		echo '<p><input type="text" class="large-text" readonly value="' . esc_attr( $url ) . '" onclick="this.select()"></p>';
		echo '<p><a href="' . esc_url( $order->get_edit_order_url() ) . '">View order</a></p></div>';
	}
	?>
	<style>
		#hfc-layout{display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:20px;align-items:start;margin-top:15px}
		#hfc-layout .hfc-box{background:#fff;border:1px solid #c3c4c7;padding:12px 16px}
		#hfc-layout .hfc-box h2{margin:0 0 10px;font-size:14px}
		#hfc-side input:not([type=radio]),#hfc-side select{width:100%;margin-bottom:6px}
		#hfc-items-table{width:100%;border-collapse:collapse;margin-top:10px}
		#hfc-items-table th,#hfc-items-table td{text-align:left;padding:8px;border-bottom:1px solid #eee}
		#hfc-items-table input{width:70px}
		#hfc-results .button{display:block;margin-bottom:4px;text-align:left;height:auto;white-space:normal}
		#hfc-totals{text-align:right;margin-top:12px}
		@media(max-width:900px){#hfc-layout{grid-template-columns:1fr}}
	</style>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="hfc-fast-order-form">
		<input type="hidden" name="action" value="hfc_fast_order_create">
		<input type="hidden" name="customer_id" id="hfc-customer-id" value="0">
		<?php wp_nonce_field( 'hfc_fast_order_create' ); ?>
		<div id="hfc-layout">
			<div class="hfc-box">
				<h2>Order details</h2>
				<input id="hfc-search" type="search" class="large-text" placeholder="Find products by name or SKU…" aria-label="Search by product name or SKU" autocomplete="off">
				<p id="hfc-search-status" aria-live="polite"></p>
				<div id="hfc-results"></div>
				<table id="hfc-items-table">
					<thead><tr><th>Item</th><th>Price</th><th>Qty</th><th></th></tr></thead>
					<tbody id="hfc-items"><tr id="hfc-empty"><td colspan="4">No products added.</td></tr></tbody>
				</table>
				<div id="hfc-totals">
					<p><label for="hfc-shipping">Shipping amount (excluding tax)</label> <input id="hfc-shipping" name="shipping" type="number" min="0" step="0.01" value="0"></p>
					<p class="description">The billing address is also used as the shipping address. Taxes are calculated by WooCommerce. Review the order before sharing the link.</p>
					<?php submit_button( 'Create order and payment link' ); ?>
				</div>
			</div>
			<div class="hfc-box" id="hfc-side">
				<h2>Find or create a customer</h2>
				<p>
					<label><input type="radio" name="customer_type" value="guest" checked> Guest</label>
					&nbsp; <label><input type="radio" name="customer_type" value="existing"> Existing customer</label>
				</p>
				<div id="hfc-lookup" hidden>
					<input id="hfc-customer-search" type="search" placeholder="Search name or email…" autocomplete="off">
					<div id="hfc-customer-results"></div>
					<p id="hfc-customer-selected"></p>
				</div>
				<h2>Billing details</h2>
				<label for="hfc-first">First name</label><input id="hfc-first" name="first_name" required>
				<label for="hfc-last">Last name</label><input id="hfc-last" name="last_name" required>
				<label for="hfc-email">Email</label><input id="hfc-email" name="email" type="email" required>
				<label for="hfc-phone">Phone</label><input id="hfc-phone" name="phone" type="tel">
				<label for="hfc-address">Address</label><input id="hfc-address" name="address_1">
				<label for="hfc-city">City</label><input id="hfc-city" name="city">
				<label for="hfc-postcode">Postcode</label><input id="hfc-postcode" name="postcode">
				<label for="hfc-country">Country</label><select id="hfc-country" name="country">
					<option value="">Select a country</option>
					<?php foreach ( WC()->countries->get_countries() as $code => $name ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>" <?php selected( WC()->countries->get_base_country(), $code ); ?>><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="hfc-state">State / county code</label><input id="hfc-state" name="state">
			</div>
		</div>
	</form>
	</div>
	<?php
	wp_enqueue_script( 'hfc-fast-order', plugin_dir_url( __FILE__ ) . 'hfc-fast-wc-orders.js', array(), '1.2.0', true );
	wp_localize_script( 'hfc-fast-order', 'hfcFastOrder', array(
		'ajaxUrl' => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( 'hfc_fast_order_products' ),
	) );
}

add_action( 'admin_post_hfc_fast_order_create', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'hfc_fast_order_create' );
	$fields = array();
	foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'address_1', 'city', 'postcode', 'country', 'state' ) as $key ) {
		$fields[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}
	$fields['country'] = strtoupper( $fields['country'] );
	$fields['state']   = strtoupper( $fields['state'] );
	if ( ! $fields['first_name'] || ! $fields['last_name'] || ! is_email( $fields['email'] ) || ! isset( WC()->countries->get_countries()[ $fields['country'] ] ) ) {
		wp_die( 'Please provide a name, valid email and country. Use your browser’s Back button to correct the order.' );
	}
	$customer_id = isset( $_POST['customer_id'] ) && is_string( $_POST['customer_id'] ) ? absint( $_POST['customer_id'] ) : 0;
	if ( $customer_id && ! get_userdata( $customer_id ) ) {
		wp_die( 'The selected customer does not exist.' );
	}
	$raw_items = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : array();
	if ( ! $raw_items || count( $raw_items ) > 100 ) {
		wp_die( 'Please add between 1 and 100 products.' );
	}
	$items      = array();
	$quantities = array();
	foreach ( $raw_items as $id => $quantity ) {
		if ( ! ctype_digit( (string) $id ) || ! is_string( $quantity ) || ! ctype_digit( $quantity ) || (int) $quantity < 1 || (int) $quantity > 10000 ) {
			wp_die( 'Invalid product or quantity.' );
		}
		$product = hfc_fast_order_product( (int) $id );
		$quantity = (int) $quantity;
		if ( ! $product || ! $product->has_enough_stock( $quantity ) || ( $product->is_sold_individually() && 1 !== $quantity ) ) {
			wp_die( 'A product is unavailable or the requested quantity cannot be purchased.' );
		}
		$stock_id = $product->get_stock_managed_by_id();
		$quantities[ $stock_id ] = ( isset( $quantities[ $stock_id ] ) ? $quantities[ $stock_id ] : 0 ) + $quantity;
		$items[] = array( $product, $quantity );
	}
	foreach ( $items as $item ) {
		$product = $item[0];
		if ( $product->managing_stock() && ! $product->backorders_allowed() && ! $product->has_enough_stock( $quantities[ $product->get_stock_managed_by_id() ] + wc_get_held_stock_quantity( $product ) ) ) {
			wp_die( 'The combined quantity exceeds available stock.' );
		}
	}
	$shipping = isset( $_POST['shipping'] ) && is_string( $_POST['shipping'] ) ? wp_unslash( $_POST['shipping'] ) : '';
	if ( ! preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/', $shipping ) ) {
		wp_die( 'Invalid shipping amount.' );
	}
	$order = wc_create_order( array( 'created_via' => 'hfc-fast-orders', 'customer_id' => $customer_id ) );
	if ( is_wp_error( $order ) ) {
		wp_die( esc_html( $order->get_error_message() ) );
	}
	try {
		$order->set_address( $fields, 'billing' );
		$order->set_address( array_diff_key( $fields, array_flip( array( 'email', 'phone' ) ) ), 'shipping' );
		foreach ( $items as $item ) {
			if ( ! $order->add_product( $item[0], $item[1] ) ) {
				throw new Exception( 'Could not add a product to the order.' );
			}
		}
		if ( (float) $shipping > 0 ) {
			$shipping_item = new WC_Order_Item_Shipping();
			$shipping_item->set_method_title( 'Shipping' );
			$shipping_item->set_method_id( 'hfc_manual_shipping' );
			$shipping_item->set_total( wc_format_decimal( $shipping ) );
			$order->add_item( $shipping_item );
		}
		$order->calculate_totals();
		$order->save();
		if ( (float) $order->get_total() <= 0 ) {
			throw new Exception( 'A payment link requires an order total greater than zero.' );
		}
		wc_reserve_stock_for_order( $order );
		wc_maybe_reduce_stock_levels( $order->get_id() );
		wc_release_stock_for_order( $order );
	} catch ( Exception $exception ) {
		wc_release_stock_for_order( $order );
		wc_maybe_increase_stock_levels( $order->get_id() );
		$order->delete( true );
		wp_die( esc_html( $exception->getMessage() ) );
	}
	$popular = get_option( 'hfc_fast_order_popular', array() );
	$popular = is_array( $popular ) ? $popular : array();
	foreach ( $items as $item ) {
		$id = $item[0]->get_id();
		$popular[ $id ] = ( isset( $popular[ $id ] ) ? (int) $popular[ $id ] : 0 ) + $item[1];
	}
	arsort( $popular );
	update_option( 'hfc_fast_order_popular', array_slice( $popular, 0, 100, true ), false );
	wp_safe_redirect( add_query_arg( array( 'page' => 'hfc-fast-order', 'order_id' => $order->get_id() ), admin_url( 'admin.php' ) ) );
	exit;
} );

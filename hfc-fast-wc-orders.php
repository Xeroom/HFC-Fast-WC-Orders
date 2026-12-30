<?php
declare(strict_types=1);

/**
 * Plugin Name: HFC Fast WC Orders
 * Description: Create WooCommerce orders quickly and share a payment link.
 * Version: 1.3.194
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
	add_submenu_page( 'woocommerce', 'Fast Order', 'Fast Order', 'manage_woocommerce', 'hfc-fast-order', 'hfc_fast_order_page' );
	add_submenu_page( 'woocommerce', 'Fast Order Settings', 'Fast Order Settings', 'manage_woocommerce', 'hfc-fast-order-settings', 'hfc_fast_order_settings_page' );
} );

add_action( 'admin_init', function () {
	register_setting(
		'hfc_fast_order_settings',
		'hfc_ideal_postcodes_api_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'hfc_fast_order_sanitize_ideal_postcodes_key',
			'default'           => 'ak_test',
			'show_in_rest'      => false,
		)
	);
	add_settings_section( 'hfc_fast_order_addresses', 'UK address lookup', '__return_false', 'hfc-fast-order-settings' );
	add_settings_field(
		'hfc_ideal_postcodes_api_key',
		'Ideal Postcodes API key',
		'hfc_fast_order_ideal_postcodes_key_field',
		'hfc-fast-order-settings',
		'hfc_fast_order_addresses'
	);
} );

add_filter( 'option_page_capability_hfc_fast_order_settings', function () {
	return 'manage_woocommerce';
} );

function hfc_fast_order_sanitize_ideal_postcodes_key( $value ): string {
	return is_string( $value ) ? sanitize_text_field( trim( $value ) ) : '';
}

function hfc_fast_order_has_ideal_postcodes_constant(): bool {
	return defined( 'HFC_IDEAL_POSTCODES_KEY' ) && is_string( HFC_IDEAL_POSTCODES_KEY ) && '' !== trim( HFC_IDEAL_POSTCODES_KEY );
}

function hfc_fast_order_ideal_postcodes_key_field(): void {
	if ( hfc_fast_order_has_ideal_postcodes_constant() ) {
		echo '<input type="text" id="hfc-ideal-postcodes-api-key" class="regular-text" value="" placeholder="' . esc_attr( 'Configured in wp-config.php' ) . '" readonly>';
	} else {
		$value = get_option( 'hfc_ideal_postcodes_api_key', 'ak_test' );
		echo '<input type="text" name="hfc_ideal_postcodes_api_key" id="hfc-ideal-postcodes-api-key" class="regular-text" value="' . esc_attr( is_string( $value ) ? $value : '' ) . '" autocomplete="off">';
	}
	echo '<p class="description">';
	if ( hfc_fast_order_has_ideal_postcodes_constant() ) {
		echo esc_html( 'HFC_IDEAL_POSTCODES_KEY in wp-config.php is active. Remove or update the constant there to change it.' );
	} else {
		echo esc_html( 'Used for Ideal Postcodes lookups. Leave blank to disable the lookup.' );
	}
	echo '</p>';
}

function hfc_fast_order_settings_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html( 'Unauthorized.' ), '', array( 'response' => 403 ) );
	}
	echo '<div class="wrap"><h1>' . esc_html( 'Fast Order Settings' ) . '</h1>';
	settings_errors();
	echo '<form method="post" action="options.php">';
	settings_fields( 'hfc_fast_order_settings' );
	do_settings_sections( 'hfc-fast-order-settings' );
	submit_button();
	echo '</form></div>';
}

function hfc_fast_order_product( $id ) {
	$product = wc_get_product( $id );
	if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() || ! in_array( $product->get_type(), array( 'simple', 'variation' ), true ) ) {
		return false;
	}
	$copy_source = $product->get_name();
	if ( $product->is_type( 'variation' ) ) {
		$parent      = wc_get_product( $product->get_parent_id() );
		$copy_source = $copy_source . ' ' . ( $parent ? $parent->get_name() : '' );
	}
	if ( preg_match( '/\(\s*copy\s*\)/i', $copy_source ) ) {
		return false;
	}
	if ( $product->is_type( 'variation' ) && in_array( '', $product->get_variation_attributes(), true ) ) {
		return false;
	}
	return $product;
}

function hfc_fast_order_product_family_ids( array $ids ): array {
	$family_ids = array();
	$parents    = array();
	foreach ( array_filter( array_map( 'absint', $ids ) ) as $id ) {
		$product = wc_get_product( $id );
		if ( ! $product ) {
			continue;
		}
		$parent_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$family_ids[] = $id;
		$parents[ $parent_id ] = true;
	}
	foreach ( array_keys( $parents ) as $parent_id ) {
		$parent = wc_get_product( $parent_id );
		if ( $parent && $parent->is_type( 'variable' ) ) {
			$family_ids = array_merge( $family_ids, $parent->get_children() );
		}
	}
	return array_values( array_unique( array_map( 'absint', $family_ids ) ) );
}

function hfc_fast_order_search_catalog(): array {
	$version   = absint( get_option( 'hfc_fast_order_search_cache_version', 1 ) );
	$cache_key = 'hfc_product_search_catalog_v18_' . $version;
	$catalog   = get_transient( $cache_key );
	if ( ! is_array( $catalog ) ) {
		$catalog = array();
		$ids     = wc_get_products( array(
			'type'   => array( 'simple', 'variable', 'variation' ),
			'limit'  => -1,
			'return' => 'ids',
			'status' => array( 'publish', 'private' ),
		) );
		foreach ( $ids as $id ) {
			$product = hfc_fast_order_product( $id );
			if ( $product ) {
				$catalog[] = hfc_fast_order_product_data( $product );
			}
		}
		set_transient( $cache_key, $catalog, 30 * MINUTE_IN_SECONDS );
	}
	return $catalog;
}

function hfc_fast_order_attr_value( $product, $keys ) {
	$attributes = $product->get_attributes();
	if ( $product->is_type( 'variation' ) ) {
		foreach ( $product->get_variation_attributes() as $name => $value ) {
			$attributes[ str_replace( 'attribute_', '', $name ) ] = $value;
		}
	}
	foreach ( $attributes as $name => $value ) {
		$slug = sanitize_title( str_replace( 'pa_', '', is_object( $value ) ? $value->get_name() : $name ) );
		$keys = array_map( 'sanitize_title', $keys );
		if ( ! in_array( $slug, $keys, true ) ) {
			continue;
		}
		$taxonomy = is_object( $value ) ? $value->get_name() : $name;
		if ( is_object( $value ) ) {
			$value = implode( ', ', $value->is_taxonomy() ? wc_get_product_terms( $product->get_id(), $taxonomy, array( 'fields' => 'names' ) ) : $value->get_options() );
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

function hfc_fast_order_sku( $product ): string {
	$sku = (string) $product->get_sku( 'edit' );
	return '' !== $sku ? $sku : '#' . $product->get_id();
}

function hfc_fast_order_parent_attr_value( $product, $keys ) {
	if ( ! $product->is_type( 'variation' ) ) {
		return '';
	}
	$parent = wc_get_product( $product->get_parent_id() );
	return $parent ? hfc_fast_order_attr_value( $parent, $keys ) : '';
}

function hfc_fast_order_product_term( $product, $taxonomies ) {
	$term_product = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
	if ( ! $term_product ) {
		return '';
	}
	foreach ( $taxonomies as $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			continue;
		}
		$terms = wc_get_product_terms( $term_product->get_id(), $taxonomy, array( 'fields' => 'names' ) );
		if ( $terms ) {
			return (string) $terms[0];
		}
	}
	return '';
}

function hfc_fast_order_attribute_display_value( $product, $name, $value ): string {
	$taxonomy = str_replace( 'attribute_', '', (string) $name );
	if ( is_object( $value ) ) {
		$taxonomy = $value->get_name();
		$value = $value->is_taxonomy()
			? wc_get_product_terms( $product->get_id(), $taxonomy, array( 'fields' => 'names' ) )
			: $value->get_options();
		$value = implode( ', ', $value );
	} elseif ( taxonomy_exists( $taxonomy ) ) {
		$term  = get_term_by( 'slug', (string) $value, $taxonomy );
		$value = $term ? $term->name : $value;
	}
	return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, get_bloginfo( 'charset' ) );
}

function hfc_fast_order_attribute_category( $name ): string {
	$name = str_replace( array( 'attribute_', 'pa_' ), '', (string) $name );
	$label = strtolower( wc_attribute_label( $name ) . ' ' . str_replace( '-', ' ', $name ) );
	if ( preg_match( '/\b(fan size|blade size|blade span|size|diameter|sweep|span)\b/', $label ) ) {
		return 'size';
	}
	if ( preg_match( '/\bmotor\b|\bhousing\b|\bbody finish\b/', $label ) ) {
		return 'motor';
	}
	if ( preg_match( '/\b(blade|blades)\b/', $label ) ) {
		return 'blades';
	}
	return '';
}

function hfc_fast_order_variation_attr_value( $product, $category ): string {
	$selected = $product->is_type( 'variation' ) ? $product->get_variation_attributes() : array();
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
	if ( ! $parent ) {
		return '';
	}
	foreach ( $parent->get_attributes() as $name => $attribute ) {
		$attribute_name = is_object( $attribute ) ? $attribute->get_name() : (string) $name;
		if ( $category !== hfc_fast_order_attribute_category( $attribute_name ) ) {
			continue;
		}
		if ( ! $product->is_type( 'variation' ) ) {
			return hfc_fast_order_attribute_display_value( $parent, $attribute_name, $attribute );
		}
		$candidate_keys = array( 'attribute_' . $attribute_name, 'attribute_' . sanitize_title( $attribute_name ) );
		foreach ( $selected as $selected_name => $selected_value ) {
			$key = str_replace( 'attribute_', '', (string) $selected_name );
			if ( in_array( (string) $selected_name, $candidate_keys, true ) || sanitize_title( $key ) === sanitize_title( $attribute_name ) ) {
				$value = hfc_fast_order_attribute_display_value( $product, $selected_name, $selected_value );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}
	}
	foreach ( $selected as $name => $value ) {
		if ( $category === hfc_fast_order_attribute_category( $name ) ) {
			$display = hfc_fast_order_attribute_display_value( $product, $name, $value );
			if ( '' !== $display ) {
				return $display;
			}
		}
	}
	return '';
}

function hfc_fast_order_is_search_tag( string $tag ): bool {
	return 0 !== strcasecmp( trim( $tag ), '2.4G Remote' );
}

function hfc_fast_order_model_term( $product, $brand ): string {
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
	if ( ! $parent || ! taxonomy_exists( 'product_tag' ) ) {
		return '';
	}
	foreach ( wc_get_product_terms( $parent->get_id(), 'product_tag', array( 'fields' => 'names' ) ) as $term ) {
		$term = trim( (string) $term );
		$is_lighting_tag = 1 === preg_match( '/(?:\bled(?:\s+light)?\b|non[\s-]*led|no[\s-]*light|nled)/i', $term );
		if ( '' !== $term && 0 !== strcasecmp( $term, $brand ) && ! $is_lighting_tag && hfc_fast_order_is_search_tag( $term ) ) {
			return $term;
		}
	}
	return '';
}

function hfc_fast_order_variation_values( $product ): array {
	if ( ! $product->is_type( 'variation' ) || ! function_exists( 'wc_get_formatted_variation' ) ) {
		return array();
	}
	$formatted = wc_get_formatted_variation( $product, true, false, false );
	$formatted = html_entity_decode( wp_strip_all_tags( (string) $formatted ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	return '' !== trim( $formatted ) ? array( trim( $formatted ) ) : array();
}

function hfc_fast_order_short_name( $product ) {
	$brand = hfc_fast_order_attr_value( $product, array( 'brand', 'brands', 'product-brand' ) );
	if ( '' === $brand ) {
		$brand = hfc_fast_order_parent_attr_value( $product, array( 'brand', 'brands', 'product-brand' ) );
	}
	if ( '' === $brand ) {
		$brand = hfc_fast_order_product_term( $product, array( 'product_brand', 'pa_brand', 'pa_brands' ) );
	}
	$sku   = strtoupper( hfc_fast_order_sku( $product ) );
	$model = str_contains( $sku, 'HENZ' ) ? 'Zephyr' : hfc_fast_order_attr_value( $product, array( 'model', 'models', 'fan-model' ) );
	if ( '' === $model ) {
		$model = hfc_fast_order_parent_attr_value( $product, array( 'model', 'models', 'fan-model' ) );
	}
	if ( '' === $model ) {
		$model = hfc_fast_order_product_term( $product, array( 'pa_model', 'pa_fan-model' ) );
	}
	if ( '' === $model ) {
		$model = hfc_fast_order_model_term( $product, $brand );
	}
	$parts = array( $brand, $model );
	$variation_values = hfc_fast_order_variation_values( $product );
	if ( $variation_values ) {
		$parts = array_merge( $parts, $variation_values );
	} else {
		$parts[] = hfc_fast_order_variation_attr_value( $product, 'size' );
		$parts[] = hfc_fast_order_variation_attr_value( $product, 'motor' );
		$parts[] = hfc_fast_order_variation_attr_value( $product, 'blades' );
	}
	$parts   = array_values( array_filter( $parts, 'strlen' ) );
	$sku     = hfc_fast_order_sku( $product );
	return html_entity_decode( wp_strip_all_tags( $sku . ( $parts ? ' - ' . implode( ', ', $parts ) : '' ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
}

function hfc_fast_order_details( $product ) {
	$attrs = array();
	foreach ( $product->get_attributes() as $name => $value ) {
		if ( is_object( $value ) || '' === (string) $value ) {
			continue;
		}
		if ( taxonomy_exists( $name ) ) {
			$term  = get_term_by( 'slug', $value, $name );
			$value = $term ? $term->name : $value;
		}
		$attrs[] = array( 'label' => wc_attribute_label( $name ), 'value' => html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
	}
	$edit_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
	$categories = taxonomy_exists( 'product_cat' )
		? wc_get_product_terms( $edit_id, 'product_cat', array( 'fields' => 'names' ) )
		: array();
	$tags = taxonomy_exists( 'product_tag' )
		? wc_get_product_terms( $edit_id, 'product_tag', array( 'fields' => 'names' ) )
		: array();
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $edit_id ) : $product;
	$parent_context = $parent ? implode( ' ', array_filter( array(
		html_entity_decode( wp_strip_all_tags( $parent->get_name() ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
		hfc_fast_order_attr_value( $parent, array( 'brand', 'brands', 'product-brand' ) ),
		hfc_fast_order_attr_value( $parent, array( 'model', 'models', 'fan-model' ) ),
		hfc_fast_order_product_term( $parent, array( 'product_brand', 'pa_brand', 'pa_brands', 'pa_model', 'pa_fan-model' ) ),
	) ) ) : '';
	return array(
		'image'        => wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) ? wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) : wc_placeholder_img_src( 'thumbnail' ),
		'edit'         => get_edit_post_link( $edit_id, 'raw' ),
		'sku'          => hfc_fast_order_sku( $product ),
		'variation_id' => $product->is_type( 'variation' ) ? $product->get_id() : 0,
		'family_id'    => $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(),
		'parent_context' => $parent_context,
		'attrs'        => $attrs,
		'full_context' => $parent ? wp_strip_all_tags(
			(string) $parent->get_short_description( 'edit' ) . ' ' . (string) $parent->get_description( 'edit' )
		) : '',
		'categories'   => array_values( array_map(
			static fn( $category ): string => strtolower( (string) preg_replace( '/[^a-z0-9]+/i', ' ', (string) $category ) ),
			is_array( $categories ) ? $categories : array()
		) ),
		'tags'         => array_values( array_map(
			static fn( $tag ): string => strtolower( (string) preg_replace( '/[^a-z0-9]+/i', ' ', (string) $tag ) ),
			is_array( $tags ) ? array_values( array_filter( $tags, 'hfc_fast_order_is_search_tag' ) ) : array()
		) ),
	);
}

function hfc_fast_order_product_data( $product ) {
	$sku  = hfc_fast_order_sku( $product );
	$full = html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	$variation_option_text = $product->is_type( 'variation' )
		? implode( ' ', hfc_fast_order_variation_values( $product ) )
		: '';
	$variation_option_has_led = $product->is_type( 'variation' )
		&& 1 === preg_match( '/\bLED\b/i', $variation_option_text )
		&& 0 === preg_match( '/\b(?:NON[\s-]*LED|NO[\s-]*LIGHT|NLED)\b/i', $variation_option_text )
		&& 0 === preg_match( '/NON[\s-]*LED|NO[\s-]*LIGHT|NLED/i', $sku );
	if ( $product->is_type( 'variation' ) && ! str_contains( strtoupper( $sku ), 'LED' ) && 0 === preg_match( '/NON[\s-]*LED|NLED|NO[\s-]*LIGHT/i', $sku ) ) {
		$full = trim( (string) preg_replace( '/\bLED\b[\s-]*/i', '', $full ) );
	}
	$data = array_merge( hfc_fast_order_details( $product ), array(
		'id'    => $product->get_id(),
		'name'  => hfc_fast_order_short_name( $product ),
		'full'  => $full,
		'price' => html_entity_decode( wp_strip_all_tags( wc_price( wc_get_price_to_display( $product ) ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
		'unit_price' => (float) $product->get_price(),
	) );
	$data['inherit_parent_led'] = hfc_fast_order_variation_inherits_led_tag( $product, $data['tags'], $data['parent_context'] );
	$data['variation_option_has_led'] = $variation_option_has_led;
	$data['is_led'] = hfc_fast_order_is_led_search_product( $data );
	$data['search_type'] = hfc_fast_order_search_product_type( $data );
	return $data;
}

function hfc_fast_order_variation_inherits_led_tag( $product, array $tags, string $parent_context ): bool {
	if ( ! $product->is_type( 'variation' ) ) {
		return false;
	}
	$positive_led_tag = array_filter(
		$tags,
		static fn( $tag ): bool => 1 === preg_match( '/\bled(?:\s+light)?\b/i', (string) $tag )
			&& 0 === preg_match( '/(?:non[\s-]*led|no[\s-]*light|nled)/i', (string) $tag )
	);
	$positive_parent_context = 1 === preg_match( '/\bled\b/i', $parent_context )
		&& 0 === preg_match( '/(?:non[\s-]*led|no[\s-]*light|nled)/i', $parent_context );
	if ( ! $positive_led_tag && ! $positive_parent_context ) {
		return false;
	}
	$negative_text = implode( ' ', array(
		hfc_fast_order_sku( $product ),
		implode( ' ', hfc_fast_order_variation_values( $product ) ),
	) );
	return 0 === preg_match( '/(?:non[\s-]*led|no[\s-]*light|nled)/i', $negative_text );
}

function hfc_fast_order_search_product_type( array $data ): string {
	$sku = strtoupper( (string) ( $data['sku'] ?? '' ) );
	$category_text = strtolower( implode( ' ', $data['categories'] ?? array() ) );
	$text = strtolower( implode( ' ', array(
		(string) ( $data['full'] ?? '' ),
		(string) ( $data['parent_context'] ?? '' ),
		(string) ( $data['sku'] ?? '' ),
		$category_text,
	) ) );
	return match ( true ) {
		str_starts_with( $sku, 'DR' ) || (bool) preg_match( '/(?:^|[-_])DR(?:[-_]|$)/', $sku ) => 'drop_rod',
		str_starts_with( $sku, 'CO' ) || (bool) preg_match( '/(?:^|[-_])CO(?:[-_]|$)/', $sku ) => 'control',
		(bool) preg_match( '/(?:HUG|FLUSH|LOWPROF)/', $sku ) => 'hugger',
		(bool) preg_match( '/(?:WALL|WFAN)/', $sku ) => 'wall_fan',
		(bool) preg_match( '/\b(?:drop\s*rod|extension\s+rod|downrod)\b/', $text ) => 'drop_rod',
		(bool) preg_match( '/\b(?:wall\s+fan|wall\s+mount\s+fan)\b/', $text ) => 'wall_fan',
		(bool) preg_match( '/\b(?:flush\s*\/\s*hugger|flush\s+mount|low[\s-]+profile|hugger(?:\s+fan)?)\b/', $text ) => 'hugger',
		(bool) preg_match( '/\bcontrols?\b/', $category_text ) || ( ! str_contains( $sku, 'FAN' ) && 0 === preg_match( '/\b(?:fan|ceiling\s+fan)\b/', $text ) && (bool) preg_match( '/\b(?:control|receiver|remote)\b/', $text ) ) => 'control',
		str_contains( $sku, 'FAN' ) => 'fan',
		(bool) preg_match( '/\b(?:fan|ceiling\s+fan)\b/', $text ) => 'fan',
		default => 'other',
	};
}

function hfc_fast_order_is_excluded_search_product( array $data ): bool {
	$sku = strtoupper( (string) ( $data['sku'] ?? '' ) );
	if ( str_contains( $sku, 'HENZ' ) ) {
		return false;
	}
	$parts = array( (string) ( $data['name'] ?? '' ), (string) ( $data['full'] ?? '' ), (string) ( $data['sku'] ?? '' ) );
	foreach ( $data['attrs'] ?? array() as $attribute ) {
		$parts[] = (string) ( $attribute['value'] ?? '' );
	}
	$searchable = implode( ' ', $parts );
	return 1 === preg_match( '/\b2\.?\s*4\s*g(?:hz)?\s+remote\b/i', $searchable );
}

function hfc_fast_order_is_led_search_product( array $data ): bool {
	$sku = strtoupper( (string) ( $data['sku'] ?? '' ) );
	$visible = implode( ' ', array(
		(string) ( $data['name'] ?? '' ),
		(string) ( $data['full'] ?? '' ),
	) );
	$tags = implode( ' ', array_map( 'strval', $data['tags'] ?? array() ) );
	$attribute_led = false;
	if ( preg_match( '/(?:NON[\s-]*LED|NO[\s-]*LIGHT|NLED)/i', $sku )
		|| preg_match( '/(?:NON[\s-]*LED|NO[\s-]*LIGHT|NLED)/i', $visible )
		|| ( empty( $data['variation_id'] ) && preg_match( '/(?:non[\s-]*led|no[\s-]*light|nled)/i', $tags ) ) ) {
		return false;
	}
	foreach ( $data['attrs'] ?? array() as $attribute ) {
		$label = strtolower( (string) ( $attribute['label'] ?? '' ) );
		$value = strtolower( (string) ( $attribute['value'] ?? '' ) );
		if ( ! preg_match( '/(?:light|lamp|led)/', $label ) ) {
			continue;
		}
		if ( preg_match( '/(?:non[\s-]*led|no[\s-]*light|none|without)/', $value ) ) {
			return false;
		}
		if ( preg_match( '/\bled\b/', $value ) ) {
			$attribute_led = true;
		}
	}
	if ( str_contains( $sku, 'LED' ) || $attribute_led || ! empty( $data['variation_option_has_led'] ) ) {
		return true;
	}
	$inherit_parent_led = ! empty( $data['inherit_parent_led'] );
	if ( $inherit_parent_led ) {
		return true;
	}
	if ( empty( $data['variation_id'] ) && preg_match( '/\bled(?:\s+light)?\b/i', $tags ) ) {
		return true;
	}
	return 1 === preg_match( '/\bLED\b/i', $visible );
}

function hfc_fast_order_search_type_matches( array $data, string $term ): bool {
	$type = (string) ( $data['search_type'] ?? '' );
	foreach ( array(
		'drop rod' => 'drop_rod',
		'wall fan' => 'wall_fan',
		'hugger' => 'hugger',
		'control' => 'control',
		'fan' => 'fan',
	) as $phrase => $expected ) {
		$phrase_pattern = 'control' === $phrase ? 'controls?' : preg_quote( $phrase, '/' );
		if ( ! preg_match( '/(?:^|\s)' . $phrase_pattern . '(?:\s|$)/i', $term ) ) {
			continue;
		}
		return 'fan' === $expected ? in_array( $type, array( 'fan', 'hugger', 'wall_fan' ), true ) : $type === $expected;
	}
	return true;
}

function hfc_fast_order_search_led_matches( array $data, bool $requested ): bool {
	$is_led = array_key_exists( 'is_led', $data ) ? (bool) $data['is_led'] : hfc_fast_order_is_led_search_product( $data );
	return $is_led === $requested;
}

function hfc_fast_order_sku_query_matches( array $data, string $term ): bool {
	$query = strtoupper( (string) preg_replace( '/[^A-Z0-9]/i', '', $term ) );
	$sku   = strtoupper( (string) preg_replace( '/[^A-Z0-9]/i', '', (string) ( $data['sku'] ?? '' ) ) );
	$zephyr_alias = str_contains( $sku, 'HENZ' )
		&& ( str_contains( $query, 'Z60' ) || str_contains( $query, 'HENZ' ) );
	$literal_match = strlen( $query ) >= 2
		&& preg_match( '/[A-Z]/', $query )
		&& preg_match( '/[0-9]/', $query )
		&& false !== strpos( $sku, $query );
	$aliased_literal_match = $zephyr_alias
		&& false !== strpos( (string) preg_replace( '/MB/', 'BL', $sku ), (string) preg_replace( '/MB/', 'BL', $query ) );
	if ( $literal_match || $aliased_literal_match ) {
		return true;
	}
	$query_has_led = preg_replace( '/NONLED|NLED/i', '', $query );
	$query_without_led = (string) preg_replace( '/NONLED|NLED|LED/i', '', $query );
	$sku_without_led   = (string) preg_replace( '/NONLED|NLED|LED/i', '', $sku );
	if ( $zephyr_alias ) {
		$query_without_led = (string) preg_replace( '/MB/', 'BL', $query_without_led );
		$sku_without_led   = (string) preg_replace( '/MB/', 'BL', $sku_without_led );
	}
	return ! str_contains( $query_has_led, 'LED' )
		&& ! hfc_fast_order_is_led_search_product( $data )
		&& strlen( $query_without_led ) >= 2
		&& false !== strpos( $sku_without_led, $query_without_led );
}

function hfc_fast_order_is_sku_query( string $term ): bool {
	return 1 === preg_match( '/^(?=.*[a-z])(?=.*\d)[a-z0-9]+$/i', trim( $term ) );
}

function hfc_fast_order_broad_search_term( string $term ): string {
	$modifiers = implode( '|', array( '12', '24', '30', '36', '40', '42', '48', '52', '60', '72', 'Black', 'Chrome', 'White', 'Grey', 'Brass', 'Bronze', 'Walnut', 'Oak', 'Light wood', 'LED' ) );
	$broad     = preg_replace( '/\b(' . $modifiers . ')(?:"|inch)?(?=\s|$)/iu', ' ', $term );
	return trim( (string) preg_replace( '/\s+/', ' ', (string) $broad ) );
}

function hfc_fast_order_search_data_matches( array $data, string $term, bool $full_search = false ): bool {
	$sku = strtoupper( (string) ( $data['sku'] ?? '' ) );
	$zephyr_query = 1 === preg_match( '/\b(?:zephyr|henz)\b/i', $term );
	$zephyr_product = false !== strpos( $sku, 'HENZ' );
	$zephyr_product = $zephyr_product
		|| 1 === preg_match( '/\b(?:zephyr|henz)\b/i', implode( ' ', array(
			(string) ( $data['name'] ?? '' ),
			(string) ( $data['full'] ?? '' ),
			(string) ( $data['parent_context'] ?? '' ),
			implode( ' ', $data['categories'] ?? array() ),
		) ) );
	if ( $zephyr_query && ! $zephyr_product ) {
		return false;
	}
	if ( hfc_fast_order_sku_query_matches( $data, $term ) ) {
		return true;
	}
	$parts = array( (string) ( $data['name'] ?? '' ), (string) ( $data['full'] ?? '' ), (string) ( $data['parent_context'] ?? '' ) );
	$parts = array_merge( $parts, array_map( 'strval', $data['categories'] ?? array() ) );
	$size_parts = array();
	foreach ( $data['attrs'] ?? array() as $attribute ) {
		$value = (string) ( $attribute['value'] ?? '' );
		$parts[] = $value;
		if ( preg_match( '/\b(?:fan\s+size|blade\s+size|blade\s+span|size|diameter|sweep|span)\b/i', (string) ( $attribute['label'] ?? '' ) ) ) {
			$size_parts[] = $value;
		}
	}
	foreach ( array_map( 'strval', $data['tags'] ?? array() ) as $tag ) {
		$is_variation_facet = ! empty( $data['variation_id'] ) && preg_match(
			'/(?:\d+|white|black|chrome|brass|bronze|walnut|oak|maple|grey|gray|wood|blade|finish|colour|color)/i',
			$tag
		);
		if ( ! $is_variation_facet ) {
			$parts[] = $tag;
		}
	}
	if ( $full_search ) {
		$parts[] = (string) ( $data['full_context'] ?? '' );
	}
	$searchable = strtolower( (string) preg_replace( '/[^a-z0-9]+/i', ' ', implode( ' ', $parts ) ) );
	$size_searchable = strtolower( (string) preg_replace( '/[^a-z0-9]+/i', ' ', implode( ' ', $size_parts ) ) );
	$size_searchable = '' !== $size_searchable ? $size_searchable : $searchable;
	$sku        = strtolower( $sku );
	if ( $zephyr_product ) {
		$searchable .= ' zephyr henz';
	} elseif ( false !== strpos( $sku, 'hen' ) ) {
		$searchable .= ' henley';
	}
	if ( 1 === preg_match( '/\bbarnwood\b/i', $searchable ) ) {
		$searchable .= ' grey';
	}
	if ( 1 === preg_match( '/\bmaple\b/i', $searchable ) ) {
		$searchable .= ' light wood';
	}
	$text_term  = strtolower( trim( $term ) );
	$text_term  = (string) preg_replace( '/\b(?:drop\s+rod|wall\s+fan|hugger|controls?|led|fan)\b/i', ' ', $text_term );
	$terms      = preg_split( '/\s+/', strtolower( (string) preg_replace( '/[^a-z0-9]+/i', ' ', $text_term ) ) );
	foreach ( array_filter( (array) $terms ) as $search_term ) {
		if ( preg_match( '/^\d+$/', $search_term ) && is_numeric( $search_term ) ) {
			$inch   = (int) $search_term;
			$cm     = (int) round( $inch * 2.54 );
			$number_match = 1 === preg_match( '/(?:^|\s)' . $inch . '(?:\s|$)/', $size_searchable )
				|| 1 === preg_match( '/(?:^|\s)' . $cm . '(?:\s|$)/', $size_searchable )
				|| 1 === preg_match( '/(?:^|[^0-9])' . $inch . '(?:[^0-9]|$)/', $sku )
				|| 1 === preg_match( '/(?:^|[^0-9])' . $cm . '(?:[^0-9]|$)/', $sku );
			if ( ! $number_match ) {
				return false;
			}
			continue;
		}
		$name_match = 1 === preg_match( '/\b' . preg_quote( $search_term, '/' ) . '\b/i', $searchable );
		$sku_match  = '' !== $search_term && false !== strpos( $sku, $search_term );
		if ( ! $name_match && ! $sku_match ) {
			return false;
		}
	}
	return true;
}

function hfc_fast_order_search_categories_match( array $data, string $term ): bool {
	$categories = array_values( array_filter( array_map( 'strval', $data['categories'] ?? array() ) ) );
	$category_text = implode( ' ', $categories );
	$rules = array(
		'drop rod' => '/\bdrop\s+rod(?:s)?\b/',
		'wall fan' => '/\bwall\s+fan(?:s)?\b/',
		'hugger' => '/\b(?:flush\s*\/\s*hugger|flush\s+mount|low[\s-]+profile|hugger(?:\s+fan)?s?)\b/',
		'control'  => '/\bcontrol(?:s)?\b/',
	);
	foreach ( $rules as $phrase => $pattern ) {
		$phrase_pattern = 'control' === $phrase ? 'controls?' : preg_quote( $phrase, '/' );
		$selected = preg_match( '/(?:^|\s)' . $phrase_pattern . '(?:\s|$)/i', $term );
		$search_text = $category_text;
		if ( 'hugger' === $phrase ) {
			$search_text .= ' ' . (string) ( $data['name'] ?? '' ) . ' ' . (string) ( $data['full'] ?? '' ) . ' ' . (string) ( $data['sku'] ?? '' );
		}
		if ( $selected && 1 !== preg_match( $pattern, $search_text ) ) {
			return false;
		}
	}
	return true;
}

function hfc_fast_order_is_accessory_search_product( array $data ): bool {
	$searchable = implode( ' ', array(
		(string) ( $data['name'] ?? '' ),
		(string) ( $data['full'] ?? '' ),
		(string) ( $data['sku'] ?? '' ),
	) );
	return 1 === preg_match( '/\b(?:drop\s*rod|extension\s+rod|wall\s+control|remote\s+control|receiver|downrod)\b/i', $searchable );
}

function hfc_fast_order_sku_family_key( array $data ): string {
	$sku = strtoupper( (string) ( $data['sku'] ?? '' ) );
	$sku = preg_replace( '/NON[\s-]*LED|NLED|LED/i', '', $sku );
	return (string) preg_replace( '/[^A-Z0-9]/', '', (string) $sku );
}

function hfc_fast_order_invalidate_product_search_cache(): void {
	$version = absint( get_option( 'hfc_fast_order_search_cache_version', 1 ) );
	update_option( 'hfc_fast_order_search_cache_version', $version + 1, false );
}

function hfc_fast_order_full_product_search( string $term ): array {
	$data_store = WC_Data_Store::load( 'product' );
	$ids        = $data_store->search_products( $term, '', true, false );
	$results    = array();
	$seen       = array();
	foreach ( $ids as $id ) {
		$product = wc_get_product( $id );
		$matched_ids = array( $id );
		if ( $product && $product->is_type( 'variable' ) ) {
			$matched_ids = $product->get_children();
		} elseif ( $product && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$matched_ids = $parent && $parent->is_type( 'variable' ) ? $parent->get_children() : $matched_ids;
		}
		foreach ( array_unique( array_map( 'absint', $matched_ids ) ) as $matched_id ) {
			$addable = hfc_fast_order_product( $matched_id );
			if ( ! $addable || isset( $seen[ $matched_id ] ) ) {
				continue;
			}
			$seen[ $matched_id ] = true;
			$results[] = hfc_fast_order_product_data( $addable );
		}
	}
	return $results;
}

function hfc_fast_order_merge_product_data( array $candidates ): array {
	$merged = array();
	foreach ( $candidates as $candidate ) {
		$id = absint( $candidate['id'] ?? 0 );
		if ( $id ) {
			$merged[ $id ] = $candidate;
		}
	}
	return array_values( $merged );
}

function hfc_fast_order_search_family_candidates( string $term ): array {
	$broad_term = hfc_fast_order_broad_search_term( $term );
	$broad_term = trim( (string) preg_replace( '/\b(?:drop\s+rod|wall\s+fan|hugger|controls?|fan)\b/i', ' ', $broad_term ) );
	$broad_term = trim( (string) preg_replace( '/\s+/', ' ', $broad_term ) );
	$search_terms = '' === $broad_term ? array() : array( $broad_term );
	if ( preg_match( '/\bzephyr\b/i', $term ) ) {
		$search_terms[] = 'HENZ';
	}
	$candidates = array();
	foreach ( array_unique( $search_terms ) as $search_term ) {
		$candidates = array_merge( $candidates, hfc_fast_order_full_product_search( $search_term ) );
	}
	return hfc_fast_order_merge_product_data( $candidates );
}

foreach ( array(
	'woocommerce_after_product_object_save',
	'woocommerce_delete_product',
	'woocommerce_delete_product_variation',
	'woocommerce_trash_product',
	'woocommerce_trash_product_variation',
) as $hook ) {
	add_action( $hook, 'hfc_fast_order_invalidate_product_search_cache', 10, 0 );
}

foreach ( array(
	'create_product_tag',
	'edited_product_tag',
	'delete_product_tag',
	'create_product_cat',
	'edited_product_cat',
	'delete_product_cat',
) as $hook ) {
	add_action( $hook, 'hfc_fast_order_invalidate_product_search_cache', 10, 0 );
}

add_action(
	'set_object_terms',
	static function ( $object_id, $terms, $term_taxonomy_ids, $taxonomy ): void {
		if ( in_array( $taxonomy, array( 'product_tag', 'product_cat' ), true ) ) {
			hfc_fast_order_invalidate_product_search_cache();
		}
	},
	10,
	4
);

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
				'address_2'  => $c->get_billing_address_2(),
				'city'       => $c->get_billing_city(),
				'postcode'   => $c->get_billing_postcode(),
				'country'    => $c->get_billing_country(),
				'state'      => $c->get_billing_state(),
			);
		}
	}
	wp_send_json_success( $out );
} );

function hfc_fast_order_loadable( $order ): bool {
	return $order instanceof WC_Order
		&& ! $order->is_paid()
		&& ! in_array( $order->get_status(), array( 'processing', 'completed', 'cancelled', 'refunded' ), true );
}

add_action( 'wp_ajax_hfc_fast_order_search', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$term = isset( $_GET['term'] ) && is_string( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
	$out  = array();
	if ( strlen( $term ) >= 2 ) {
		for ( $page = 1; $page <= 5 && count( $out ) < 10; $page++ ) {
			$orders = wc_get_orders(
				array(
					'limit'   => 100,
					'paged'   => $page,
					's'       => $term,
					'status'  => array_keys( wc_get_order_statuses() ),
					'orderby' => 'date',
					'order'   => 'DESC',
				)
			);
			foreach ( $orders as $order ) {
				$first_name = (string) $order->get_billing_first_name();
				$last_name  = (string) $order->get_billing_last_name();
				$full_name  = trim( $first_name . ' ' . $last_name );
				if ( false === stripos( $first_name, $term ) && false === stripos( $last_name, $term ) && false === stripos( $full_name, $term ) ) {
					continue;
				}
				$date = $order->get_date_created();
				$out[] = array(
					'id'     => $order->get_id(),
					'number' => $order->get_order_number(),
					'label'  => trim( $full_name . ' — Order #' . $order->get_order_number() . ' (' . wc_get_order_status_name( $order->get_status() ) . ')' . ( $date ? ' — ' . $date->date_i18n( (string) get_option( 'date_format' ) ) : '' ) . ' — ' . hfc_fast_order_money( $order->get_total() ) ),
				);
				if ( count( $out ) >= 10 ) {
					break;
				}
			}
			if ( count( $orders ) < 100 ) {
				break;
			}
		}
	}
	wp_send_json_success( $out );
} );

add_action( 'wp_ajax_hfc_fast_order_load', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$number = isset( $_GET['order_number'] ) && is_string( $_GET['order_number'] ) ? sanitize_text_field( wp_unslash( $_GET['order_number'] ) ) : '';
	$load_as_template = isset( $_GET['load_as_template'] ) && is_string( $_GET['load_as_template'] ) && '1' === sanitize_key( wp_unslash( $_GET['load_as_template'] ) );
	$order  = ctype_digit( $number ) ? wc_get_order( absint( $number ) ) : false;
	if ( $order && (string) $order->get_order_number() !== $number ) {
		$order = false;
	}
	if ( ! $order ) {
		foreach ( wc_get_orders( array( 'limit' => 20, 's' => $number, 'orderby' => 'date', 'order' => 'DESC' ) ) as $candidate ) {
			if ( (string) $candidate->get_order_number() === $number ) {
				$order = $candidate;
				break;
			}
		}
	}
	if ( ! $order ) {
		wp_send_json_error( 'Order not found.' );
	}
	$updateable = hfc_fast_order_loadable( $order );
	if ( ! $updateable && ! $load_as_template ) {
		wp_send_json_error( 'Only unpaid orders can be amended.' );
	}

	$items    = array();
	$custom   = array();
	$discount = 0.0;
	$seen_products = array();
	foreach ( $order->get_items( 'line_item' ) as $line ) {
		$quantity = max( 1, (int) $line->get_quantity() );
		$subtotal = (float) $line->get_subtotal();
		$line_discount = max( 0, (float) $line->get_meta( '_hfc_line_discount' ) );
		$unit     = wc_prices_include_tax()
			? ( $subtotal + (float) $line->get_subtotal_tax() ) / $quantity
			: $subtotal / $quantity;
		$custom_id = $line->get_meta( '_hfc_custom' );
		$product   = $custom_id === '' ? wc_get_product( $line->get_variation_id() ?: $line->get_product_id() ) : false;
		$product   = $product && in_array( $product->get_type(), array( 'simple', 'variation' ), true ) ? $product : false;
		$product_key = $product ? $product->get_id() : 0;
		$formatted_price = wc_format_decimal( $unit, wc_get_price_decimals() );
		$formatted_discount = wc_format_decimal( $line_discount, wc_get_price_decimals() );
		if ( $product ) {
			if ( isset( $seen_products[ $product_key ] ) ) {
				$item_index = $seen_products[ $product_key ];
				$existing_item = $items[ $item_index ];
				if ( $existing_item['price'] !== $formatted_price || $existing_item['discount'] !== $formatted_discount ) {
					wp_send_json_error( 'This order contains duplicate product lines with different prices and cannot be amended here.' );
				}
				$items[ $item_index ]['quantity'] += $quantity;
				continue;
			}
			$seen_products[ $product_key ] = count( $items );
			$items[] = array(
				'product'      => hfc_fast_order_product_data( $product ),
				'quantity'     => $quantity,
				'price'        => $formatted_price,
				'discount'     => $formatted_discount,
				'discountType' => 'fixed',
			);
			continue;
		}
		$custom[] = array(
			'type'          => 'product',
			'name'          => $line->get_name(),
			'amount'        => wc_format_decimal( $subtotal / $quantity, wc_get_price_decimals() ),
			'qty'           => $quantity,
			'taxable'       => 'none' !== $line->get_tax_status() && 'zero-rate' !== $line->get_tax_class(),
			'discount'      => wc_format_decimal( $line_discount, wc_get_price_decimals() ),
			'discount_type' => 'fixed',
		);
	}
	foreach ( $order->get_fees() as $fee ) {
		if ( $fee->get_meta( '_hfc_discount' ) ) {
			continue;
		}
		$custom[] = array(
			'type'          => 'fee',
			'name'          => $fee->get_name(),
			'amount'        => wc_format_decimal( $fee->get_total(), wc_get_price_decimals() ),
			'qty'           => 1,
			'taxable'       => 'none' !== $fee->get_tax_status(),
			'discount'      => '0',
			'discount_type' => 'fixed',
		);
	}

	$billing  = $order->get_address( 'billing' );
	$shipping = $order->get_address( 'shipping' );
	$ship_different = ! empty( array_diff_assoc(
		array_intersect_key( $shipping, array_flip( array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'postcode', 'country', 'state' ) ) ),
		array_intersect_key( $billing, array_flip( array_keys( $shipping ) ) )
	) );
	$shipping_items = $order->get_shipping_methods();
	$shipping_item  = $shipping_items ? reset( $shipping_items ) : false;
	$shipping_choice = 'none';
	$shipping_manual = 0.0;
	if ( $shipping_item ) {
		$shipping_manual = (float) $shipping_item->get_total();
		if ( 'hfc_manual_shipping' === $shipping_item->get_method_id() ) {
			$shipping_choice = 'manual';
		} elseif ( 'hfc_free_shipping' !== $shipping_item->get_method_id() ) {
			$shipping_choice = $shipping_item->get_method_id() . ':' . $shipping_item->get_instance_id();
		}
	}
	foreach ( $order->get_fees() as $fee ) {
		if ( $fee->get_meta( '_hfc_discount' ) ) {
			$discount += abs( (float) $fee->get_total() );
		}
	}
	wp_send_json_success( array(
		'id'             => $order->get_id(),
		'number'         => $order->get_order_number(),
		'updateable'     => $updateable,
		'customer_id'    => $order->get_customer_id(),
		'billing'        => $billing,
		'shipping'       => $shipping,
		'ship_different' => $ship_different,
		'customer_note'  => $order->get_customer_note(),
		'items'          => $items,
		'custom'         => $custom,
		'coupons'        => implode( ', ', $order->get_coupon_codes() ),
		'discount'       => wc_format_decimal( $discount, wc_get_price_decimals() ),
		'discount_type'  => 'fixed',
		'shipping_choice' => $shipping_choice,
		'shipping_manual' => wc_format_decimal( $shipping_manual, wc_get_price_decimals() ),
	) );
} );

function hfc_fast_order_ideal_postcodes_key(): string {
	if ( hfc_fast_order_has_ideal_postcodes_constant() ) {
		return trim( HFC_IDEAL_POSTCODES_KEY );
	}
	$key = get_option( 'hfc_ideal_postcodes_api_key', 'ak_test' );
	return is_string( $key ) ? trim( $key ) : '';
}

function hfc_fast_order_normalize_postcode( string $postcode ): string {
	$clean = strtoupper( (string) preg_replace( '/\s+/', '', sanitize_text_field( $postcode ) ) );
	if ( ! preg_match( '/^(?:GIR0AA|[A-Z]{1,2}\d[A-Z\d]?\d[A-Z]{2})$/', $clean ) ) {
		return '';
	}
	return substr( $clean, 0, -3 ) . ' ' . substr( $clean, -3 );
}

add_action( 'wp_ajax_hfc_ideal_postcode_lookup', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$postcode = isset( $_POST['postcode'] ) && is_string( $_POST['postcode'] ) ? hfc_fast_order_normalize_postcode( wp_unslash( $_POST['postcode'] ) ) : '';
	if ( '' === $postcode ) {
		wp_send_json_error( 'Enter a valid UK postcode.' );
	}
	$clean_postcode = str_replace( ' ', '', $postcode );
	$transient_key  = 'hfc_idp_' . $clean_postcode;
	$cached         = get_transient( $transient_key );
	if ( is_array( $cached ) ) {
		wp_send_json_success( $cached );
	}
	$key = hfc_fast_order_ideal_postcodes_key();
	if ( '' === $key ) {
		wp_send_json_error( 'The Ideal Postcodes API key is not configured.', 500 );
	}
	$response = wp_remote_get(
		add_query_arg(
			array( 'api_key' => $key ),
			'https://api.ideal-postcodes.co.uk/v1/postcodes/' . rawurlencode( $clean_postcode )
		),
		array(
			'timeout' => 6,
			'headers' => array( 'Accept' => 'application/json' ),
		)
	);
	if ( is_wp_error( $response ) ) {
		wp_send_json_error( 'The address lookup is currently unavailable.' );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$payload = json_decode( wp_remote_retrieve_body( $response ), true );
	$code    = is_array( $payload ) && isset( $payload['code'] ) ? (int) $payload['code'] : 0;
	if ( 404 === $status || 4040 === $code ) {
		wp_send_json_error( 'No addresses found.' );
	}
	if ( 200 !== $status || ! is_array( $payload ) || 2000 !== $code || ! isset( $payload['result'] ) || ! is_array( $payload['result'] ) ) {
		wp_send_json_error( 'The address lookup failed. Please check the postcode and API configuration.' );
	}
	$addresses = array();
	foreach ( $payload['result'] as $address ) {
		if ( ! is_array( $address ) ) {
			continue;
		}
		$line_1  = isset( $address['line_1'] ) ? sanitize_text_field( (string) $address['line_1'] ) : '';
		$line_2  = isset( $address['line_2'] ) ? sanitize_text_field( (string) $address['line_2'] ) : '';
		$line_3  = isset( $address['line_3'] ) ? sanitize_text_field( (string) $address['line_3'] ) : '';
		$city    = isset( $address['post_town'] ) ? sanitize_text_field( (string) $address['post_town'] ) : '';
		$county  = isset( $address['county'] ) ? sanitize_text_field( (string) $address['county'] ) : '';
		$result_pc = isset( $address['postcode'] ) ? hfc_fast_order_normalize_postcode( (string) $address['postcode'] ) : $postcode;
		$address_2 = implode( ', ', array_filter( array( $line_2, $line_3 ), 'strlen' ) );
		$label = implode( ', ', array_filter( array( $line_1, $line_2, $city ), 'strlen' ) );
		if ( '' !== $line_1 ) {
			$addresses[] = array(
				'label'     => $label,
				'address_1' => $line_1,
				'address_2' => $address_2,
				'city'      => $city,
				'county'    => $county,
				'postcode'  => $result_pc ? $result_pc : $postcode,
			);
		}
	}
	if ( ! $addresses ) {
		wp_send_json_error( 'No addresses found.' );
	}
	set_transient( $transient_key, $addresses, 30 * DAY_IN_SECONDS );
	wp_send_json_success( $addresses );
} );

add_action( 'wp_ajax_hfc_fast_order_products', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$term = isset( $_GET['term'] ) && is_string( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
	$mode = isset( $_GET['mode'] ) && is_string( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'fast';
	$mode = 'full' === $mode ? 'full' : 'fast';
	$cache_key = '';
	if ( '' !== $term ) {
		$cache_version = absint( get_option( 'hfc_fast_order_search_cache_version', 1 ) );
		$cache_key     = 'hfc_product_search_v63_' . $mode . '_' . md5( $term . '|' . $cache_version );
		$cached        = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached );
		}
	}
	if ( hfc_fast_order_is_sku_query( $term ) ) {
		$sku_results = array_values( array_filter(
			hfc_fast_order_search_catalog(),
			static fn( array $data ): bool => ! hfc_fast_order_is_excluded_search_product( $data )
				&& hfc_fast_order_sku_query_matches( $data, $term )
		) );
		$results = 'full' === $mode ? $sku_results : array_slice( $sku_results, 0, 20 );
		if ( '' !== $cache_key ) {
			set_transient( $cache_key, $results, 10 * MINUTE_IN_SECONDS );
		}
		wp_send_json_success( $results );
	}
	$candidates = array();
	if ( 'full' === $mode ) {
		$candidates = '' === $term ? array() : hfc_fast_order_search_catalog();
	} elseif ( '' === $term ) {
		$popular = get_option( 'hfc_fast_order_popular', array() );
		$ids     = is_array( $popular ) ? array_keys( $popular ) : array();
		foreach ( $ids as $id ) {
			$product = hfc_fast_order_product( $id );
			if ( $product ) {
				$candidates[] = hfc_fast_order_product_data( $product );
			}
		}
	} else {
		$candidates = hfc_fast_order_search_catalog();
		$candidates = hfc_fast_order_merge_product_data(
			array_merge( $candidates, hfc_fast_order_search_family_candidates( $term ) )
		);
	}
	if ( 1 === preg_match( '/\b(?:zephyr|henz)\b/i', $term ) ) {
		$candidates = hfc_fast_order_merge_product_data(
			array_merge( $candidates, hfc_fast_order_full_product_search( 'HENZ' ) )
		);
	}
	$results = array();
	$matched_family_keys = array();
	$matched_family_ids  = array();
	$led_requested = 0 !== preg_match( '/\bLED\b/i', $term )
		&& 0 === preg_match( '/\bnon[\s-]*led\b|\bno[\s-]*light\b|\bnled\b/i', $term );
	$led_filter_requested = 'fast' === $mode
		|| $led_requested
		|| 0 !== preg_match( '/\bnon[\s-]*led\b|\bno[\s-]*light\b|\bnled\b/i', $term );
	foreach ( $candidates as $data ) {
		$data['is_led'] = ! empty( $data['is_led'] ) || hfc_fast_order_is_led_search_product( $data );
		$data['search_type'] = hfc_fast_order_search_product_type( $data );
		$is_excluded = hfc_fast_order_is_excluded_search_product( $data );
		$matches_search = ! $is_excluded
			&& hfc_fast_order_search_data_matches( $data, $term, 'full' === $mode )
			&& hfc_fast_order_search_type_matches( $data, $term )
			&& ( ! $led_filter_requested || hfc_fast_order_search_led_matches( $data, $led_requested ) );
		if ( $matches_search ) {
			$family_key = hfc_fast_order_sku_family_key( $data );
			if ( '' !== $family_key ) {
				$matched_family_keys[ $family_key ] = true;
			}
			$family_id = absint( $data['family_id'] ?? 0 );
			if ( $family_id ) {
				$matched_family_ids[ $family_id ] = true;
			}
			$results[] = $data;
		}
	}
	$seen_ids = array_fill_keys( array_map( 'absint', array_column( $results, 'id' ) ), true );
	foreach ( $candidates as $data ) {
		$id = absint( $data['id'] ?? 0 );
		$family_key = hfc_fast_order_sku_family_key( $data );
		$family_id = absint( $data['family_id'] ?? 0 );
		$sku_family_matches = '' !== $family_key && isset( $matched_family_keys[ $family_key ] );
		$product_family_matches = 0 !== $family_id && isset( $matched_family_ids[ $family_id ] );
		if ( isset( $seen_ids[ $id ] ) || ( ! $sku_family_matches && ! $product_family_matches ) ) {
			continue;
		}
		$is_excluded = hfc_fast_order_is_excluded_search_product( $data );
		$data['is_led'] = ! empty( $data['is_led'] ) || hfc_fast_order_is_led_search_product( $data );
		if ( ! $is_excluded
			&& hfc_fast_order_search_data_matches( $data, $term, 'full' === $mode )
			&& hfc_fast_order_search_type_matches( $data, $term )
			&& ( ! $led_filter_requested || hfc_fast_order_search_led_matches( $data, $led_requested ) ) ) {
			$results[] = $data;
			$seen_ids[ $id ] = true;
		}
	}
	if ( '' !== $term && 1 !== preg_match( '/\bLED\b/i', $term ) ) {
		$led_results     = array();
		$non_led_results = array();
		foreach ( $results as $result ) {
			if ( $result['is_led'] ) {
				$led_results[] = $result;
			} else {
				$non_led_results[] = $result;
			}
		}
		$results = array_merge( $non_led_results, $led_results );
	}
	if ( 'full' !== $mode ) {
		$results = array_slice( $results, 0, 20 );
	}
	if ( '' !== $cache_key ) {
		set_transient( $cache_key, $results, 10 * MINUTE_IN_SECONDS );
	}
	wp_send_json_success( $results );
} );

function hfc_fast_order_money( $amount ) {
	return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
}

function hfc_fast_order_text( $key, $multiline = false ) {
	if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
		return '';
	}
	$value = wp_unslash( $_POST[ $key ] );
	return $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
}

function hfc_fast_order_amount( $key ) {
	$value = hfc_fast_order_text( $key );
	if ( '' === $value ) {
		return 0.0;
	}
	if ( ! preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/', $value ) ) {
		throw new Exception( 'Invalid amount entered.' );
	}
	return (float) $value;
}

function hfc_fast_order_parse( $strict, $amend_order_id = null ) {
	$fields = array();
	foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'address_1', 'address_2', 'city', 'postcode', 'country', 'state' ) as $key ) {
		$fields[ $key ] = hfc_fast_order_text( $key );
	}
	$fields['country'] = strtoupper( $fields['country'] );
	$fields['state']   = strtoupper( $fields['state'] );
	$countries         = WC()->countries->get_countries();
	if ( $strict && ( ! $fields['first_name'] || ! $fields['last_name'] || ! is_email( $fields['email'] ) || ! isset( $countries[ $fields['country'] ] ) ) ) {
		throw new Exception( 'Please provide a name, valid email and country. Use your browser’s Back button to correct the order.' );
	}
	if ( ! isset( $countries[ $fields['country'] ] ) ) {
		$fields['country'] = WC()->countries->get_base_country();
	}
	$ship = array_diff_key( $fields, array_flip( array( 'email', 'phone' ) ) );
	if ( '1' === hfc_fast_order_text( 'ship_different' ) ) {
		foreach ( array_keys( $ship ) as $key ) {
			$ship[ $key ] = hfc_fast_order_text( 'ship_' . $key );
		}
		$ship['country'] = strtoupper( $ship['country'] );
		$ship['state']   = strtoupper( $ship['state'] );
		if ( $strict && ( ! $ship['first_name'] || ! $ship['last_name'] || ! isset( $countries[ $ship['country'] ] ) ) ) {
			throw new Exception( 'Please provide a shipping name and country. Use your browser’s Back button to correct the order.' );
		}
		if ( ! isset( $countries[ $ship['country'] ] ) ) {
			$ship['country'] = $fields['country'];
		}
	}
	$customer_id = absint( hfc_fast_order_text( 'customer_id' ) );
	if ( $customer_id && ! get_userdata( $customer_id ) ) {
		throw new Exception( 'The selected customer does not exist.' );
	}
	$raw_items = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : array();
	$raw_prices = isset( $_POST['item_prices'] ) && is_array( $_POST['item_prices'] ) ? wp_unslash( $_POST['item_prices'] ) : array();
	$raw_discounts = isset( $_POST['item_discounts'] ) && is_array( $_POST['item_discounts'] ) ? wp_unslash( $_POST['item_discounts'] ) : array();
	$raw_discount_types = isset( $_POST['item_discount_types'] ) && is_array( $_POST['item_discount_types'] ) ? wp_unslash( $_POST['item_discount_types'] ) : array();
	$raw_custom = isset( $_POST['custom'] ) && is_array( $_POST['custom'] ) ? wp_unslash( $_POST['custom'] ) : array();
	if ( ( ! $raw_items && ! $raw_custom ) || count( $raw_items ) > 100 || count( $raw_custom ) > 50 ) {
		throw new Exception( 'Please add at least one product, custom product or fee.' );
	}
	$custom = array();
	foreach ( $raw_custom as $index => $line ) {
		if ( ! ctype_digit( (string) $index ) || ! is_array( $line ) ) {
			throw new Exception( 'Invalid custom line.' );
		}
		$type   = isset( $line['type'] ) && 'fee' === $line['type'] ? 'fee' : 'product';
		$name   = isset( $line['name'] ) && is_string( $line['name'] ) ? sanitize_text_field( $line['name'] ) : '';
		$amount = isset( $line['amount'] ) && is_string( $line['amount'] ) ? $line['amount'] : '';
		$qty    = isset( $line['qty'] ) && is_string( $line['qty'] ) ? $line['qty'] : '1';
		$discount = isset( $line['discount'] ) && is_string( $line['discount'] ) && '' !== $line['discount'] ? $line['discount'] : '0';
		$discount_type = isset( $line['discount_type'] ) && 'percent' === $line['discount_type'] ? 'percent' : 'fixed';
		$valid_amount = 'fee' === $type
			? preg_match( '/^-?\d{1,8}(?:\.\d{1,2})?$/', $amount ) && 0.0 !== (float) $amount
			: preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/', $amount ) && (float) $amount > 0;
		if ( '' === $name || strlen( $name ) > 200 || ! $valid_amount || ! ctype_digit( $qty ) || (int) $qty < 1 || (int) $qty > 10000 || ! preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/', $discount ) || ( 'percent' === $discount_type && (float) $discount > 100 ) ) {
			throw new Exception( 'A custom product or fee needs a name, a positive amount and a valid quantity.' );
		}
		if ( 'product' === $type && 'fixed' === $discount_type && (float) $discount > (float) $amount * (int) $qty ) {
			throw new Exception( 'A fixed discount cannot exceed the custom product line total.' );
		}
		$custom[ (int) $index ] = array(
			'type'    => $type,
			'name'    => $name,
			'amount'  => (float) $amount,
			'qty'     => 'fee' === $type ? 1 : (int) $qty,
			'taxable' => ! empty( $line['taxable'] ),
			'discount' => 'fee' === $type ? 0.0 : (float) $discount,
			'discount_type' => $discount_type,
		);
	}
	$items     = array();
	$quantities = array();
	$amend_order_id = absint( null === $amend_order_id ? hfc_fast_order_text( 'amend_order_id' ) : $amend_order_id );
	$amend_order = $amend_order_id ? wc_get_order( $amend_order_id ) : false;
	$is_amendment = $amend_order instanceof WC_Order;
	$decimals   = wc_get_price_decimals();
	$price_pattern = 0 === $decimals
		? '/^\d{1,8}$/'
		: '/^\d{1,8}(?:\.\d{1,' . $decimals . '})?$/';
	foreach ( $raw_items as $id => $quantity ) {
		if ( ! ctype_digit( (string) $id ) || ! is_string( $quantity ) || ! ctype_digit( $quantity ) || (int) $quantity < 1 || (int) $quantity > 10000 ) {
			throw new Exception( 'Invalid product or quantity.' );
		}
		$product = false;
		if ( $is_amendment ) {
			$product = wc_get_product( (int) $id );
			$product = $product && in_array( $product->get_type(), array( 'simple', 'variation' ), true ) ? $product : false;
		} else {
			$product = hfc_fast_order_product( (int) $id );
		}
		$quantity = (int) $quantity;
		$price    = isset( $raw_prices[ $id ] ) && is_string( $raw_prices[ $id ] ) ? $raw_prices[ $id ] : '';
		$discount = isset( $raw_discounts[ $id ] ) && is_string( $raw_discounts[ $id ] ) && '' !== $raw_discounts[ $id ] ? $raw_discounts[ $id ] : '0';
		$discount_type = isset( $raw_discount_types[ $id ] ) && 'percent' === $raw_discount_types[ $id ] ? 'percent' : 'fixed';
		if ( ! preg_match( $price_pattern, $price ) || ! preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/', $discount ) || ( 'percent' === $discount_type && (float) $discount > 100 ) ) {
			throw new Exception( 'Enter a valid product price and discount. Percentage discounts cannot exceed 100.' );
		}
		if ( ! $product || ( $product->is_sold_individually() && 1 !== $quantity ) ) {
			throw new Exception( 'A product is unavailable or the requested quantity cannot be purchased.' );
		}
		if ( ! $is_amendment ) {
			$stock_id                = $product->get_stock_managed_by_id();
			$quantities[ $stock_id ] = ( isset( $quantities[ $stock_id ] ) ? $quantities[ $stock_id ] : 0 ) + $quantity;
		}
		$items[]                 = array( $product, $quantity, (float) $discount, $discount_type, (float) $price );
	}
	if ( ! $is_amendment ) {
		foreach ( $items as $item ) {
			$product = $item[0];
			$stock_id = $product->get_stock_managed_by_id();
			if ( $product->managing_stock() && ! $product->backorders_allowed() && ! $product->has_enough_stock( $quantities[ $stock_id ] + wc_get_held_stock_quantity( $product ) ) ) {
				throw new Exception( 'The combined quantity exceeds available stock.' );
			}
		}
	}
	$coupons = array();
	foreach ( preg_split( '/[\s,]+/', hfc_fast_order_text( 'coupons' ), -1, PREG_SPLIT_NO_EMPTY ) as $code ) {
		$coupons[ wc_format_coupon_code( $code ) ] = true;
	}
	$discount_type = 'percent' === hfc_fast_order_text( 'discount_type' ) ? 'percent' : 'fixed';
	$discount      = hfc_fast_order_amount( 'discount_amount' );
	if ( 'percent' === $discount_type && $discount > 100 ) {
		throw new Exception( 'A percentage discount cannot exceed 100.' );
	}
	return array(
		'fields'          => $fields,
		'ship'            => $ship,
		'customer_id'     => $customer_id,
		'items'           => $items,
		'custom'          => $custom,
		'coupons'         => array_slice( array_keys( $coupons ), 0, 10 ),
		'discount_type'   => $discount_type,
		'discount'        => $discount,
		'shipping_choice' => '1' === hfc_fast_order_text( 'shipping_choice_touched' ) ? ( hfc_fast_order_text( 'shipping_choice' ) ? hfc_fast_order_text( 'shipping_choice' ) : hfc_fast_order_text( 'shipping_choice_fallback' ) ) : '',
		'shipping_manual' => hfc_fast_order_amount( 'shipping_manual' ),
		'customer_note'   => hfc_fast_order_text( 'customer_note', true ),
		'private_note'    => hfc_fast_order_text( 'private_note', true ),
		'ignore_stock'    => $is_amendment,
	);
}

// Shipping rates come from the store's configured shipping zones, via a temporary cart that is restored afterwards.
function hfc_fast_order_rates( $data ) {
	if ( ! function_exists( 'wc_load_cart' ) ) {
		return array();
	}
	wc_load_cart();
	$cart     = WC()->cart;
	$customer = WC()->customer;
	if ( ! $cart || ! $customer ) {
		return array();
	}
	$saved_contents = $cart->get_cart_contents();
	$saved_coupons  = $cart->get_applied_coupons();
	$rates          = array();
	$priced_products = array();
	$temporary_contents = array();
	try {
		$cart->empty_cart( false );
		$f = $data['fields'];
		$s = $data['ship'];
		$customer->set_shipping_location( $s['country'], $s['state'], $s['postcode'], $s['city'] );
		$customer->set_shipping_address_1( $s['address_1'] );
		$customer->set_billing_location( $f['country'], $f['state'], $f['postcode'], $f['city'] );
		foreach ( $data['items'] as $item ) {
			$product = $item[0];
			if ( ! empty( $data['ignore_stock'] ) ) {
				$product = clone $product;
				$product->set_price( $item[4] );
				$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
				$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
				$variation = $product->is_type( 'variation' ) ? $product->get_variation_attributes() : array();
				$cart_item_key = $cart->generate_cart_id( $product_id, $variation_id, $variation );
				$temporary_contents[ $cart_item_key ] = array(
					'key'          => $cart_item_key,
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
					'variation'    => $variation,
					'quantity'     => $item[1],
					'data'         => $product,
				);
				continue;
			}
			if ( $product->is_type( 'variation' ) ) {
				$cart_item_key = $cart->add_to_cart( $product->get_parent_id(), $item[1], $product->get_id(), $product->get_variation_attributes() );
			} else {
				$cart_item_key = $cart->add_to_cart( $product->get_id(), $item[1] );
			}
			if ( $cart_item_key ) {
				$cart_item = $cart->get_cart_item( $cart_item_key );
				if ( $cart_item && isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ) {
					$priced_products[] = array( $cart_item['data'], $cart_item['data']->get_price() );
					$cart_item['data']->set_price( $item[4] );
				}
			}
		}
		if ( ! empty( $data['ignore_stock'] ) ) {
			$cart->set_cart_contents( $temporary_contents );
		}
		foreach ( $data['coupons'] as $code ) {
			$cart->apply_coupon( $code );
		}
		$cart->calculate_totals();
		$chosen_methods = WC()->session ? WC()->session->get( 'chosen_shipping_methods', array() ) : array();
		foreach ( WC()->shipping()->get_packages() as $package_index => $package ) {
			foreach ( isset( $package['rates'] ) ? $package['rates'] : array() as $rate ) {
				$rates[ $rate->get_id() ] = array(
					'id'          => $rate->get_id(),
					'label'       => $rate->get_label(),
					'cost'        => (float) $rate->get_cost(),
					'method_id'   => $rate->get_method_id(),
					'instance_id' => $rate->get_instance_id(),
					'selected'    => isset( $chosen_methods[ $package_index ] ) && $chosen_methods[ $package_index ] === $rate->get_id(),
				);
			}
		}
	} catch ( Exception $exception ) {
		$rates = array();
	} finally {
		foreach ( $priced_products as $priced_product ) {
			$priced_product[0]->set_price( $priced_product[1] );
		}
		$cart->empty_cart( false );
		$cart->set_cart_contents( $saved_contents );
		$cart->set_applied_coupons( $saved_coupons );
		wc_clear_notices();
	}
	return $rates;
}

function hfc_fast_order_default_rate( $rates ) {
	foreach ( $rates as $rate_id => $rate ) {
		if ( ! empty( $rate['selected'] ) ) {
			return $rate_id;
		}
	}
	return $rates ? array_key_first( $rates ) : '';
}

function hfc_fast_order_line_discount_amount( $subtotal, $value, $type ): float {
	return 'percent' === $type ? round( (float) $subtotal * (float) $value / 100, wc_get_price_decimals() ) : (float) $value;
}

function hfc_fast_order_build( $order, $data, $rates, &$notices, $persist = true ) {
	$f = $data['fields'];
	$order->set_address( $f, 'billing' );
	$order->set_address( $data['ship'], 'shipping' );
	$order->set_customer_note( $data['customer_note'] );
	foreach ( $data['items'] as $item ) {
		$product = clone $item[0];
		$product->set_price( $item[4] );
		$item_id = $order->add_product( $product, $item[1] );
		if ( ! $item_id ) {
			throw new Exception( 'Could not add a product to the order.' );
		}
		$order_item = $order->get_item( $item_id );
		$subtotal = (float) wc_get_price_excluding_tax( $product, array( 'qty' => $item[1] ) );
		$order_item->set_subtotal( wc_format_decimal( $subtotal ) );
		$order_item->set_total( wc_format_decimal( $subtotal ) );
		if ( $item[2] > 0 ) {
			if ( 'fixed' === $item[3] && $item[2] > $subtotal ) {
				throw new Exception( 'A fixed discount cannot exceed the product line total.' );
			}
			$discount = hfc_fast_order_line_discount_amount( $subtotal, $item[2], $item[3] );
			$total = $subtotal - $discount;
			$order_item->set_total( wc_format_decimal( $total ) );
			$order_item->add_meta_data( '_hfc_line_discount', wc_format_decimal( $discount ) );
		}
	}
	foreach ( $data['custom'] as $index => $line ) {
		if ( 'fee' === $line['type'] ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( $line['name'] );
			$fee->set_tax_status( $line['taxable'] ? 'taxable' : 'none' );
			$fee->set_total( wc_format_decimal( $line['amount'] ) );
			$fee->add_meta_data( '_hfc_custom', $index );
			$order->add_item( $fee );
		} else {
			$product_item = new WC_Order_Item_Product();
			$product_item->set_name( $line['name'] );
			$product_item->set_quantity( $line['qty'] );
			$product_item->set_tax_class( $line['taxable'] ? '' : 'zero-rate' );
			$product_item->set_subtotal( wc_format_decimal( $line['amount'] * $line['qty'] ) );
			$subtotal = (float) $line['amount'] * $line['qty'];
			$discount = hfc_fast_order_line_discount_amount( $subtotal, $line['discount'], $line['discount_type'] );
			$total    = $subtotal - $discount;
			$product_item->set_total( wc_format_decimal( $total ) );
			$product_item->add_meta_data( '_hfc_custom', $index );
			$product_item->add_meta_data( '_hfc_line_discount', wc_format_decimal( $discount ) );
			$order->add_item( $product_item );
		}
	}
	$order->calculate_totals();
	foreach ( $data['coupons'] as $code ) {
		$result = $order->apply_coupon( $code );
		if ( is_wp_error( $result ) ) {
			$notices[] = $code . ': ' . wp_strip_all_tags( $result->get_error_message() );
		}
	}
	if ( $data['discount'] > 0 ) {
		$base   = max( 0, (float) $order->get_subtotal() - (float) $order->get_discount_total() );
		$amount = 'percent' === $data['discount_type'] ? round( $base * $data['discount'] / 100, wc_get_price_decimals() ) : $data['discount'];
		$amount = min( $amount, $base );
		if ( $amount > 0 ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'percent' === $data['discount_type'] ? 'Discount (' . wc_format_decimal( $data['discount'] ) . '%)' : 'Discount' );
			$fee->set_tax_status( 'taxable' );
			$fee->set_total( -$amount );
			$fee->add_meta_data( '_hfc_discount', '1' );
			$order->add_item( $fee );
		}
	}
	$choice = $data['shipping_choice'];
	if ( '' === $choice && $rates ) {
		$choice = hfc_fast_order_default_rate( $rates );
	}
	$shipping_item = new WC_Order_Item_Shipping();
	if ( 'manual' === $choice ) {
		$shipping_item->set_method_title( 'Shipping' );
		$shipping_item->set_method_id( 'hfc_manual_shipping' );
		$shipping_item->set_total( wc_format_decimal( $data['shipping_manual'] ) );
	} elseif ( ! in_array( $choice, array( '', 'none' ), true ) ) {
		if ( ! isset( $rates[ $choice ] ) ) {
			$notices[] = 'The selected shipping method is no longer available.';
		} else {
			$rate = $rates[ $choice ];
			$shipping_item->set_method_title( $rate['label'] );
			$shipping_item->set_method_id( $rate['method_id'] );
			$shipping_item->set_instance_id( $rate['instance_id'] );
			$shipping_item->set_total( wc_format_decimal( $rate['cost'] ) );
		}
	} else {
		$shipping_item->set_method_title( 'Shipping' );
		$shipping_item->set_method_id( 'hfc_free_shipping' );
		$shipping_item->set_total( '0' );
	}
	$order->add_item( $shipping_item );
	if ( $persist ) {
		$shipping_item->set_order_id( $order->get_id() );
		$shipping_item->save();
	}
	$order->calculate_totals();
	if ( $persist ) {
		$order->save();
	}
}

add_action( 'wp_ajax_hfc_fast_order_preview', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	if ( empty( $_POST['items'] ) && empty( $_POST['custom'] ) ) {
		wp_send_json_success( array( 'empty' => true ) );
	}
	$order = false;
	$response = null;
	$error    = null;
	try {
		$data  = hfc_fast_order_parse( false );
		$rates = hfc_fast_order_rates( $data );
		$order = wc_create_order( array( 'status' => 'checkout-draft', 'created_via' => 'hfc-fast-orders-preview', 'customer_id' => $data['customer_id'] ) );
		if ( is_wp_error( $order ) ) {
			throw new Exception( $order->get_error_message() );
		}
		$notices = array();
		hfc_fast_order_build( $order, $data, $rates, $notices, false );
		$lines  = array();
		$custom = array();
		$catalog_discounts = array();
		foreach ( $data['items'] as $item ) {
			$catalog_discounts[ $item[0]->get_id() ] = array( $item[2], $item[3] );
		}
		foreach ( $order->get_items() as $line ) {
			$qty   = max( 1, $line->get_quantity() );
			$id    = (int) ( $line->get_variation_id() ? $line->get_variation_id() : $line->get_product_id() );
			$discount = 0.0;
			$custom_id = (int) $line->get_meta( '_hfc_custom' );
			if ( '' !== (string) $line->get_meta( '_hfc_custom' ) && isset( $data['custom'][ $custom_id ] ) ) {
				$custom_line = $data['custom'][ $custom_id ];
				$discount = hfc_fast_order_line_discount_amount( $line->get_subtotal(), $custom_line['discount'], $custom_line['discount_type'] );
			} elseif ( isset( $catalog_discounts[ $id ] ) ) {
				$discount = hfc_fast_order_line_discount_amount( $line->get_subtotal(), $catalog_discounts[ $id ][0], $catalog_discounts[ $id ][1] );
			}
			$entry = array(
				'price'    => hfc_fast_order_money( (float) $line->get_subtotal() / $qty ),
				'subtotal' => hfc_fast_order_money( $line->get_subtotal() ),
				'discount' => hfc_fast_order_money( $discount ),
				'total'    => hfc_fast_order_money( (float) $line->get_subtotal() - $discount ),
				'tax'      => hfc_fast_order_money( $line->get_total_tax() ),
				'gross'    => hfc_fast_order_money( (float) $line->get_total() + (float) $line->get_total_tax() ),
			);
			if ( '' !== (string) $line->get_meta( '_hfc_custom' ) ) {
				$custom[ $custom_id ] = $entry;
			} else {
				$lines[] = array( 'id' => $id ) + $entry;
			}
		}
		$fees      = 0.0;
		$fees_tax  = 0.0;
		$disc      = 0.0;
		$disc_tax  = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			if ( '' !== (string) $fee->get_meta( '_hfc_custom' ) ) {
				$entry = array(
					'price'    => hfc_fast_order_money( $fee->get_total() ),
					'subtotal' => hfc_fast_order_money( $fee->get_total() ),
					'discount' => '',
					'total'    => hfc_fast_order_money( $fee->get_total() ),
					'tax'      => hfc_fast_order_money( $fee->get_total_tax() ),
					'gross'    => hfc_fast_order_money( (float) $fee->get_total() + (float) $fee->get_total_tax() ),
				);
				$custom[ (int) $fee->get_meta( '_hfc_custom' ) ] = $entry;
				$fees     += (float) $fee->get_total();
				$fees_tax += (float) $fee->get_total_tax();
			} elseif ( $fee->get_meta( '_hfc_discount' ) ) {
				$disc     += abs( (float) $fee->get_total() );
				$disc_tax += abs( (float) $fee->get_total_tax() );
			}
		}
		$taxes = array();
		foreach ( $order->get_tax_totals() as $tax ) {
			$taxes[] = array( 'label' => $tax->label, 'amount' => hfc_fast_order_money( $tax->amount ) );
		}
		$count = 0;
		$gross = 0.0;
		foreach ( $order->get_items() as $line ) {
			$count += (int) $line->get_quantity();
			$gross += (float) $line->get_subtotal() + (float) $line->get_subtotal_tax();
		}
		$neg = function ( $amount ) {
			return $amount > 0 ? hfc_fast_order_money( -$amount ) : '';
		};
		$rate_list = array();
		foreach ( $rates as $rate ) {
			$rate_list[] = array( 'id' => $rate['id'], 'label' => $rate['label'] . ' — ' . hfc_fast_order_money( $rate['cost'] ) );
		}
		$classes = array();
		foreach ( $data['items'] as $item ) {
			$slug = $item[0]->get_shipping_class();
			if ( $slug ) {
				$term = get_term_by( 'slug', $slug, 'product_shipping_class' );
				$classes[ $slug ] = $term ? $term->name : $slug;
			}
		}
		$s    = $data['ship'];
		$zone = WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => array( 'country' => $s['country'], 'state' => $s['state'], 'postcode' => $s['postcode'], 'city' => $s['city'], 'address' => $s['address_1'] ) ) );
		$format_address = static function ( string $address ): string {
			$address = preg_replace( '/<br\s*\/?>/i', "\n", $address );
			return trim( html_entity_decode( wp_strip_all_tags( (string) $address ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
		};
		$response = array(
			'lines'       => $lines,
			'custom'      => $custom,
			'count'       => $count,
			'subtotal'    => hfc_fast_order_money( $order->get_subtotal() ),
			'subtotalInc' => hfc_fast_order_money( $gross ),
			'fees'        => 0.0 !== $fees ? hfc_fast_order_money( $fees ) : '',
			'feesTax'     => 0.0 !== $fees ? hfc_fast_order_money( $fees_tax ) : '',
			'feesInc'     => 0.0 !== $fees ? hfc_fast_order_money( $fees + $fees_tax ) : '',
			'coupon'      => $neg( (float) $order->get_discount_total() ),
			'couponTax'   => $neg( (float) $order->get_discount_tax() ),
			'couponInc'   => $neg( (float) $order->get_discount_total() + (float) $order->get_discount_tax() ),
			'discount'    => $neg( $disc ),
			'discountTax' => $neg( $disc_tax ),
			'discountAll' => $neg( (float) $order->get_discount_total() + $disc ),
			'discountInc' => $neg( $disc + $disc_tax ),
			'shipping'    => hfc_fast_order_money( $order->get_shipping_total() ),
			'shippingTax' => hfc_fast_order_money( $order->get_shipping_tax() ),
			'shippingInc' => hfc_fast_order_money( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ),
			'taxes'       => $taxes,
			'taxTotal'    => hfc_fast_order_money( $order->get_total_tax() ),
			'totalEx'     => hfc_fast_order_money( (float) $order->get_total() - (float) $order->get_total_tax() ),
			'total'       => hfc_fast_order_money( $order->get_total() ),
			'rates'       => $rate_list,
			'shippingChoice' => '' === $data['shipping_choice'] ? hfc_fast_order_default_rate( $rates ) : $data['shipping_choice'],
			'zone'        => $zone ? $zone->get_zone_name() : '',
			'classes'     => array_values( $classes ),
			'notices'     => $notices,
			'billingAddress'  => $format_address( $order->get_formatted_billing_address() ),
			'shippingAddress' => $format_address( $order->get_formatted_shipping_address() ),
			'billingEmail'    => $order->get_billing_email(),
			'billingPhone'    => $order->get_billing_phone(),
		);
	} catch ( Exception $exception ) {
		$error = $exception->getMessage();
	} finally {
		if ( $order && ! is_wp_error( $order ) ) {
			$order->delete( true );
		}
	}
	if ( null !== $error ) {
		wp_send_json_error( $error );
	}
	wp_send_json_success( $response );
} );

function hfc_fast_order_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	echo '<div class="wrap"><h1 style="font-weight:700">Henley Fan Fast Order Entry</h1>';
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
		echo '<p><a href="' . esc_url( $order->get_edit_order_url() ) . '">View Order in WC</a></p></div>';
	}
	?>
	<style>
		#hfc-layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr) minmax(0,1fr);gap:20px;align-items:start;margin-top:15px}
		#hfc-layout .hfc-box{background:#fff;border:1px solid #c3c4c7;padding:12px 16px}
		#hfc-layout .hfc-box h2{margin:0 0 10px;font-size:14px}
		#hfc-layout> .hfc-box:first-child{display:contents}
		#hfc-search-column,#hfc-order-column,#hfc-notes-column{background:#fff;border:1px solid #c3c4c7;padding:12px 16px;min-width:0}
		#hfc-search-column{grid-column:1;grid-row:1}
		#hfc-notes-column{grid-column:3;grid-row:1}
		#hfc-order-column{grid-column:1/-1;grid-row:2}
		#hfc-side{grid-column:2;grid-row:1}
		#hfc-side input,#hfc-side select{box-sizing:border-box;width:100%;height:28px;min-height:28px;margin-bottom:3px;padding:2px 6px;line-height:22px}
		#hfc-side label{font-size:12px;line-height:1.3}
		#hfc-side h2{margin-bottom:4px}
		#hfc-side p{margin:2px 0}
		.hfc-address-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:2px 12px}
		.hfc-address-grid .hfc-field{min-width:0}
		.hfc-address-grid .hfc-field label{display:block}
		.hfc-address-grid .hfc-field input,.hfc-address-grid .hfc-field select{width:100%}
		#hfc-side input[type=checkbox]{appearance:none;width:16px!important;height:16px!important;min-height:16px!important;padding:0!important;margin:0 5px 0 0;border:1px solid #8c8f94;border-radius:0;background:#fff;vertical-align:middle}
		#hfc-side input[type=checkbox]:checked{appearance:auto}
		#hfc-customer-heading{display:flex;align-items:center;justify-content:space-between;gap:8px}
		#hfc-customer-heading button{flex:0 0 auto}
		.hfc-order-lookup{display:flex;align-items:center;gap:6px;margin:0 0 8px}
		.hfc-order-lookup input{flex:1 1 auto;min-width:0}
		.hfc-order-lookup .button{flex:0 0 auto}
		#hfc-actions{display:flex;flex-direction:column;gap:8px}
		#hfc-actions .hfc-action-row{display:flex;align-items:center;gap:6px;overflow-x:auto;white-space:nowrap}
		#hfc-actions .hfc-action-row .button{flex:0 0 auto;margin:0}
		#hfc-actions #hfc-view-order[aria-disabled=true]{color:#8c8f94;background:#f0f0f1;border-color:#c3c4c7;cursor:not-allowed;pointer-events:none}
		.hfc-postcode-lookup{display:flex;align-items:center;gap:6px}
		.hfc-postcode-lookup input{flex:1 1 auto;min-width:0;margin-bottom:0!important;background:#eaf4ff!important;border-color:#72aee6!important}
		.hfc-postcode-lookup .button{flex:0 0 auto}
		.hfc-postcode-lookup .hfc-clear-address{width:28px;padding:0;text-align:center}
		.hfc-search-area{width:50%}
		.hfc-postcode-results{max-height:180px;margin-bottom:3px;overflow-y:auto;border:1px solid #c3c4c7;border-top:0;background:#fff}
		.hfc-postcode-results:empty{display:none}
		.hfc-postcode-results .button{box-sizing:border-box;width:100%;margin:0;border:0;border-bottom:1px solid #dcdcde;border-radius:0;text-align:left;white-space:normal}
		.hfc-postcode-results .button:hover,.hfc-postcode-results .button:focus{background:#2271b1;color:#fff}
		.hfc-postcode-results .button.is-selected{background:#eaf4ff;color:#1d2327;border-left:3px solid #2271b1}
		.hfc-postcode-status:empty{display:none}
		#hfc-notes-column textarea{box-sizing:border-box;width:100%;min-height:120px;background:#f0f0f1;border:1px solid #c3c4c7}
		#hfc-items-table{width:100%;table-layout:fixed;border-collapse:collapse;margin-top:10px}
		#hfc-items-table th,#hfc-items-table td{text-align:left;padding:4px 8px;border-bottom:1px solid #eee}
		#hfc-items-table col:nth-child(2){width:165px}
		#hfc-items-table col:nth-child(3){width:85px}
		#hfc-items-table col:nth-child(4){width:75px}
		#hfc-items-table col:nth-child(5){width:105px}
		#hfc-items-table col:nth-child(6){width:105px}
		#hfc-items-table col:nth-child(7){width:105px}
		#hfc-items-table col:nth-child(8){width:90px}
		#hfc-items-table col:nth-child(9){width:115px}
		#hfc-items-table col:nth-child(10){width:48px}
		#hfc-items-table input[type=number]{width:52px}
		#hfc-items-table .hfc-price-input{width:76px!important}
		#hfc-items-table .hfc-custom-name-input{box-sizing:border-box;width:100%;min-width:150px}
		#hfc-items-table .hfc-line-discount{display:inline-flex;align-items:stretch;justify-content:flex-end;gap:6px}
		#hfc-items-table .hfc-line-discount label{display:inline-flex;cursor:pointer}
		#hfc-items-table .hfc-line-discount label:first-child span{border-radius:4px 0 0 4px}
		#hfc-items-table .hfc-line-discount label:nth-child(2){margin-left:-6px}
		#hfc-items-table .hfc-line-discount label:nth-child(2) span{border-radius:0 4px 4px 0}
		#hfc-items-table .hfc-line-discount label input{position:absolute;opacity:0;pointer-events:none}
		#hfc-items-table .hfc-line-discount label span{display:inline-flex;min-width:34px;height:24px;align-items:center;justify-content:center;border:1px solid #8c8f94;background:#fff;color:#2271b1;font-weight:600}
		#hfc-items-table .hfc-line-discount label input:checked+span{border-color:#2271b1;background:#2271b1;color:#fff}
		#hfc-items-table .hfc-line-discount label input:focus-visible+span{outline:2px solid #72aee6;outline-offset:1px}
		#hfc-items-table .hfc-discount-input{width:58px!important;height:24px;appearance:textfield;-moz-appearance:textfield}
		#hfc-items-table .hfc-discount-input::-webkit-inner-spin-button,#hfc-items-table .hfc-discount-input::-webkit-outer-spin-button{margin:0;appearance:none;-webkit-appearance:none}
		#hfc-items-table .hfc-line-gross{color:#646970;background:#f0f0f1}
		#hfc-items-table .hfc-remove-line{width:24px;min-width:24px;height:24px;padding:0!important;font-size:16px;line-height:22px;text-align:center}
		.hfc-custom-line{display:flex;align-items:center;gap:12px}
		.hfc-custom-line-icon{display:inline-flex;flex:0 0 48px;width:48px;height:48px;align-items:center;justify-content:center;border-radius:4px;background:#f0f0f1;color:#2271b1}
		.hfc-custom-line-icon svg{width:32px;height:32px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}
		.hfc-custom-line-icon.is-special{background:transparent}
		.hfc-custom-line-icon.is-special svg{width:46px;height:46px;stroke:none}
		#hfc-results .button,#hfc-customer-results .button,#hfc-order-results .button{display:block;margin-bottom:2px;text-align:left;height:auto;min-height:0;padding:1px 8px;line-height:1.7;font-size:13px;white-space:normal}
		#hfc-results{width:100%;max-height:248px;overflow-y:auto;box-sizing:border-box}
		#hfc-results .button{width:100%;box-sizing:border-box}
		#hfc-results .hfc-product-result-summary{display:block;font-weight:600;line-height:1.35}
		#hfc-results .hfc-product-result-name{display:block;color:#50575e;font-size:12px;line-height:1.35;margin-top:1px}
		#hfc-results .button:nth-child(even){background:#eaf4ff;border-color:#b8d8f0}
		#hfc-results .button:hover,#hfc-results .button:focus{background:#dbeeff;border-color:#2271b1;box-shadow:0 0 0 1px #2271b1;position:relative;z-index:1}
		#hfc-search-shortcuts{display:flex;flex-direction:column;gap:4px;margin-top:6px}
		#hfc-custom-add{min-height:28px;height:28px;margin:4px 0 0;padding:0 10px;line-height:26px;font-size:13px}
		.hfc-product-search{display:flex;align-items:center;gap:6px;width:100%}
		.hfc-product-search #hfc-search{flex:1 1 auto;min-width:0;width:auto}
		.hfc-product-search .button{flex:0 0 auto;margin:0}
		.hfc-search-shortcut-row{display:flex;gap:4px}
		.hfc-search-shortcut-row .button{flex:1 1 0;min-height:24px;margin:0;padding:0 5px;line-height:22px}
		.hfc-search-shortcut-row .button[aria-pressed=true]{background:#2271b1;border-color:#2271b1;color:#fff;box-shadow:none}
		.hfc-search-shortcut-row .hfc-search-row-clear{flex:0 0 28px;width:28px;padding:0;font-size:16px}
		#hfc-customer-results,#hfc-order-results{max-height:250px;overflow-y:auto;background:#fff;border:1px solid #c3c4c7;border-top:0;box-shadow:0 2px 6px rgba(0,0,0,.16)}
		#hfc-customer-results:empty,#hfc-order-results:empty{display:none;border:0;box-shadow:none}
		#hfc-customer-results .button,#hfc-order-results .button{width:100%;box-sizing:border-box;margin:0;border:0;border-bottom:1px solid #dcdcde;background:#fff;border-radius:0}
		#hfc-customer-results .button:hover,#hfc-customer-results .button:focus,#hfc-order-results .button:hover,#hfc-order-results .button:focus{background:#2271b1;color:#fff}
		#hfc-items-table thead th{background:#f6f7f7;line-height:1.25;white-space:normal!important}
		#hfc-items-table th:nth-child(n+2),#hfc-items-table td:nth-child(n+2){text-align:right;white-space:nowrap}
		#hfc-items-table tbody td:first-child{text-align:left;white-space:normal}
		#hfc-items-table tfoot th{text-align:right;font-weight:400;vertical-align:top;white-space:normal;padding-top:4px;padding-bottom:4px;line-height:1.25}
		#hfc-items-table tfoot td{vertical-align:top;padding-top:4px;padding-bottom:4px;line-height:1.25}
		#hfc-items-table tfoot td:nth-child(6){background:#f0f0f1;color:#646970}
		#hfc-items-table tfoot input[type=text],#hfc-items-table tfoot input[type=number]{box-sizing:border-box;width:110px;height:28px;min-height:28px;padding:2px 6px;line-height:22px}
		#hfc-items-table tbody input[type=number]{box-sizing:border-box;height:28px;min-height:28px;padding:2px 4px;line-height:22px}
		#hfc-items-table tfoot th label{display:inline-block}
		#hfc-discount-controls{display:flex;align-items:center;justify-content:flex-end;gap:8px}
		#hfc-discount-controls label{display:inline-flex;align-items:center;gap:4px;width:auto;margin:0;text-align:left}
		#hfc-discount-controls input[type=radio]{width:16px;min-width:16px;margin:0}
		#hfc-discount-controls input[type=number]{flex:0 0 110px;margin:0}
		#hfc-summary{box-sizing:border-box;display:flex;justify-content:flex-end;margin-top:6px;padding:4px 56px 4px 0}
		#hfc-summary table{width:240px;max-width:240px;min-width:240px;table-layout:fixed;margin:0;border-collapse:collapse}
		#hfc-summary th{width:130px;text-align:right;font-weight:400;padding:2px 12px;line-height:1.2}
		#hfc-summary td{width:110px;text-align:right;font-weight:700;padding:2px 8px 2px 0;min-width:110px;line-height:1.2;background:#f0f0f1;color:#646970}
		#hfc-summary tr:first-child th,#hfc-summary tr:first-child td{border-top:1px solid #8c8f94;border-bottom:1px solid #8c8f94;padding-top:4px;padding-bottom:4px}
		#hfc-summary tr.hfc-grand th,#hfc-summary tr.hfc-grand td{border-top:1px solid #8c8f94;border-bottom:3px double #1d2327;padding-top:6px;padding-bottom:4px;font-weight:700}
		#hfc-items-table tfoot #hfc-rates{padding-left:0;text-align:left;white-space:normal}
		#hfc-rates strong,#hfc-ship-info,#hfc-rate-list{display:block}
		#hfc-rates strong,#hfc-ship-info,#hfc-items-table #hfc-rates label{width:285px;margin-left:auto}
		#hfc-ship-info{text-align:left}
		#hfc-items-table #hfc-rates label{display:flex;align-items:center;justify-content:flex-start;gap:6px;min-height:24px;margin-top:1px;margin-bottom:1px;text-align:left;box-sizing:border-box}
		#hfc-items-table #hfc-rates .hfc-manual-shipping span{flex:0 0 auto;white-space:nowrap}
		#hfc-items-table #hfc-rates input[type=radio]{flex:0 0 auto;width:16px;min-width:16px;margin:0}
		#hfc-items-table #hfc-rates input[type=number]{flex:0 0 110px;width:110px;margin:0 0 0 4px}
		#hfc-rate-list{display:block}
		#hfc-ship-info{margin-bottom:6px;color:#646970}
		.hfc-notice{color:#b32d2e}
		@media(max-width:1100px){
			#hfc-layout{grid-template-columns:1fr 1fr}
			#hfc-search-column{grid-column:1;grid-row:1}
			#hfc-side{grid-column:2;grid-row:1}
			#hfc-notes-column{grid-column:1/-1;grid-row:2}
			#hfc-order-column{grid-column:1/-1;grid-row:3}
		}
		@media(max-width:720px){
			#hfc-layout{grid-template-columns:1fr}
			#hfc-search-column{grid-column:1;grid-row:1}
			#hfc-side{grid-column:1;grid-row:2}
			#hfc-notes-column{grid-column:1;grid-row:3}
			#hfc-order-column{grid-column:1;grid-row:4}
			.hfc-product-search{width:100%}
		}
	</style>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="hfc-fast-order-form">
		<input type="hidden" name="action" value="hfc_fast_order_create">
		<input type="hidden" name="amend_order_id" id="hfc-amend-order-id" value="0">
		<input type="hidden" name="customer_id" id="hfc-customer-id" value="0">
		<input type="hidden" name="shipping_choice_fallback" id="hfc-shipping-choice-fallback" value="">
		<input type="hidden" name="shipping_choice_touched" id="hfc-shipping-choice-touched" value="0">
		<?php wp_nonce_field( 'hfc_fast_order_create' ); ?>
		<div id="hfc-layout">
			<div class="hfc-box">
				<div id="hfc-search-column">
					<h2>Select Product details</h2>
					<div class="hfc-product-search">
						<input id="hfc-search" type="search" class="large-text" placeholder="Find products by name or SKU…" aria-label="Search by product name or SKU" autocomplete="off" aria-controls="hfc-results">
						<button type="button" class="button button-small" id="hfc-full-search" aria-label="Run a full WooCommerce product search" title="Search all WooCommerce product fields" disabled>Full WC search</button>
						<button type="button" class="button button-small" id="hfc-search-clear" aria-label="Clear product search">Clear</button>
					</div>
					<div id="hfc-search-shortcuts" aria-label="Product search shortcuts">
						<div class="hfc-search-shortcut-row">
							<button type="button" class="button button-small" data-hfc-search-term="Zephyr">Zephyr</button>
							<button type="button" class="button button-small" data-hfc-search-term="MrKen">MrKen</button>
							<button type="button" class="button button-small" data-hfc-search-term="Matthews">Matthews</button>
							<button type="button" class="button button-small" data-hfc-search-term="Casa">Casa</button>
							<button type="button" class="button button-small" data-hfc-search-term="Henley">Henley</button>
							<button type="button" class="button button-small" data-hfc-search-term="Hunter">Hunter</button>
							<button type="button" class="button button-small hfc-search-row-clear" data-hfc-search-row-clear aria-label="Clear brand selection" title="Clear brand selection">×</button>
						</div>
						<div class="hfc-search-shortcut-row">
							<button type="button" class="button button-small" data-hfc-search-term="Hugger">Hugger</button>
							<button type="button" class="button button-small" data-hfc-search-term="Fan">Fan</button>
							<button type="button" class="button button-small" data-hfc-search-term="Drop rod">Drop rod</button>
							<button type="button" class="button button-small" data-hfc-search-term="LED">LED</button>
							<button type="button" class="button button-small" data-hfc-search-term="wall fan">wall fan</button>
							<button type="button" class="button button-small" data-hfc-search-term="control">control</button>
							<button type="button" class="button button-small hfc-search-row-clear" data-hfc-search-row-clear aria-label="Clear product type selection" title="Clear product type selection">×</button>
						</div>
						<div class="hfc-search-shortcut-row">
							<button type="button" class="button button-small" data-hfc-search-term='12"'>12"</button>
							<button type="button" class="button button-small" data-hfc-search-term='24"'>24"</button>
							<button type="button" class="button button-small" data-hfc-search-term='30"'>30"</button>
							<button type="button" class="button button-small" data-hfc-search-term='36"'>36"</button>
							<button type="button" class="button button-small" data-hfc-search-term='40"'>40"</button>
							<button type="button" class="button button-small" data-hfc-search-term='42"'>42"</button>
							<button type="button" class="button button-small" data-hfc-search-term='48"'>48"</button>
							<button type="button" class="button button-small" data-hfc-search-term='52"'>52"</button>
							<button type="button" class="button button-small" data-hfc-search-term='60"'>60"</button>
							<button type="button" class="button button-small" data-hfc-search-term='72"'>72"</button>
							<button type="button" class="button button-small hfc-search-row-clear" data-hfc-search-row-clear aria-label="Clear blade size selection" title="Clear blade size selection">×</button>
						</div>
						<div class="hfc-search-shortcut-row">
							<button type="button" class="button button-small" data-hfc-search-term="Black">Black</button>
							<button type="button" class="button button-small" data-hfc-search-term="Chrome">Chrome</button>
							<button type="button" class="button button-small" data-hfc-search-term="White">White</button>
							<button type="button" class="button button-small" data-hfc-search-term="Brass">Brass</button>
							<button type="button" class="button button-small" data-hfc-search-term="Bronze">Bronze</button>
							<button type="button" class="button button-small hfc-search-row-clear" data-hfc-search-row-clear aria-label="Clear motor finish selection" title="Clear motor finish selection">×</button>
						</div>
						<div class="hfc-search-shortcut-row">
							<button type="button" class="button button-small" data-hfc-search-term="Black">Black</button>
							<button type="button" class="button button-small" data-hfc-search-term="Walnut">Walnut</button>
							<button type="button" class="button button-small" data-hfc-search-term="Oak">Oak</button>
							<button type="button" class="button button-small" data-hfc-search-term="Light wood">Light wood / Maple</button>
							<button type="button" class="button button-small" data-hfc-search-term="Grey">Grey / Barnwood</button>
							<button type="button" class="button button-small" data-hfc-search-term="White">White</button>
							<button type="button" class="button button-small hfc-search-row-clear" data-hfc-search-row-clear aria-label="Clear blade finish selection" title="Clear blade finish selection">×</button>
						</div>
					</div>
					<p id="hfc-search-status" aria-live="polite"></p>
					<div id="hfc-results" role="listbox" aria-label="Product search results"></div>
					<p><button type="button" class="button button-small" id="hfc-custom-toggle">Add custom product or fee</button></p>
					<div id="hfc-custom-panel" hidden style="background:#f6f7f7;border:1px solid #c3c4c7;padding:10px;margin-bottom:10px">
						<select id="hfc-custom-type" aria-label="Type"><option value="product">Custom product</option><option value="fee">Fee</option></select>
						<input id="hfc-custom-name" type="text" placeholder="Name / description" aria-label="Name">
						<input id="hfc-custom-amount" type="number" min="0" step="0.01" placeholder="Amount ex tax" aria-label="Amount excluding tax">
						<input id="hfc-custom-qty" type="number" min="1" max="10000" step="1" value="1" aria-label="Quantity" style="width:70px">
						<label><input id="hfc-custom-taxable" type="checkbox" checked> Taxable</label>
						<button type="button" class="button button-primary" id="hfc-custom-add">Add to order</button>
						<span id="hfc-custom-error" class="hfc-notice"></span>
					</div>
				</div>
				<div id="hfc-order-column">
				<table id="hfc-items-table">
					<colgroup><col><col><col><col><col><col><col><col><col><col></colgroup>
					<thead><tr><th>Item</th><th title="Line discount">Discount</th><th>Price</th><th>Qty</th><th title="Total before discount">Before disc.</th><th title="Discount amount">Disc. amt.</th><th title="Net after discount">After disc.</th><th>VAT</th><th title="Total including VAT">Inc. total</th><th></th></tr></thead>
					<tbody id="hfc-items"><tr id="hfc-empty"><td colspan="10">No products added.</td></tr></tbody>
					<tfoot>
						<tr><th colspan="4"><label for="hfc-coupons">Coupons</label> <input id="hfc-coupons" type="text" name="coupons" placeholder="Code(s), comma separated"><div id="hfc-coupon-notices" class="hfc-notice" aria-live="polite"></div></th><td></td><td id="hfc-coupon"></td><td></td><td id="hfc-coupon-tax"></td><td id="hfc-coupon-inc"></td><td></td></tr>
						<tr><th colspan="4"><div id="hfc-discount-controls"><span>Discount</span><label><input type="radio" name="discount_type" value="fixed" checked> Amount</label><label><input type="radio" name="discount_type" value="percent"> %</label><input type="number" name="discount_amount" min="0" step="0.01" value="" aria-label="Discount amount"></div></th><td></td><td id="hfc-discount"></td><td></td><td id="hfc-discount-tax"></td><td id="hfc-discount-inc"></td><td></td></tr>
						<tr><th colspan="4" id="hfc-rates">
							<strong>Shipping options</strong>
							<div id="hfc-ship-info"></div>
							<label><input type="radio" name="shipping_choice" value="none"> No shipping charge</label>
							<span id="hfc-rate-list"></span>
							<label class="hfc-manual-shipping"><input type="radio" name="shipping_choice" value="manual"><span>Custom amount (ex tax)</span><input type="number" name="shipping_manual" min="0" step="0.01" value=""></label>
						</th><td></td><td id="hfc-shipping"></td><td></td><td id="hfc-shipping-tax"></td><td id="hfc-shipping-inc"></td><td></td></tr>
					</tfoot>
				</table>
				<div id="hfc-summary">
					<table>
						<tr><th>Items subtotal:</th><td id="hfc-subtotal">—</td></tr>
						<tr><th>Fees:</th><td id="hfc-fees"></td></tr>
						<tr><th>Discount:</th><td id="hfc-discount-all"></td></tr>
						<tr><th>Shipping:</th><td id="hfc-shipping-sum">—</td></tr>
						<tr><th>VAT:</th><td id="hfc-tax-total">—</td></tr>
						<tr class="hfc-grand"><th>Order total:</th><td id="hfc-grand">—</td></tr>
					</table>
				</div>
				<div>
						<p class="description">The billing address is used for shipping unless a different shipping address is entered; the shipping address determines tax and shipping rates. Review the order before sharing the link.</p>
				</div>
				</div>
			</div>
			<div class="hfc-box" id="hfc-side">
				<div id="hfc-customer-heading"><h2>Find or create a customer or Existing order</h2><button type="button" class="button button-small" id="hfc-customer-clear">Use guest instead</button></div>
				<div class="hfc-search-area">
					<label for="hfc-existing-order">Existing order number</label>
					<div class="hfc-order-lookup">
						<input id="hfc-existing-order" name="amend_order_number" type="text" inputmode="numeric" placeholder="Enter order number" autocomplete="off">
						<button type="button" class="button button-small" id="hfc-load-order">Load</button>
					</div>
					<label for="hfc-order-search">Search existing orders by customer name</label>
					<input id="hfc-order-search" type="search" placeholder="First or last name…" autocomplete="off" aria-autocomplete="list" aria-controls="hfc-order-results">
					<div id="hfc-order-results" role="listbox" aria-live="polite"></div>
					<label for="hfc-customer-search">Search existing customers</label>
					<input id="hfc-customer-search" type="search" placeholder="Name or email…" autocomplete="off" aria-autocomplete="list" aria-controls="hfc-customer-results">
					<div id="hfc-customer-results" role="listbox" aria-live="polite"></div>
					<label for="hfc-postcode">Postcode / address lookup</label>
					<div class="hfc-postcode-lookup">
						<input id="hfc-postcode" name="postcode" placeholder="Postcode + building number" autocomplete="postal-code">
						<button type="button" class="button button-small hfc-clear-address" id="hfc-postcode-clear" aria-label="Clear address selection" title="Clear address selection">×</button>
					</div>
					<div id="hfc-postcode-results" class="hfc-postcode-results" hidden role="listbox" aria-label="Matching billing addresses"></div>
					<p id="hfc-postcode-status" class="description hfc-postcode-status" aria-live="polite"></p>
				</div>
				<p id="hfc-customer-selected" aria-live="polite">Guest customer</p>
				<h2>Billing details</h2>
				<div class="hfc-address-grid">
					<div class="hfc-field"><label for="hfc-first">First name</label><input id="hfc-first" name="first_name" required></div>
					<div class="hfc-field"><label for="hfc-last">Last name</label><input id="hfc-last" name="last_name" required></div>
					<div class="hfc-field"><label for="hfc-email">Email</label><input id="hfc-email" name="email" type="email" required></div>
					<div class="hfc-field"><label for="hfc-phone">Phone</label><input id="hfc-phone" name="phone" type="tel"></div>
					<div class="hfc-field"><label for="hfc-address">Address line 1</label><input id="hfc-address" name="address_1"></div>
					<div class="hfc-field"><label for="hfc-address-2">Address line 2</label><input id="hfc-address-2" name="address_2"></div>
					<div class="hfc-field"><label for="hfc-city">City</label><input id="hfc-city" name="city"></div>
					<div class="hfc-field"><label for="hfc-state">State / county code</label><input id="hfc-state" name="state"></div>
					<div class="hfc-field"><label for="hfc-country">Country</label><select id="hfc-country" name="country">
						<option value="">Select a country</option>
						<?php foreach ( WC()->countries->get_countries() as $code => $name ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( WC()->countries->get_base_country(), $code ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select></div>
				</div>
				<p><label><input type="checkbox" id="hfc-ship-different" name="ship_different" value="1" style="width:auto"> Ship to a different address?</label></p>
				<div id="hfc-ship-fields" hidden>
					<h2>Shipping address</h2>
					<label for="hfc-ship-postcode">Postcode / address lookup</label>
					<div class="hfc-postcode-lookup">
						<input id="hfc-ship-postcode" name="ship_postcode" placeholder="Postcode + building number" autocomplete="shipping postal-code">
						<button type="button" class="button button-small hfc-clear-address" id="hfc-ship-postcode-clear" aria-label="Clear shipping address selection" title="Clear shipping address selection">×</button>
					</div>
					<div id="hfc-ship-postcode-results" class="hfc-postcode-results" hidden role="listbox" aria-label="Matching shipping addresses"></div>
					<p id="hfc-ship-postcode-status" class="description hfc-postcode-status" aria-live="polite"></p>
					<div class="hfc-address-grid">
						<div class="hfc-field"><label for="hfc-ship-first">First name</label><input id="hfc-ship-first" name="ship_first_name"></div>
						<div class="hfc-field"><label for="hfc-ship-last">Last name</label><input id="hfc-ship-last" name="ship_last_name"></div>
						<div class="hfc-field"><label for="hfc-ship-address">Address line 1</label><input id="hfc-ship-address" name="ship_address_1"></div>
						<div class="hfc-field"><label for="hfc-ship-address-2">Address line 2</label><input id="hfc-ship-address-2" name="ship_address_2"></div>
						<div class="hfc-field"><label for="hfc-ship-city">City</label><input id="hfc-ship-city" name="ship_city"></div>
						<div class="hfc-field"><label for="hfc-ship-state">State / county code</label><input id="hfc-ship-state" name="ship_state"></div>
						<div class="hfc-field"><label for="hfc-ship-country">Country</label><select id="hfc-ship-country" name="ship_country">
							<?php foreach ( WC()->countries->get_countries() as $code => $name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( WC()->countries->get_base_country(), $code ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select></div>
					</div>
				</div>
			</div>
			<div class="hfc-box" id="hfc-notes-column">
				<h2>Add Order Notes</h2>
				<p><label for="hfc-customer-note"><strong>Customer note</strong> <span class="description">(shown to the customer)</span></label><br>
				<textarea id="hfc-customer-note" name="customer_note" placeholder="Add a note"></textarea></p>
				<p><label for="hfc-private-note"><strong>Private note</strong> <span class="description">(internal only)</span></label><br>
				<textarea id="hfc-private-note" name="private_note" placeholder="Add a note"></textarea></p>
				<div id="hfc-message" role="status" aria-live="polite"></div>
				<p id="hfc-draft-status" class="description" aria-live="polite"></p>
				<h2>Order Actions</h2>
				<div id="hfc-actions">
					<div class="hfc-action-row">
						<button type="submit" class="button button-primary" id="hfc-create-order" name="order_action" value="create">Create new order and pay link</button>
						<button type="submit" class="button button-primary" id="hfc-update-order" name="order_action" value="update" disabled>Update existing order and pay link</button>
						<button type="button" class="button" id="hfc-preview-order">Preview</button>
						<a class="button" id="hfc-view-order" aria-disabled="true">View in WC</a>
						<button type="button" class="button button-primary" id="hfc-email-order" disabled>Email to customer</button>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=hfc-fast-order' ) ); ?>" class="button button-small" id="hfc-new-order">Clear</a>
					</div>
				</div>
			</div>
		</div>
	</form>
	</div>
	<?php
	$hfc_email_base_color = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color', '#96588a' ) ) ?: '#96588a';
	wp_enqueue_script( 'hfc-fast-order', plugin_dir_url( __FILE__ ) . 'hfc-fast-wc-orders.js', array(), '1.3.194', true );
	wp_localize_script( 'hfc-fast-order', 'hfcFastOrder', array(
		'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
		'nonce'       => wp_create_nonce( 'hfc_fast_order_products' ),
		'createNonce' => wp_create_nonce( 'hfc_fast_order_create' ),
		'priceDecimals' => wc_get_price_decimals(),
		'draftKey'    => 'hfc-fast-order-draft-' . get_current_user_id() . '-' . substr( wp_hash( get_site_url() . '|' . get_current_blog_id() ), 0, 12 ),
		'orderId'     => $order && 'hfc-fast-orders' === $order->get_created_via() ? $order->get_id() : 0,
		'email'       => array(
			'siteName'          => get_bloginfo( 'name' ),
			'headerImage'       => esc_url_raw( (string) get_option( 'woocommerce_email_header_image', '' ) ),
			'baseColor'         => $hfc_email_base_color,
			'backgroundColor'   => sanitize_hex_color( (string) get_option( 'woocommerce_email_background_color', '#f7f7f7' ) ) ?: '#f7f7f7',
			'bodyBackground'    => sanitize_hex_color( (string) get_option( 'woocommerce_email_body_background_color', '#ffffff' ) ) ?: '#ffffff',
			'textColor'         => sanitize_hex_color( (string) get_option( 'woocommerce_email_text_color', '#3c3c3c' ) ) ?: '#3c3c3c',
			'headerTextColor'   => wc_light_or_dark( $hfc_email_base_color, '#202020', '#ffffff' ),
		),
	) );
}

function hfc_fast_order_create() {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		throw new Exception( 'Not allowed.' );
	}
	$order_action   = sanitize_key( hfc_fast_order_text( 'order_action' ) );
	$submitted_id   = absint( hfc_fast_order_text( 'amend_order_id' ) );
	if ( '' === $order_action ) {
		$order_action = $submitted_id ? 'update' : 'create';
	}
	if ( ! in_array( $order_action, array( 'create', 'update' ), true ) ) {
		throw new Exception( 'Invalid order action.' );
	}
	$amend_order_id = 'update' === $order_action ? $submitted_id : 0;
	if ( 'update' === $order_action && ! $amend_order_id ) {
		throw new Exception( 'Load an existing order before updating it.' );
	}
	$data           = hfc_fast_order_parse( true, $amend_order_id );
	$rates          = hfc_fast_order_rates( $data );
	$order          = $amend_order_id ? wc_get_order( $amend_order_id ) : false;
	$is_amendment   = (bool) $amend_order_id;
	$amendment_snapshot = array();
	if ( $is_amendment && ! hfc_fast_order_loadable( $order ) ) {
		throw new Exception( 'This order can no longer be amended.' );
	}
	if ( ! $is_amendment ) {
		$order = wc_create_order( array( 'created_via' => 'hfc-fast-orders', 'customer_id' => $data['customer_id'] ) );
	}
	if ( is_wp_error( $order ) ) {
		throw new Exception( $order->get_error_message() );
	}
	if ( $is_amendment ) {
		$amendment_snapshot = array(
			'customer_id'   => $order->get_customer_id(),
			'billing'       => $order->get_address( 'billing' ),
			'shipping'      => $order->get_address( 'shipping' ),
			'customer_note' => $order->get_customer_note(),
			'items'         => array(),
		);
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping', 'coupon' ) ) as $item ) {
			$copy = clone $item;
			$copy->set_id( 0 );
			$amendment_snapshot['items'][] = $copy;
		}
		$validation_order = wc_create_order( array( 'status' => 'checkout-draft', 'created_via' => 'hfc-fast-orders-preview', 'customer_id' => $data['customer_id'] ) );
		if ( is_wp_error( $validation_order ) ) {
			throw new Exception( $validation_order->get_error_message() );
		}
		try {
			$validation_notices = array();
			hfc_fast_order_build( $validation_order, $data, $rates, $validation_notices, false );
			if ( $validation_notices ) {
				throw new Exception( implode( ' ', $validation_notices ) );
			}
			if ( (float) $validation_order->get_total() <= 0 ) {
				throw new Exception( 'An amended payment link requires an order total greater than zero.' );
			}
		} finally {
			$validation_order->delete( true );
		}
	}
	try {
		$order->set_customer_id( $data['customer_id'] );
		if ( $is_amendment ) {
			foreach ( array( 'line_item', 'fee', 'shipping', 'coupon' ) as $item_type ) {
				$order->remove_order_items( $item_type );
			}
		}
		$notices = array();
		hfc_fast_order_build( $order, $data, $rates, $notices );
		if ( $notices ) {
			throw new Exception( implode( ' ', $notices ) );
		}
		if ( (float) $order->get_total() <= 0 ) {
			throw new Exception( 'A payment link requires an order total greater than zero.' );
		}
		if ( $data['private_note'] ) {
			$order->add_order_note( $data['private_note'] );
		}
		if ( $is_amendment ) {
			$order->add_order_note( 'Order amended using HFC Fast Order.' );
		} else {
			wc_update_coupon_usage_counts( $order->get_id() );
			wc_reserve_stock_for_order( $order );
			wc_maybe_reduce_stock_levels( $order->get_id() );
			wc_release_stock_for_order( $order );
		}
	} catch ( Throwable $exception ) {
		if ( $is_amendment ) {
			try {
				foreach ( array( 'line_item', 'fee', 'shipping', 'coupon' ) as $item_type ) {
					$order->remove_order_items( $item_type );
				}
				$order->set_customer_id( $amendment_snapshot['customer_id'] );
				$order->set_address( $amendment_snapshot['billing'], 'billing' );
				$order->set_address( $amendment_snapshot['shipping'], 'shipping' );
				$order->set_customer_note( $amendment_snapshot['customer_note'] );
				foreach ( $amendment_snapshot['items'] as $item ) {
					$order->add_item( $item );
				}
				$order->calculate_totals();
				$order->save();
			} catch ( Throwable $rollback_exception ) {
				throw new Exception( 'The amendment failed and the original order could not be restored: ' . $rollback_exception->getMessage(), 0, $exception );
			}
		} else {
			wc_release_stock_for_order( $order );
			wc_maybe_increase_stock_levels( $order->get_id() );
			$order->delete( true );
		}
		throw $exception;
	}
	$popular = get_option( 'hfc_fast_order_popular', array() );
	$popular = is_array( $popular ) ? $popular : array();
	foreach ( $data['items'] as $item ) {
		$id             = $item[0]->get_id();
		$popular[ $id ] = ( isset( $popular[ $id ] ) ? (int) $popular[ $id ] : 0 ) + $item[1];
	}
	arsort( $popular );
	update_option( 'hfc_fast_order_popular', array_slice( $popular, 0, 100, true ), false );
	return $order;
}

add_action( 'admin_post_hfc_fast_order_create', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'hfc_fast_order_create' );
	try {
		$order = hfc_fast_order_create();
	} catch ( Throwable $exception ) {
		wp_die( esc_html( $exception->getMessage() ) );
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'hfc-fast-order', 'order_id' => $order->get_id() ), admin_url( 'admin.php' ) ) );
	exit;
} );

add_action( 'wp_ajax_hfc_fast_order_create', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_create', 'nonce' );
	try {
		$order = hfc_fast_order_create();
	} catch ( Throwable $exception ) {
		wp_send_json_error( $exception->getMessage() );
	}
	wp_send_json_success( array(
		'id'          => $order->get_id(),
		'number'      => $order->get_order_number(),
		'paymentUrl'  => $order->get_checkout_payment_url(),
		'viewUrl'     => $order->get_edit_order_url(),
	) );
} );

add_action( 'wp_ajax_hfc_fast_order_email', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	check_ajax_referer( 'hfc_fast_order_products', 'nonce' );
	$order = wc_get_order( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
	if ( ! $order || 'hfc-fast-orders' !== $order->get_created_via() || ! is_email( $order->get_billing_email() ) ) {
		wp_send_json_error( 'This order cannot be emailed.' );
	}
	$emails = WC()->mailer()->get_emails();
	if ( empty( $emails['WC_Email_Customer_Invoice'] ) ) {
		wp_send_json_error( 'The customer invoice email is not available.' );
	}
	$additional_content = static function ( $content ) {
		$content = is_string( $content ) && '' !== trim( $content ) ? trim( $content ) . "\n\n" : '';
		return $content . 'Please check the order is correct and click the payment link to pay.';
	};
	$email_title = static function ( $title ) use ( $order ) {
		return 'New unpaid order created - Order No ' . $order->get_order_number();
	};
	$email_html = 'text/html' === (string) $emails['WC_Email_Customer_Invoice']->get_content_type();
	$make_marker = static function ( string $type, bool $html ): string {
		if ( ! $html ) {
			return 'fee' === $type ? '[FEE] ' : '[SPECIAL ORDER] ';
		}
		return 'fee' === $type
			? '<span style="display:inline-block;padding:2px 7px;border:1px solid #2271b1;border-radius:3px;background:#f0f0f1;color:#2271b1;font-family:Arial,sans-serif;font-size:10px;font-weight:700;line-height:16px;vertical-align:middle">FEE</span>'
			: '<span style="display:inline-block;padding:2px 7px;border:2px solid #b21d2a;border-radius:12px;background:#b21d2a;color:#fff;font-family:Arial,sans-serif;font-size:10px;font-weight:700;line-height:14px;vertical-align:middle">&#9733; SPECIAL ORDER &#9733;</span>';
	};
	$item_marker = static function ( $item_name, $item ) use ( $email_html, $make_marker ) {
		if ( '' === (string) $item->get_meta( '_hfc_custom' ) ) {
			return $item_name;
		}
		$marker = $make_marker( $item instanceof WC_Order_Item_Fee ? 'fee' : 'product', $email_html );
		return $email_html ? $marker . '<br>' . $item_name : $marker . $item_name;
	};
	$fee_marker = static function ( $totals, $totals_order ) use ( $order, $email_html, $make_marker ) {
		if ( $totals_order->get_id() !== $order->get_id() || ! is_array( $totals ) ) {
			return $totals;
		}
		foreach ( $order->get_fees() as $fee ) {
			if ( '' === (string) $fee->get_meta( '_hfc_custom' ) ) {
				continue;
			}
			$key = 'fee_' . $fee->get_id();
			if ( isset( $totals[ $key ]['label'] ) ) {
				$marker = $make_marker( 'fee', $email_html );
				$totals[ $key ]['label'] = $email_html ? $marker . '<br>' . $totals[ $key ]['label'] : $marker . $totals[ $key ]['label'];
			}
		}
		return $totals;
	};
	add_filter( 'woocommerce_email_additional_content_customer_invoice', $additional_content, 10, 1 );
	add_filter( 'woocommerce_email_subject_customer_invoice', $email_title, 10, 1 );
	add_filter( 'woocommerce_email_heading_customer_invoice', $email_title, 10, 1 );
	add_filter( 'woocommerce_order_item_name', $item_marker, 10, 2 );
	add_filter( 'woocommerce_get_order_item_totals', $fee_marker, 10, 2 );
	try {
		$emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
	} finally {
		remove_filter( 'woocommerce_email_additional_content_customer_invoice', $additional_content, 10 );
		remove_filter( 'woocommerce_email_subject_customer_invoice', $email_title, 10 );
		remove_filter( 'woocommerce_email_heading_customer_invoice', $email_title, 10 );
		remove_filter( 'woocommerce_order_item_name', $item_marker, 10 );
		remove_filter( 'woocommerce_get_order_item_totals', $fee_marker, 10 );
	}
	$order->add_order_note( 'Order details emailed to ' . $order->get_billing_email() . ' from Fast Order Entry.' );
	wp_send_json_success( 'Order details emailed to ' . $order->get_billing_email() . '.' );
} );

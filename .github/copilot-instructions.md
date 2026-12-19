# WordPress & WooCommerce Plugin Development Rules

## Environment & Versions
- **WordPress:** 7.2+ (Follow current WordPress Coding Standards / WPCS)
- **WooCommerce:** 11.4+
- **PHP:** 8.4+ (Target PHP 8.4.29 syntax; use strict typing `declare(strict_types=1);`, typed properties, return types, `match` expressions, and constructor property promotion where clean)

## WooCommerce Architecture & HPOS (CRITICAL)
- **High-Performance Order Storage (HPOS) is mandatory.** Never use `get_post_meta()`, `update_post_meta()`, `WP_Query`, or `wpdb` directly on `wp_posts`/`wp_postmeta` for orders.
- Always use WooCommerce CRUD methods: `wc_get_order()`, `$order->get_meta()`, `$order->update_meta_data()`, `$order->save()`, and `wc_get_orders()`.
- Declare HPOS and Cart/Checkout Blocks compatibility in the main plugin file via `FeaturesUtil::declare_compatibility()`.
- Support both classic shortcodes and WooCommerce Cart/Checkout Blocks where applicable.

## Security & Data Handling
- Escape all output late: `esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`.
- Sanitize all input early: `sanitize_text_field()`, `absint()`, `sanitize_key()`, `wp_unslash()`.
- Verify nonces (`wp_verify_nonce()` / `check_ajax_referer()`) and user capabilities (`current_user_can( 'manage_woocommerce' )`) on every form submission, AJAX handler, and REST endpoint.
- Use `$wpdb->prepare()` for any custom database queries.

## PHP & Template Layouts
- Keep business logic inside namespaced classes (`inc/` or `src/`), not inside template files.
- Keep template/view files (`templates/`) clean: use alternative PHP syntax (`if (...) : ... endif;`, `foreach (...) : ... endforeach;`) for HTML layouts and ensure all HTML tags are properly balanced.
- Prefix all global functions, constants, hooks, option names, and CSS classes with the plugin's unique slug.
- Enqueue scripts and styles conditionally only on the frontend or admin screens where they are needed, using `wp_enqueue_script()` / `wp_enqueue_style()` with proper version numbers.

## Response Style for Copilot
- Provide focused, drop-in diffs or complete methods rather than rewriting entire untouched files.
- Do not use deprecated WordPress or WooCommerce functions.

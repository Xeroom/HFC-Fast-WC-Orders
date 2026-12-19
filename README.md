# HFC Fast WC Orders

A WooCommerce admin tool for creating phone orders and sharing payment links.

## Installation

Copy this folder into `wp-content/plugins/`, activate WooCommerce, then activate HFC Fast WC Orders. Open **WooCommerce → Fast order** as a user with the `manage_woocommerce` capability.

## Create an order

Choose **Guest** or **Existing customer** (search by name or email to prefill billing details) in the right-hand panel, then enter the billing details, search by product name or SKU, and add products and quantities. The empty search shows products most frequently added through this tool; the list is stored locally and refreshed when fast orders are created. Enter any shipping charge excluding tax, then create the order. Review the resulting order and copy its WooCommerce payment link to send to the customer. The plugin does not send the link automatically.

The billing address is also used for shipping. Shipping is a manually entered charge, not a shipping-method or rate lookup; taxes use WooCommerce's configured rates and the supplied address. Only purchasable, in-stock simple products and fully specified variations are supported. A payment link requires a positive total. Managed stock is reduced when the order is created and restored by WooCommerce when it is cancelled; review or cancel unpaid orders promptly. Orders are created as guest orders unless an existing customer is selected and use the store's configured currency, prices, taxes and payment gateways; coupons, creating new customer accounts and separate shipping addresses are not supported.

## Updates

On **WooCommerce → Fast order**, the **Check & Install Update (vX.Y.Z)** button shows the installed version, compares it with the `main` branch on GitHub and installs a newer version in place. It requires the `manage_woocommerce` capability, like the rest of the tool. Bump the `Version:` header in `hfc-fast-wc-orders.php` for each release.

# HFC Fast WC Orders

A WooCommerce admin tool for creating phone orders and sharing payment links.

## Installation

Copy this folder into `wp-content/plugins/`, activate WooCommerce, then activate HFC Fast WC Orders. Open **WooCommerce → Fast order** as a user with the `manage_woocommerce` capability.

## Create an order

Use the right-hand panel as a guest or look up an existing customer (search by name or email and press Enter to load their billing details), then enter the billing details, search by product name or SKU, and add products and quantities. The empty search shows products most frequently added through this tool; the list is stored locally and refreshed when fast orders are created. Use **Full WC search** to run the regular WooCommerce product query instead of the optimized fast-order matching rules. Use **Add custom product or fee** for items not in the catalogue (name, price excluding tax, optional tax exemption). Totals update as you edit: each line shows its total, followed by the subtotal, coupons (enter codes, comma separated), a fixed or percentage discount, shipping, taxes and the order total. Shipping options are the rates WooCommerce's shipping zones return for the billing address and basket, or you can enter a custom amount excluding tax. Customer and private notes can be added. Then create the order. Review the resulting order and copy its WooCommerce payment link to send to the customer. The plugin does not send the link automatically.

The form is automatically saved as a draft in the current browser tab while it is edited. A draft is restored after a refresh or failed creation attempt and is removed when an order is created, **Create new order** is selected, the tab is closed, or it becomes more than 12 hours old. This prevents entered order data from being lost during a request or server error without keeping customer details in long-term browser storage.

The billing address is used for shipping unless you tick **Ship to a different address?** and enter one. Taxes use WooCommerce's configured rates and the supplied address. Only purchasable, in-stock simple products and fully specified variations are supported. A payment link requires a positive total. Managed stock is reduced when the order is created and restored by WooCommerce when it is cancelled; review or cancel unpaid orders promptly. Orders are created as guest orders unless an existing customer is selected and use the store's configured currency, prices, taxes and payment gateways; creating new customer accounts is not supported.

## Address lookup

The billing and separate shipping postcode fields can look up UK premises with Ideal Postcodes. Define `HFC_IDEAL_POSTCODES_KEY` in `wp-config.php` for the production key, or save it under **WooCommerce → Fast Order Settings**. The constant takes priority over the `hfc_ideal_postcodes_api_key` option, which defaults to `ak_test`. Successful postcode results are cached locally for 30 days.

## Updates

On **WooCommerce → Fast order**, the **Check & Install Update (vX.Y.Z)** button shows the installed version, compares it with the `main` branch on GitHub and installs a newer version in place. It requires the `manage_woocommerce` capability, like the rest of the tool. Bump the `Version:` header in `hfc-fast-wc-orders.php` for each release.

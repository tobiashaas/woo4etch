# Migrating from Woo4Etch to Etch's WooCommerce integration

Woo4Etch is retired. Etch **1.9.0** and later include a WooCommerce integration, and this repository will be archived after the 1.12 release. The last release keeps working as it does today: it stays installable from GitHub Releases, but it gets no further updates. Anyone is welcome to fork it under the MIT license.

This guide maps every Woo4Etch building block to its Etch counterpart. The **Migration to Etch** tab in the plugin (Etch → Woo4Etch → Migration to Etch) lists what still depends on Woo4Etch on *your* site.

All Etch names below were checked against the Etch **1.9.1** tag.

> **Back up your site before you migrate.** There are countless ways to build a shop with Woo4Etch: custom layouts, hooks, snippets, third-party extensions. This guide and the migration report cannot cover every one of them. Expect the odd gap or error. Migrate on a staging copy first if you can, and check each page after you rebuild it. If you find a gap in this guide, mention it in the community thread.

## Before you start: four checks

1. **A full backup** (files and database), or a staging copy to migrate on first.
2. **Etch 1.9.0 or later.** Earlier versions have no WooCommerce integration.
3. **WordPress 6.5+ and WooCommerce 9.0+.** On older versions Etch leaves its integration off and the shop renders as WooCommerce would.
4. **Your Etch license.** In Etch, WooCommerce *authoring* is not part of every plan, and Etch checks this itself. Woo4Etch does not. Check your plan before you start. If it does not include WooCommerce, **keep Woo4Etch active**: nothing changes for your shop.

The integration is on by default. To switch it, go to Etch → Settings → Experimental → WooCommerce Integration.

## How to migrate

Migrate page by page. Both plugins can stay active together while you work. This was tested with Etch 1.9.1: Etch's `<woo:hook>` prints WooCommerce's add-to-cart form exactly once while Woo4Etch is active (`tests/integration/checks/12-etch-coexistence.php`).

1. Run the **migration report**. It lists every page, template, template part and component (drafts included) with each Woo4Etch shortcode, `data-w4e-*` marker and dynamic key it contains. It also lists the PHP snippets Woo4Etch loads. The report changes nothing.
2. For each area, either install the matching **Etch Starter** (Shop, Product, Cart, Checkout, Account, Order Confirmation, Header), or rebuild your own layout with the replacements below.
3. **Move your PHP snippets.** Woo4Etch loads `includes/customizations.php` and `wp-content/woo4etch-customizations.php`, so every snippet in them stops running when Woo4Etch is deactivated. Move them to a code snippets plugin, a must-use plugin or your theme. Filters named `woo4etch/…` do nothing without Woo4Etch: drop them.
4. Run the report again. When it is empty, deactivate Woo4Etch and click through the shop: product, cart, checkout, a test order, the account.

Do not deactivate Woo4Etch while the report still lists items. Shortcodes then render as plain text, and `data-w4e-*` markers and `{options.cart_*}` keys render as nothing, without any error.

## Mapping

### Product data

Woo4Etch puts product fields flat on the post. Etch puts them under `woo`:

| Woo4Etch | Etch |
|---|---|
| `{this.price}`, `{this.sku}`, `{this.sale_percentage}`, `{this.stock_label}`, … | `{this.woo.price}`, `{this.woo.sku}`, `{this.woo.sale_percentage}`, `{this.woo.stock_label}`, … |
| `{item.sku}` … inside a product loop | `{item.woo.sku}` … |
| `{this.is_simple}` | a condition on `{this.woo.product_type}` = `simple` |
| `{this.variations_json}` + hand-written variation form | WooCommerce's own form: `<woo:product>` around `<woo:hook name="woocommerce_single_product_summary" priority-from="30" priority-to="30" />` |
| `{this.gallery_images}` | unchanged (Etch core), also `{this.woo.gallery_images}` |

`{this.product_type}` is Etch's taxonomy list in both plugins. The string type is `{this.woo.product_type}`.

### Cart, checkout, account, shop

| Woo4Etch `{options.*}` | Etch |
|---|---|
| `cart_items`, `cart_count`, `cart_subtotal`, `cart_total`, `cart_coupons`, `cart_nonce`, `cart_url` | `{woo.cart.items}`, `.count`, `.subtotal`, `.total`, `.coupons`, `.nonce`, `.url` |
| `cart_discount`, `cart_shipping_total`, `cart_is_empty`, `cart_needs_shipping` | `{woo.cart.discount_total}`, `.shipping_total`, `.is_empty`, `.needs_shipping` |
| `checkout_url` | `{woo.checkout.url}` |
| `checkout` (field loops) | `<woo:checkout>` with `<woo:checkout-billing />`, `<woo:checkout-shipping />`, `<woo:checkout-order-review />`, `<woo:checkout-payment />`. WooCommerce renders the fields |
| `account_menu`, `account_endpoint`, `account_orders`, `is_logged_in` | `{woo.account.menu}`, `.endpoint`, `.orders`, `.is_logged_in` |
| `order` | `{woo.order}` |
| `shop_url`, `shop_categories` | `{woo.shop.url}`, `{woo.shop.categories}` |
| `cross_sells` | `{woo.cart.cross_sells}` or a `woo-products` loop with relation `cross_sells` |

Cart line keys differ in places: `item.sold_individually` becomes `item.quantity_max`, and product fields on a line become `item.woo.*`. Live cart values belong inside a `<woo:cart>` region, so they refresh after cart actions.

### Hooks and markers

| Woo4Etch | Etch |
|---|---|
| `[do_action hook="…"]`, `data-w4e-hook` | `<woo:hook name="…" />` |
| `skip_defaults="yes"`, `data-w4e-skip-defaults` | `only="extensions"` |
| hooks outside Etch's allowlist | add them with the `etch/woocommerce/hooks` filter |
| `data-w4e-add-to-cart`, `[woo_add_to_cart]` | `<woo:product>` + the summary hook at priority 30 (above) |
| `data-w4e-cart-region` | `<woo:cart>` |
| `data-w4e-checkout`, `data-w4e-checkout-region`, `data-w4e-payment-fields`, `data-w4e-checkbox` | `<woo:checkout>` and its four parts |

### Loops and archive

| Woo4Etch | Etch |
|---|---|
| `main-query` loop + secondary-query filter sync + `[woo_pagination]` | `woo-products` loop with `mode: inherit` (WooCommerce's sorting, filters and paging apply), `{woo.shop.pages}` / `.previous_url` / `.next_url` |
| `[woo_related]`, `[woo_upsells]`, `[woo_cross_sells]` | `woo-products` loop with relation `related` / `upsells` / `cross_sells` |
| `[woo_catalog_ordering]`, `[woo_result_count]` | `{woo.shop.sorting}`, `{woo.shop.total}` (Shop Starter) |
| `[woo_breadcrumb]` | `<woo:hook name="woocommerce_before_main_content" priority-from="20" priority-to="20" />` |

### Settings

| Woo4Etch | Etch |
|---|---|
| Disable WooCommerce styles (`woo4etch/disable_woo_styles`) | Etch setting `remove_woocommerce_styles` |
| `add_theme_support('woocommerce')`, done automatically | not done by Etch: add it in your theme or a snippet if your setup needs it |

The migration report gives the replacement for every other shortcode.

## No Etch equivalent (as of 1.9.1)

These Woo4Etch features have no direct counterpart. Keep them as snippets, use a dedicated plugin, or leave them out:

- Buy-now / one-click checkout (`woo4etch/enable_buy_now`, `templates/16-one-click-checkout.md`)
- Variation swatches and pills (`data-w4e-swatch`, `data-w4e-pills`). Swatch plugins that hook into WooCommerce's variation form work inside `<woo:product>`
- Price-range filter UI (`data-w4e-price-max`, `{options.shop_max_price}`). The `woo-products` loop accepts `price_min` / `price_max`
- Checkout rate limit (`woo4etch/checkout_rate_limit`)
- `[woo_template]`
- Store API cart (`woo4etch/enqueue_store_api`). Etch re-renders cart regions on the server instead

## Who keeps using Woo4Etch

- Sites on an Etch plan that does not include WooCommerce.
- Sites that cannot update to Etch 1.9, WordPress 6.5 or WooCommerce 9.0 yet.

For these sites, the 1.12 release keeps working. It gets no security updates after the archive, so plan the move.

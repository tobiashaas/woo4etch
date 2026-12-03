<?php
/**
 * Migration report: what on this site still depends on Woo4Etch, and what
 * replaces it in Etch's own WooCommerce integration (Etch 1.9.0+).
 *
 * Report only, by design. The scanner never rewrites content: layouts belong
 * to the builder who made them (docs/PRODUCT-PRINCIPLES.md). It lists every
 * place that renders nothing, or a raw shortcode, once Woo4Etch is
 * deactivated, so the builder can rebuild it in Etch first.
 *
 * Two layers, so the rules are testable without WordPress:
 * - pure: rules(), scan_content(), scan_php() take strings and return
 *   findings; tests/php/test-migration.php covers them under plain PHP-CLI.
 * - WordPress: scan_site(), etch_status() read the database and Etch.
 *
 * Every Etch name used here was checked against the Etch 1.9.1 tag
 * (doc/architecture/decisions/0022–0047 and src/plugin-src/classes/WooCommerce).
 *
 * @package Woo4Etch
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finds Woo4Etch dependencies in content and code, and reports what replaces them.
 */
final class Woo4Etch_Migration {

    /** Etch's first release with the WooCommerce integration. */
    const ETCH_MIN_VERSION = '1.9.0';

    /** Breaks once Woo4Etch is deactivated: renders nothing or raw shortcode text. */
    const BREAKS = 'breaks';

    /** Probably breaks; depends on the loop it sits in. A person has to look. */
    const REVIEW = 'review';

    /** Post types the scan skips: revisions and menu plumbing hold no layout. */
    const SKIPPED_POST_TYPES = ['revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles'];

    /** Upper bound of posts read per scan, so a huge site cannot time out the admin page. */
    const MAX_POSTS = 5000;

    /**
     * Product keys Woo4Etch merges flat onto the post (expose_product_data())
     * mapped to Etch's `woo` object. Values are the Etch replacement.
     * `product_type` is absent on purpose: Woo4Etch never overwrote it, so
     * `{this.product_type}` was always Etch's taxonomy list.
     *
     * @return array<string,string>
     */
    public static function product_keys() {
        $same = [
            'price', 'price_amount', 'price_html', 'regular_price', 'sale_price', 'sale_percentage',
            'is_on_sale', 'sku', 'stock_status', 'stock_label', 'stock_quantity', 'is_in_stock',
            'is_purchasable', 'is_featured', 'rating', 'rating_count', 'review_count',
            'add_to_cart_url', 'add_to_cart_text', 'weight', 'dimensions', 'upsell_ids', 'currency_symbol',
        ];
        $map = [];
        foreach ($same as $key) {
            $map[$key] = '{this.woo.' . $key . '}';
        }
        $map['is_simple']            = 'a condition on {this.woo.product_type} = "simple"';
        $map['is_sold_individually'] = 'no product key; cart lines carry {item.quantity_max}';
        $map['variations_json']      = 'WooCommerce\'s own variation form: <woo:product> around <woo:hook name="woocommerce_single_product_summary" priority-from="30" priority-to="30" />';
        return $map;
    }

    /**
     * `{options.*}` keys the Woo4Etch bridges add (expose_cart_data(),
     * expose_checkout_data(), expose_account_order_data(), expose_shop_data()).
     *
     * @return array<string,string> key => Etch replacement.
     */
    public static function option_keys() {
        return [
            'cart_items'           => '{woo.cart.items} inside a <woo:cart> region (line keys differ: see MIGRATION.md)',
            'cart_count'           => '{woo.cart.count}',
            'cart_subtotal'        => '{woo.cart.subtotal}',
            'cart_total'           => '{woo.cart.total}',
            'cart_coupons'         => '{woo.cart.coupons}',
            'cart_discount'        => '{woo.cart.discount_total}',
            'cart_is_empty'        => '{woo.cart.is_empty}',
            'cart_needs_shipping'  => '{woo.cart.needs_shipping}',
            'cart_show_shipping'   => 'no direct key; use {woo.cart.needs_shipping}',
            'cart_shipping_notice' => 'no direct key; the Cart Starter\'s shipping form',
            'cart_shipping_total'  => '{woo.cart.shipping_total}',
            'cart_nonce'           => '{woo.cart.nonce}',
            'cart_url'             => '{woo.cart.url}',
            'checkout_url'         => '{woo.checkout.url}',
            'checkout'             => '<woo:checkout> with <woo:checkout-billing />, -shipping, -order-review and -payment (WooCommerce renders the fields)',
            'cross_sells'          => '{woo.cart.cross_sells}, or a woo-products loop with relation "cross_sells"',
            'account_endpoint'     => '{woo.account.endpoint}',
            'account_menu'         => '{woo.account.menu}',
            'account_orders'       => '{woo.account.orders}',
            'is_logged_in'         => '{woo.account.is_logged_in}',
            'order'                => '{woo.order}',
            'shop_url'             => '{woo.shop.url}',
            'shop_categories'      => '{woo.shop.categories}',
            'shop_max_price'       => 'no Etch equivalent (price filter UI); woo-products loop args price_min / price_max',
            'shop_max_price_raw'   => 'no Etch equivalent (price filter UI); woo-products loop args price_min / price_max',
            'filter_min_price'     => 'no Etch equivalent (price filter UI); woo-products loop args price_min / price_max',
            'filter_max_price'     => 'no Etch equivalent (price filter UI); woo-products loop args price_min / price_max',
        ];
    }

    /**
     * Woo4Etch shortcodes mapped to Etch. A registered Woo4Etch shortcode
     * missing here still gets reported, with the generic fallback.
     *
     * @return array<string,string>
     */
    public static function shortcode_replacements() {
        return [
            'do_action'              => '<woo:hook name="…" /> (only="extensions" replaces skip_defaults="yes"; hooks outside the allowlist via the etch/woocommerce/hooks filter)',
            'woo_title'              => '{this.title}',
            'woo_price'              => '{this.woo.price} (or {this.woo.price_html})',
            'woo_regular_price'      => '{this.woo.regular_price}',
            'woo_sale_price'         => '{this.woo.sale_price}',
            'woo_price_amount'       => '{this.woo.price_amount}',
            'woo_sale_badge'         => 'a condition on {this.woo.is_on_sale} with {this.woo.sale_percentage}',
            'woo_sku'                => '{this.woo.sku}',
            'woo_stock'              => '{this.woo.stock_label}',
            'woo_weight'             => '{this.woo.weight}',
            'woo_dimensions'         => '{this.woo.dimensions}',
            'woo_meta'               => '{this.meta.KEY}',
            'woo_attribute'          => 'a loop over {this.woo.attributes}',
            'woo_product_attributes' => 'a loop over {this.woo.attributes}',
            'woo_categories'         => '{this.product_cat}',
            'woo_tags'               => '{this.product_tag}',
            'woo_short_description'  => '{this.excerpt}',
            'woo_description'        => 'the post content',
            'woo_image'              => '{this.image}',
            'woo_gallery'            => 'a loop over {this.woo.gallery_images} (the Product Starter carries WooCommerce\'s gallery classes)',
            'woo_add_to_cart'        => '<woo:product> around <woo:hook name="woocommerce_single_product_summary" priority-from="30" priority-to="30" />',
            'woo_add_to_cart_url'    => '{this.woo.add_to_cart_url}',
            'woo_quantity'           => 'part of WooCommerce\'s add-to-cart form (see woo_add_to_cart)',
            'woo_rating'             => '{this.woo.rating} and {this.woo.rating_count}',
            'woo_review_form'        => '{this.woo.reviews} / the Product Starter\'s review section',
            'woo_tabs'               => 'the Product Starter\'s panels',
            'woo_related'            => 'a woo-products loop with relation "related"',
            'woo_upsells'            => 'a woo-products loop with relation "upsells"',
            'woo_cross_sells'        => 'a woo-products loop with relation "cross_sells"',
            'woo_cart_count'         => '{woo.cart.count} inside a <woo:cart> region',
            'woo_cart_total'         => '{woo.cart.total} inside a <woo:cart> region',
            'woo_cart_url'           => '{woo.cart.url}',
            'woo_checkout_url'       => '{woo.checkout.url}',
            'woo_mini_cart'          => 'the Cart Starter\'s button and drawer (<woo:cart> regions)',
            'woo_user'               => '{user.*}',
            'woo_account_url'        => '{woo.account.url}',
            'woo_logout_url'         => 'the customer-logout entry of {woo.account.menu}',
            'woo_shop_url'           => '{woo.shop.url}',
            'woo_breadcrumb'         => '<woo:hook name="woocommerce_before_main_content" priority-from="20" priority-to="20" />',
            'woo_result_count'       => '{woo.shop.total}',
            'woo_catalog_ordering'   => '{woo.shop.sorting} (the Shop Starter\'s sorting form)',
            'woo_pagination'         => '{woo.shop.pages}, {woo.shop.previous_url}, {woo.shop.next_url}',
            'woo_notices'            => 'the Starters\' notices: <woo:hook> on the page\'s notices hook',
            'woo_if'                 => 'an Etch condition on {this.woo.*} or {woo.*}',
            'woo_cart_items'         => 'a loop over {woo.cart.items} inside <woo:cart>',
            'woo_cart_totals'        => '{woo.cart.subtotal}, {woo.cart.total} and friends inside <woo:cart>',
            'woo_coupon_form'        => 'the Cart Starter\'s coupon form ({woo.cart.coupons})',
            'woo_shipping_calculator' => 'the Cart Starter\'s shipping form ({woo.cart.shipping_rates}, {woo.shipping.countries})',
            'woo_account_menu'       => 'a loop over {woo.account.menu}',
            'woo_account_content'    => '<woo:hook name="woocommerce_account_content" />',
            'woo_login_form'         => 'the Account Starter (WooCommerce shows its login to guests)',
            'woo_order_details'      => '{woo.order} (the Order Confirmation Starter)',
            'woo_checkout_block'     => '<woo:checkout> with its four parts',
            'woo_product_search'     => 'a GET form with s and post_type=product (the Header Starter)',
        ];
    }

    /**
     * `data-w4e-*` markers Woo4Etch fills after render (render_etch_placeholders()
     * and the frontend scripts).
     *
     * @return array<string,string>
     */
    public static function marker_replacements() {
        $hook     = '<woo:hook name="…" />';
        $checkout = '<woo:checkout> with its four parts';
        $variant  = 'WooCommerce\'s variation form inside <woo:product>; Etch has no swatch UI of its own';
        return [
            'hook'               => $hook,
            'product'            => $hook . ' (resolves the product from its loop or template)',
            'args'               => $hook,
            'skip-defaults'      => $hook . ' with only="extensions"',
            'add-to-cart'        => '<woo:product> around <woo:hook name="woocommerce_single_product_summary" priority-from="30" priority-to="30" />',
            'cart-region'        => '<woo:cart>',
            'checkout'           => $checkout,
            'checkout-region'    => $checkout,
            'payment-fields'     => '<woo:checkout-payment />',
            'checkbox'           => $checkout . ' (WooCommerce renders terms and extension checkboxes)',
            'swatch'             => $variant,
            'pills'              => $variant,
            'variation-price'    => $variant,
            'price-max'          => 'no Etch equivalent (price filter UI)',
        ];
    }

    /**
     * Shortcode tags Woo4Etch registers itself (not WooCommerce's native ones,
     * which keep working after Woo4Etch is gone).
     *
     * @return array<int,string>
     */
    public static function woo4etch_shortcodes() {
        $tags = [];
        if (class_exists('Woo4Etch')) {
            foreach (Woo4Etch::get_shortcode_catalog() as $tag => $entry) {
                if (empty($entry['native']) && !empty($entry['method'])) {
                    $tags[] = (string) $tag;
                }
            }
        }
        // Without the catalog (a broken load), fall back to the known list.
        return $tags !== [] ? $tags : array_keys(self::shortcode_replacements());
    }

    /**
     * The rules: one per vocabulary family. Each has a regex whose first
     * capture group names the item, literal `needles` for the SQL prefilter,
     * a severity and a resolver from item to replacement text.
     *
     * @return array<string, array{label: string, pattern: string, needles: array<int,string>, severity: string, replacement: callable}>
     */
    public static function rules() {
        $shortcodes  = self::woo4etch_shortcodes();
        $short_map   = self::shortcode_replacements();
        $marker_map  = self::marker_replacements();
        $option_map  = self::option_keys();
        $product_map = self::product_keys();
        $fallback    = 'no direct Etch equivalent; see MIGRATION.md';

        $quote = static function (array $words) {
            return implode('|', array_map(static function ($w) {
                return preg_quote($w, '/');
            }, $words));
        };

        $product_words = array_keys($product_map);

        return [
            'shortcode' => [
                'label'       => 'Woo4Etch shortcode',
                // [tag], [tag attr="…"], [tag/]; not [/tag] closers.
                'pattern'     => '/\[(' . $quote($shortcodes) . ')(?=[\s\]\/])/',
                'needles'     => array_map(static function ($t) {
                    return '[' . $t;
                }, $shortcodes),
                'severity'    => self::BREAKS,
                'replacement' => static function ($item) use ($short_map, $fallback) {
                    return $short_map[$item] ?? $fallback;
                },
            ],
            'marker' => [
                'label'       => 'Woo4Etch marker attribute',
                'pattern'     => '/data-w4e-([a-z-]+)/',
                'needles'     => ['data-w4e-'],
                'severity'    => self::BREAKS,
                'replacement' => static function ($item) use ($marker_map, $fallback) {
                    return $marker_map[$item] ?? $fallback;
                },
            ],
            'option_key' => [
                'label'       => 'Woo4Etch {options.*} key',
                'pattern'     => '/\boptions\.(' . $quote(array_keys($option_map)) . ')\b/',
                'needles'     => array_map(static function ($k) {
                    return 'options.' . $k;
                }, array_keys($option_map)),
                'severity'    => self::BREAKS,
                'replacement' => static function ($item) use ($option_map, $fallback) {
                    return $option_map[$item] ?? $fallback;
                },
            ],
            'product_key' => [
                'label'       => 'Woo4Etch product key on {this.*}',
                'pattern'     => '/\bthis\.(' . $quote($product_words) . ')\b/',
                'needles'     => array_map(static function ($k) {
                    return 'this.' . $k;
                }, $product_words),
                'severity'    => self::BREAKS,
                'replacement' => static function ($item) use ($product_map, $fallback) {
                    return $product_map[$item] ?? $fallback;
                },
            ],
            // {item.price} is also an Etch cart line key, so only keys a cart
            // line does not carry are reported, and only for review: they
            // break inside a product loop, not inside a Woo4Etch cart loop.
            'loop_product_key' => [
                'label'       => 'Woo4Etch product key on {item.*}',
                'pattern'     => '/\bitem\.(' . $quote(array_diff($product_words, ['price', 'price_amount'])) . ')\b/',
                'needles'     => array_map(static function ($k) {
                    return 'item.' . $k;
                }, array_values(array_diff($product_words, ['price', 'price_amount']))),
                'severity'    => self::REVIEW,
                'replacement' => static function ($item) {
                    return 'in a product loop: {item.woo.' . $item . '}';
                },
            ],
        ];
    }

    /**
     * Find every Woo4Etch dependency in one piece of content.
     *
     * @param string $content Post content (serialized blocks, HTML, shortcodes).
     * @return array<int, array{rule: string, item: string, count: int, severity: string, replacement: string}>
     *         One row per distinct rule + item, sorted breaks first.
     */
    public static function scan_content($content) {
        $content = (string) $content;
        if ($content === '') {
            return [];
        }

        $rows = [];
        foreach (self::rules() as $rule_id => $rule) {
            if (!self::contains_any($content, $rule['needles'])) {
                continue;
            }
            if (!preg_match_all($rule['pattern'], $content, $m)) {
                continue;
            }
            foreach (array_count_values($m[1]) as $item => $count) {
                $rows[] = [
                    'rule'        => $rule_id,
                    'item'        => (string) $item,
                    'count'       => (int) $count,
                    'severity'    => $rule['severity'],
                    'replacement' => (string) call_user_func($rule['replacement'], (string) $item),
                ];
            }
        }

        usort($rows, static function ($a, $b) {
            return [$a['severity'] !== self::BREAKS, $a['rule'], $a['item']]
                <=> [$b['severity'] !== self::BREAKS, $b['rule'], $b['item']];
        });
        return $rows;
    }

    /**
     * Inspect a customizations file. Woo4Etch loads it, so every snippet in
     * it stops running when the plugin is deactivated, whatever it hooks.
     *
     * @param string $php File contents.
     * @return array{code: bool, hooks: array<int,string>, woo4etch_filters: array<int,string>}
     *         code: the file holds more than comments and the ABSPATH guard.
     */
    public static function scan_php($php) {
        $code   = '';
        $tokens = function_exists('token_get_all') ? token_get_all((string) $php) : [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_INLINE_HTML], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        // The shipped skeleton: only the direct-access guard.
        $stripped = preg_replace('/if\(!defined\([\'"]ABSPATH[\'"]\)\)\{exit;\}/i', '', preg_replace('/\s+/', '', $code));

        preg_match_all('/\badd_(?:action|filter)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $code, $hooks);
        $all_hooks = array_values(array_unique($hooks[1]));

        return [
            'code'             => $stripped !== '',
            'hooks'            => $all_hooks,
            'woo4etch_filters' => array_values(array_filter($all_hooks, static function ($h) {
                return strpos($h, 'woo4etch/') === 0;
            })),
        ];
    }

    /**
     * Whether any needle occurs in the haystack (cheap prefilter before regex).
     *
     * @param string            $haystack Content.
     * @param array<int,string> $needles  Literal substrings.
     */
    private static function contains_any($haystack, array $needles) {
        foreach ($needles as $needle) {
            if ($needle !== '' && strpos($haystack, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /* ------------------------------------------------------------------ *
     * WordPress layer
     * ------------------------------------------------------------------ */

    /**
     * Scan every post that can hold a layout: pages, posts, products,
     * Etch components (wp_block), templates and template parts, drafts
     * included. Read-only.
     *
     * @return array{posts: array<int, array{id: int, title: string, type: string, status: string, edit_url: string, findings: array}>, scanned: int, truncated: bool, files: array<string, array>}
     */
    public static function scan_site() {
        global $wpdb;

        $needles = [];
        foreach (self::rules() as $rule) {
            $needles = array_merge($needles, $rule['needles']);
        }
        $needles = array_values(array_unique($needles));

        $like = implode(' OR ', array_fill(0, count($needles), 'post_content LIKE %s'));
        $args = array_map(static function ($n) use ($wpdb) {
            return '%' . $wpdb->esc_like($n) . '%';
        }, $needles);

        $skip_types = implode(',', array_fill(0, count(self::SKIPPED_POST_TYPES), '%s'));
        $args       = array_merge($args, self::SKIPPED_POST_TYPES, [self::MAX_POSTS + 1]);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above; read-only admin report.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
             WHERE ({$like})
               AND post_type NOT IN ({$skip_types})
               AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
             ORDER BY post_type, ID
             LIMIT %d",
            $args
        ));

        $truncated = count((array) $rows) > self::MAX_POSTS;
        $posts     = [];
        foreach (array_slice((array) $rows, 0, self::MAX_POSTS) as $row) {
            $findings = self::scan_content((string) $row->post_content);
            if ($findings === []) {
                continue;
            }
            $posts[] = [
                'id'       => (int) $row->ID,
                'title'    => $row->post_title !== '' ? (string) $row->post_title : '#' . (int) $row->ID,
                'type'     => (string) $row->post_type,
                'status'   => (string) $row->post_status,
                'edit_url' => self::edit_url((int) $row->ID, (string) $row->post_type),
                'findings' => $findings,
            ];
        }

        $files = [];
        foreach (self::customization_files() as $label => $path) {
            if (is_readable($path)) {
                $result = self::scan_php((string) file_get_contents($path)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
                if ($result['code']) {
                    $files[$label] = $result;
                }
            }
        }

        return [
            'posts'     => $posts,
            'scanned'   => count((array) $rows),
            'truncated' => $truncated,
            'files'     => $files,
        ];
    }

    /**
     * The customization files Woo4Etch loads.
     *
     * @return array<string,string> label => absolute path.
     */
    public static function customization_files() {
        $files = ['includes/customizations.php' => dirname(__FILE__) . '/customizations.php'];
        if (defined('WP_CONTENT_DIR')) {
            $files['wp-content/woo4etch-customizations.php'] = WP_CONTENT_DIR . '/woo4etch-customizations.php';
        }
        return $files;
    }

    /**
     * Where to open a finding: Etch's builder for pages, wp-admin otherwise.
     *
     * @param int    $id   Post ID.
     * @param string $type Post type.
     */
    private static function edit_url($id, $type) {
        if (in_array($type, ['wp_template', 'wp_template_part', 'wp_block'], true)) {
            $link = get_edit_post_link($id, 'raw');
            return is_string($link) ? $link : '';
        }
        $link = get_permalink($id);
        return is_string($link) && $link !== '' ? add_query_arg('etch', 'magic', $link) : '';
    }

    /**
     * What Etch offers on this site: its version and whether its WooCommerce
     * integration is there and on. Probed defensively; a failed probe reports
     * "not available".
     *
     * Woo4Etch does not check the Etch license or plan: Etch does that itself
     * (ADR 0047). The notices only remind the user to check it.
     *
     * @return array{etch_version: string, has_integration: bool, can_enable: bool, enabled: bool}
     */
    public static function etch_status() {
        $status = [
            'etch_version'    => '',
            'has_integration' => false,
            'can_enable'      => false,
            'enabled'         => false,
        ];

        if (defined('ETCH_PLUGIN_FILE') && function_exists('get_file_data')) {
            $data                   = get_file_data(ETCH_PLUGIN_FILE, ['Version' => 'Version']);
            $status['etch_version'] = (string) ($data['Version'] ?? '');
        }

        $integration = '\Etch\WooCommerce\Integration';
        try {
            if (class_exists($integration)) {
                $status['has_integration'] = true;
                $status['can_enable']      = method_exists($integration, 'can_be_enabled') && (bool) $integration::can_be_enabled();
                $status['enabled']         = method_exists($integration, 'is_enabled') && (bool) $integration::is_enabled();
            }
        } catch (\Throwable $e) {
            // Etch's internals changed; the report still works without the status.
            $status['can_enable'] = false;
            $status['enabled']    = false;
        }

        return $status;
    }

    /**
     * Whether the installed Etch ships the WooCommerce integration.
     *
     * @param array{etch_version: string, has_integration: bool} $status From etch_status().
     */
    public static function etch_is_ready(array $status) {
        return $status['has_integration']
            || ($status['etch_version'] !== '' && version_compare($status['etch_version'], self::ETCH_MIN_VERSION, '>='));
    }
}

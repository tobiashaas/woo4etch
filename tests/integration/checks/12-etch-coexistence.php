<?php
/**
 * Layer 4 — the 1.12 sunset: the migration report on a real database, and
 * Woo4Etch running next to Etch's own WooCommerce integration (Etch 1.9.0+).
 *
 * Coexistence matters because merchants migrate page by page, with both
 * plugins active for weeks. The question this check answers: does Woo4Etch's
 * `woocommerce_disable_compatibility_layer` (on by default) make Etch's
 * <woo:hook> print WooCommerce's add-to-cart form twice, or not at all?
 * Reading Etch 1.9.1 says no — HookSelection::select() only adds back
 * defaults that are *missing* from the hook — this proves it at runtime.
 *
 * Non-destructive: one private draft page, deleted in finally. Etch's
 * classes are internal; their assertions skip when Etch or its integration
 * is absent (CI has no Etch).
 *
 * @package Woo4Etch\Tests\Integration
 */

require __DIR__ . '/_lib.php';

echo "12 Etch coexistence + migration report\n";

w4e_it(class_exists('Woo4Etch_Migration'), 'Woo4Etch_Migration loaded');
w4e_it(class_exists('Woo4Etch_Sunset'), 'Woo4Etch_Sunset loaded');
if (!class_exists('Woo4Etch_Migration') || !class_exists('WooCommerce')) {
    w4e_it_done();
}

/* ---- Migration report against the real database ---- */

$page_id = 0;
try {
    $page_id = wp_insert_post([
        'post_type'    => 'page',
        'post_status'  => 'private',
        'post_title'   => 'w4e-it migration probe',
        'post_content' => '<!-- wp:paragraph --><p>[woo_price] {options.cart_count} {this.sku}</p><!-- /wp:paragraph -->'
            . '<!-- wp:html --><div data-w4e-hook="woocommerce_single_product_summary"></div><!-- /wp:html -->',
    ], true);
    w4e_it(!is_wp_error($page_id) && $page_id > 0, 'probe page created');

    $scan  = Woo4Etch_Migration::scan_site();
    $found = null;
    foreach ($scan['posts'] as $post) {
        if ($post['id'] === (int) $page_id) {
            $found = $post;
        }
    }
    w4e_it($found !== null, 'scan_site() finds the probe page');
    $items = $found ? array_map(static function ($f) {
        return $f['rule'] . ':' . $f['item'];
    }, $found['findings']) : [];
    foreach (['shortcode:woo_price', 'option_key:cart_count', 'product_key:sku', 'marker:hook'] as $expected) {
        w4e_it(in_array($expected, $items, true), "probe finding {$expected}");
    }
    w4e_it(is_array($scan['files']), 'customization files reported as a list');
    printf("  info scanned %d candidate post(s), %d with findings, %d snippet file(s)\n", $scan['scanned'], count($scan['posts']), count($scan['files']));
} finally {
    if ($page_id && !is_wp_error($page_id)) {
        wp_delete_post($page_id, true);
    }
}

/* ---- What Etch offers ---- */

$status = Woo4Etch_Migration::etch_status();
w4e_it_equals(['etch_version', 'has_integration', 'can_enable', 'enabled'], array_keys($status), 'etch_status() shape (no license or plan probing)');
printf("  info Etch %s, integration %s\n", $status['etch_version'] ?: '-', $status['enabled'] ? 'on' : ($status['has_integration'] ? 'off' : 'absent'));

$m = Woo4Etch_Sunset::messages($status, Woo4Etch_Sunset::summary());
w4e_it($m['lines'] !== [], 'sunset messages render for this site');

/* ---- Coexistence: Etch's hook block with Woo4Etch active ---- */

if (!$status['enabled'] || !class_exists('\Etch\WooCommerce\HookRenderer')) {
    w4e_it_skip('Etch WooCommerce integration not enabled: coexistence assertions');
    w4e_it_done();
}

$disabled = (bool) apply_filters('woocommerce_disable_compatibility_layer', false);
printf("  info woocommerce_disable_compatibility_layer = %s (Woo4Etch default: true)\n", $disabled ? 'true' : 'false');

$products = wc_get_products(['type' => 'simple', 'status' => 'publish', 'limit' => 1, 'stock_status' => 'instock']);
if ($products === []) {
    w4e_it_skip('no published in-stock simple product: hook render assertions');
    w4e_it_done();
}
$product = $products[0];

// The Product Starter's add-to-cart: summary hook at priority 30 only.
$render = static function ($only, $from, $to) use ($product) {
    $renderer = new \Etch\WooCommerce\HookRenderer();
    return $renderer->render(
        'woocommerce_single_product_summary',
        new \Etch\WooCommerce\HookSelection($only, $from, $to),
        new \Etch\WooCommerce\HookContext($product->get_id())
    );
};

$form = $render('all', 30, 30);
w4e_it_equals(1, substr_count($form, 'single_add_to_cart_button'), '<woo:hook> summary @30 prints exactly one add-to-cart button');
w4e_it_equals(1, preg_match_all('/<form[^>]+class="[^"]*\bcart\b/', $form), '... inside exactly one form.cart');

$all = $render('all', null, null);
w4e_it_equals(1, substr_count($all, 'single_add_to_cart_button'), '<woo:hook> summary (all) prints the button once');
w4e_it(strpos($all, 'product_title') !== false, '... and WooCommerce\'s title, as a classic theme would');

$ext = $render('extensions', null, null);
w4e_it_equals(0, substr_count($ext, 'single_add_to_cart_button'), 'only="extensions" leaves WooCommerce\'s own form out');
w4e_it(strpos($ext, 'product_title') === false, 'only="extensions" leaves WooCommerce\'s title out');

// Rendering twice must not leave callbacks behind (carry_over_changes).
// The quantity field's id is a uniqid(); compare without it.
$strip = static function ($html) {
    return preg_replace('/quantity_[0-9a-f]+/', 'quantity_X', $html);
};
$again = $render('all', 30, 30);
w4e_it_equals($strip($form), $strip($again), 'a second render prints the same (no callbacks piled up)');

w4e_it_done();

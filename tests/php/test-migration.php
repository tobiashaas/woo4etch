<?php
/**
 * Migration report (1.12, sunset): the pure scanner rules and the notice
 * messages. A false negative here means a merchant deactivates Woo4Etch and
 * a page silently loses content, so the checks lean on what must be found.
 *
 * @package Woo4Etch\Tests
 */

function w4e_find(array $rows, $rule, $item) {
    foreach ($rows as $row) {
        if ($row['rule'] === $rule && $row['item'] === $item) {
            return $row;
        }
    }
    return null;
}

function w4e_test_migration() {
    w4e_section('Migration scanner: rules');

    $content = '<!-- wp:etch/element {"attributes":{"data-w4e-hook":"woocommerce_single_product_summary","data-w4e-product":"{this.id}"}} /-->'
        . '<p>[woo_price] [woo_price format="plain"] [do_action hook="x"][/do_action] [woocommerce_cart]</p>'
        . '{options.cart_count} {options.cart_items} {options.order.number}'
        . '{this.price} {this.sale_percentage} {this.woo.price} {this.product_type} {this.meta._price}'
        . '{item.sku} {item.price} {item.woo.sku}';

    $rows = Woo4Etch_Migration::scan_content($content);

    $price = w4e_find($rows, 'shortcode', 'woo_price');
    w4e_check($price !== null, 'finds [woo_price]');
    w4e_equals(2, $price ? $price['count'] : 0, 'counts [woo_price] with and without attributes');
    w4e_equals('{this.woo.price} (or {this.woo.price_html})', $price ? $price['replacement'] : '', '[woo_price] maps to this.woo.price');
    w4e_equals(1, ($r = w4e_find($rows, 'shortcode', 'do_action')) ? $r['count'] : 0, 'counts [do_action] opener, not its [/do_action] closer');
    w4e_check(w4e_find($rows, 'shortcode', 'woocommerce_cart') === null, 'WooCommerce-native [woocommerce_cart] is not reported (it survives Woo4Etch)');

    w4e_check(w4e_find($rows, 'marker', 'hook') !== null, 'finds data-w4e-hook');
    w4e_check(w4e_find($rows, 'marker', 'product') !== null, 'finds data-w4e-product');

    $count = w4e_find($rows, 'option_key', 'cart_count');
    w4e_equals('{woo.cart.count}', $count ? $count['replacement'] : '', 'options.cart_count maps to woo.cart.count');
    w4e_check(w4e_find($rows, 'option_key', 'order') !== null, 'finds options.order inside a longer path');

    w4e_check(w4e_find($rows, 'product_key', 'price') !== null, 'finds {this.price}');
    w4e_check(w4e_find($rows, 'product_key', 'sale_percentage') !== null, 'finds {this.sale_percentage}');
    w4e_equals(1, ($r = w4e_find($rows, 'product_key', 'price')) ? $r['count'] : 0, '{this.woo.price} is Etch-native and not counted');
    w4e_check(w4e_find($rows, 'product_key', 'product_type') === null, '{this.product_type} (Etch taxonomy list) is not reported');

    $sku = w4e_find($rows, 'loop_product_key', 'sku');
    w4e_check($sku !== null && $sku['severity'] === Woo4Etch_Migration::REVIEW, '{item.sku} is reported for review');
    w4e_equals(1, $sku ? $sku['count'] : 0, '{item.woo.sku} is Etch-native and not counted');
    w4e_check(w4e_find($rows, 'loop_product_key', 'price') === null, '{item.price} is not reported (an Etch cart line has it too)');

    w4e_equals(Woo4Etch_Migration::BREAKS, $rows[0]['severity'], 'breaking findings sort first');
    w4e_equals([], Woo4Etch_Migration::scan_content('<p>{this.title} {woo.cart.count} <woo:hook name="x" /></p>'), 'pure Etch content has no findings');
    w4e_equals([], Woo4Etch_Migration::scan_content(''), 'empty content has no findings');

    // Every registered Woo4Etch shortcode is covered by a rule, and every
    // mapping names a registered shortcode (no stale entries).
    $registered = Woo4Etch_Migration::woo4etch_shortcodes();
    foreach ($registered as $tag) {
        w4e_check(w4e_find(Woo4Etch_Migration::scan_content('[' . $tag . ']'), 'shortcode', $tag) !== null, "rule finds [{$tag}]");
    }
    foreach (array_keys(Woo4Etch_Migration::shortcode_replacements()) as $tag) {
        w4e_check(in_array($tag, $registered, true), "mapping for [{$tag}] names a registered Woo4Etch shortcode");
    }

    w4e_section('Migration scanner: customization files');

    $skeleton = file_get_contents(WOO4ETCH_PLUGIN_DIR . '/includes/customizations.php');
    w4e_equals(false, Woo4Etch_Migration::scan_php($skeleton)['code'], 'the shipped customizations.php skeleton counts as empty');

    $php = "<?php\nif (!defined('ABSPATH')) { exit; }\n// add_action('commented_out', 'x');\nadd_action('woocommerce_before_add_to_cart_form', 'badges');\nadd_filter( \"woo4etch/enable_buy_now\", '__return_false' );\n";
    $res = Woo4Etch_Migration::scan_php($php);
    w4e_equals(true, $res['code'], 'a file with snippets counts as code');
    w4e_equals(['woocommerce_before_add_to_cart_form', 'woo4etch/enable_buy_now'], $res['hooks'], 'lists hooked names, ignores comments');
    w4e_equals(['woo4etch/enable_buy_now'], $res['woo4etch_filters'], 'flags woo4etch/ filters');

    w4e_section('Sunset messages');

    $base = ['etch_version' => '1.9.1', 'has_integration' => true, 'can_enable' => true, 'enabled' => true];

    $m = Woo4Etch_Sunset::messages($base, ['posts' => 0, 'files' => 0]);
    w4e_equals('info', $m['level'], 'ready site with nothing left: info');
    $all = implode(' ', $m['lines']);
    w4e_check(strpos($all, 'Check your Etch license') !== false, 'always reminds to check the Etch license (Etch checks it itself)');
    w4e_check(strpos($all, 'keep Woo4Etch active') !== false, '... and says Woo4Etch keeps working meanwhile');
    w4e_check(strpos($all, 'backup') !== false, 'always asks for a backup');
    w4e_check(strpos($all, 'expect the odd gap or error') !== false, 'says not every shop variant is covered');

    $m = Woo4Etch_Sunset::messages($base, null);
    w4e_check(strpos(implode(' ', $m['lines']), 'Run the migration report') !== false, 'no scan yet: asks to run the report');

    $m = Woo4Etch_Sunset::messages(array_merge($base, ['enabled' => false]), ['posts' => 3, 'files' => 1]);
    w4e_equals('warning', $m['level'], 'findings left: warning');
    w4e_check(strpos(implode(' ', $m['lines']), 'Experimental') !== false, 'integration off: points to the setting');

    $old = ['etch_version' => '1.8.3', 'has_integration' => false, 'can_enable' => false, 'enabled' => false];
    $m   = Woo4Etch_Sunset::messages($old, null);
    w4e_check(strpos($m['lines'][0], '1.9.0') !== false, 'Etch below 1.9: asks to update Etch first');
    w4e_equals(false, Woo4Etch_Migration::etch_is_ready($old), 'Etch 1.8.3 is not ready');
    w4e_equals(true, Woo4Etch_Migration::etch_is_ready(array_merge($old, ['etch_version' => '1.9.0'])), 'Etch 1.9.0 is ready');
}

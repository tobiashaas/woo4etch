<?php
/**
 * Sunset notices: Woo4Etch is archived now that Etch ships its own
 * WooCommerce integration (Etch 1.9.0). Tells the merchant once in wp-admin
 * and once in the Etch builder, with what to do before migrating: check the
 * Etch license (WooCommerce authoring is not in every Etch plan; Etch checks
 * that itself, Woo4Etch only reminds) and take a backup.
 *
 * Nothing here changes how the shop renders. Woo4Etch keeps working exactly
 * as before until the merchant deactivates it.
 *
 * @package Woo4Etch
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin notice, builder banner and the messages both share.
 */
final class Woo4Etch_Sunset {

    /** User meta: the Woo4Etch version whose admin notice the user dismissed. */
    const DISMISS_META = 'woo4etch_sunset_dismissed';

    /** Transient: summary of the last migration scan (posts, files, at). */
    const SUMMARY_TRANSIENT = 'woo4etch_migration_summary';

    /** Where the archived repository and its migration guide live. */
    const GUIDE_URL = 'https://github.com/tobiashaas/woo4etch/blob/main/MIGRATION.md';

    public static function init() {
        add_action('admin_notices', [__CLASS__, 'render_admin_notice']);
        add_action('admin_post_woo4etch_dismiss_sunset', [__CLASS__, 'handle_dismiss']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_builder_banner'], 100);
    }

    /**
     * The messages, as plain data so the CLI tests can check every branch.
     *
     * @param array{etch_version: string, has_integration: bool, can_enable: bool, enabled: bool} $status  Woo4Etch_Migration::etch_status().
     * @param array{posts: int, files: int}|null                                                             $summary Last scan, or null when none ran.
     * @return array{level: string, headline: string, lines: array<int,string>}
     *         level: 'warning' when deactivating Woo4Etch now would break something, else 'info'.
     */
    public static function messages(array $status, $summary) {
        $lines = [];
        $level = 'info';

        $ready = Woo4Etch_Migration::etch_is_ready($status);
        if (!$ready) {
            $lines[] = sprintf(
                /* translators: %s: Etch version */
                __('Update Etch to %s or later first: that is the release with the WooCommerce integration.', 'woo4etch'),
                Woo4Etch_Migration::ETCH_MIN_VERSION
            );
        } elseif ($status['has_integration'] && !$status['can_enable']) {
            $lines[] = __('Etch\'s WooCommerce integration cannot run on this site yet: it needs WordPress 6.5 and WooCommerce 9.0 or later.', 'woo4etch');
        } elseif ($status['can_enable'] && !$status['enabled']) {
            $lines[] = __('Etch\'s WooCommerce integration is switched off. Switch it on under Etch → Settings → Experimental → WooCommerce Integration.', 'woo4etch');
        }

        $lines[] = __('Check your Etch license before you continue: WooCommerce authoring in Etch is not part of every plan, and Etch checks it itself. If your plan does not include it, keep Woo4Etch active and everything keeps working as it does today.', 'woo4etch');
        $lines[] = __('Take a full backup before you migrate. There are countless ways to build a shop with Woo4Etch, and this migration path cannot cover every one of them: expect the odd gap or error, and check each page after you rebuild it.', 'woo4etch');

        if ($summary === null) {
            $lines[] = __('Run the migration report to see which pages, templates and components still depend on Woo4Etch.', 'woo4etch');
        } elseif ($summary['posts'] > 0 || $summary['files'] > 0) {
            $level   = 'warning';
            $lines[] = sprintf(
                /* translators: 1: number of posts, 2: number of files */
                __('The last migration report found %1$d item(s) and %2$d customization file(s) that stop working when Woo4Etch is deactivated.', 'woo4etch'),
                (int) $summary['posts'],
                (int) $summary['files']
            );
        } else {
            $lines[] = __('The last migration report found nothing that depends on Woo4Etch. Once your shop runs on Etch\'s integration, you can deactivate Woo4Etch.', 'woo4etch');
        }

        return [
            'level'    => $level,
            'headline' => __('Woo4Etch is retired: Etch now has its own WooCommerce integration.', 'woo4etch'),
            'lines'    => $lines,
        ];
    }

    /**
     * Summary of the last scan, or null.
     *
     * @return array{posts: int, files: int}|null
     */
    public static function summary() {
        $summary = get_transient(self::SUMMARY_TRANSIENT);
        return is_array($summary) && isset($summary['posts'], $summary['files'])
            ? ['posts' => (int) $summary['posts'], 'files' => (int) $summary['files']]
            : null;
    }

    /**
     * Remember a scan's result for the notices.
     *
     * @param array{posts: array, files: array} $scan Woo4Etch_Migration::scan_site().
     */
    public static function remember(array $scan) {
        set_transient(self::SUMMARY_TRANSIENT, [
            'posts' => count($scan['posts']),
            'files' => count($scan['files']),
            'at'    => time(),
        ], WEEK_IN_SECONDS);
    }

    private static function capability() {
        return apply_filters('woo4etch/admin_capability', 'manage_woocommerce');
    }

    /**
     * URL of the Migration tab.
     */
    public static function report_url() {
        return admin_url('admin.php?page=' . Woo4Etch_Admin::PAGE_SLUG . '&tab=migration');
    }

    /**
     * One dismissible notice in wp-admin, until dismissed for this version.
     * Always shown on the Woo4Etch page itself (not dismissible there).
     */
    public static function render_admin_notice() {
        if (!current_user_can(self::capability())) {
            return;
        }
        $screen     = function_exists('get_current_screen') ? get_current_screen() : null;
        $on_w4e     = $screen && strpos((string) $screen->id, Woo4Etch_Admin::PAGE_SLUG) !== false;
        $dismissed  = get_user_meta(get_current_user_id(), self::DISMISS_META, true) === Woo4Etch::VERSION;
        if ($dismissed && !$on_w4e) {
            return;
        }
        // The Migration tab prints the same messages after its fresh scan.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
        if ($on_w4e && isset($_GET['tab']) && 'migration' === $_GET['tab']) {
            return;
        }
        if (!$on_w4e && !in_array($screen ? $screen->id : '', ['dashboard', 'plugins', 'update-core'], true)) {
            return;
        }

        $m = self::messages(Woo4Etch_Migration::etch_status(), self::summary());
        ?>
        <div class="notice notice-<?php echo esc_attr($m['level']); ?>">
            <p><strong><?php echo esc_html($m['headline']); ?></strong></p>
            <?php foreach ($m['lines'] as $line) : ?>
                <p><?php echo esc_html($line); ?></p>
            <?php endforeach; ?>
            <p>
                <?php if (!$on_w4e) : ?>
                    <a class="button button-primary" href="<?php echo esc_url(self::report_url()); ?>"><?php esc_html_e('Open the migration report', 'woo4etch'); ?></a>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url(self::GUIDE_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Migration guide', 'woo4etch'); ?></a>
                <?php if (!$on_w4e) : ?>
                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=woo4etch_dismiss_sunset'), 'woo4etch_dismiss_sunset')); ?>"><?php esc_html_e('Dismiss', 'woo4etch'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <?php
    }

    public static function handle_dismiss() {
        if (!current_user_can(self::capability())) {
            wp_die(esc_html__('You do not have permission to do this.', 'woo4etch'));
        }
        check_admin_referer('woo4etch_dismiss_sunset');
        update_user_meta(get_current_user_id(), self::DISMISS_META, Woo4Etch::VERSION);
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    /**
     * A small banner in the Etch builder (?etch=magic). Etch's builder page
     * runs wp_head/wp_footer (utils/blank-template.php in Etch 1.9.1), so a
     * footer script reaches it. Dismissal lives in localStorage per version:
     * no request, no server state.
     */
    public static function enqueue_builder_banner() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the page Etch renders.
        if (!isset($_GET['etch']) || 'magic' !== $_GET['etch'] || !current_user_can(self::capability())) {
            return;
        }
        if (!apply_filters('woo4etch/builder_sunset_banner', true)) {
            return;
        }

        $m = self::messages(Woo4Etch_Migration::etch_status(), self::summary());

        wp_register_script('woo4etch-sunset-banner', '', [], Woo4Etch::VERSION, true);
        wp_enqueue_script('woo4etch-sunset-banner');
        wp_add_inline_script('woo4etch-sunset-banner', 'window.w4eSunset = ' . wp_json_encode([
            'key'       => 'woo4etch-sunset-' . Woo4Etch::VERSION,
            'level'     => $m['level'],
            'headline'  => $m['headline'],
            'lines'     => $m['lines'],
            'reportUrl' => self::report_url(),
            'report'    => __('Migration report', 'woo4etch'),
            'dismiss'   => __('Got it', 'woo4etch'),
        ]) . ';' . self::banner_js());
    }

    /**
     * The banner script: plain DOM, fixed at the bottom left, above Etch's UI.
     */
    private static function banner_js() {
        return <<<'JS'
(function () {
  var c = window.w4eSunset;
  if (!c) return;
  try { if (localStorage.getItem(c.key)) return; } catch (e) {}
  function show() {
    var box = document.createElement('div');
    box.setAttribute('role', 'status');
    box.style.cssText = 'position:fixed;left:16px;bottom:16px;z-index:2147483000;max-width:420px;padding:14px 16px;'
      + 'background:#fff;color:#1d2327;font:13px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;'
      + 'border-left:4px solid ' + (c.level === 'warning' ? '#dba617' : '#2271b1') + ';border-radius:6px;'
      + 'box-shadow:0 6px 24px rgba(0,0,0,.25);';
    var h = document.createElement('strong');
    h.textContent = c.headline;
    h.style.display = 'block';
    box.appendChild(h);
    c.lines.forEach(function (line) {
      var p = document.createElement('p');
      p.textContent = line;
      p.style.margin = '6px 0 0';
      box.appendChild(p);
    });
    var row = document.createElement('p');
    row.style.cssText = 'margin:10px 0 0;display:flex;gap:12px;align-items:center;';
    var a = document.createElement('a');
    a.href = c.reportUrl;
    a.target = '_blank';
    a.rel = 'noopener';
    a.textContent = c.report;
    a.style.cssText = 'color:#2271b1;text-decoration:underline;';
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = c.dismiss;
    b.style.cssText = 'margin-left:auto;padding:4px 10px;border:1px solid #2271b1;border-radius:4px;background:#2271b1;color:#fff;cursor:pointer;';
    b.addEventListener('click', function () {
      try { localStorage.setItem(c.key, '1'); } catch (e) {}
      box.remove();
    });
    row.appendChild(a);
    row.appendChild(b);
    box.appendChild(row);
    document.body.appendChild(box);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', show); else show();
})();
JS;
    }
}

<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_theme_family(): string
{
    $theme = wp_get_theme();
    $hay = strtolower($theme->get('Name') . ' ' . $theme->get('Template') . ' ' . $theme->get_stylesheet());
    if (strpos($hay, 'avada') !== false || strpos($hay, 'fusion') !== false) {
        return 'avada';
    }
    if (strpos($hay, 'divi') !== false || strpos($hay, 'extra') !== false) {
        return 'divi';
    }
    if (strpos($hay, 'elementor') !== false || is_plugin_active('elementor/elementor.php')) {
        return 'elementor';
    }
    if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
        return 'block';
    }
    return 'classic';
}

function sun_mcp_optimizer_scheme_hint(array $owners, string $theme_family, array $inventory): string
{
    $active = [];
    foreach ($inventory['optimizers'] as $row) {
        if (!empty($row['active'])) {
            $active[] = (string) $row['label'];
        }
    }
    $server = strtolower((string) ($inventory['server']['software'] ?? ''));
    if (in_array('LiteSpeed Cache', $active, true) || strpos($server, 'litespeed') !== false) {
        return 'litespeed';
    }
    if (in_array('WP Rocket', $active, true)) {
        return 'rocket-owned';
    }
    $builder = in_array($theme_family, ['avada', 'divi', 'elementor'], true);
    $has_owner = ($owners['html_cache'] ?? 'none') !== 'none' || ($owners['images'] ?? 'none') !== 'none';
    if ($builder && $has_owner) {
        return 'builder-cache';
    }
    if (($owners['html_cache'] ?? 'none') !== 'none') {
        return 'cache-light';
    }
    if (($owners['html_cache'] ?? 'none') === 'none' && ($owners['images'] ?? 'none') === 'none') {
        return 'plain';
    }
    return 'unmatched';
}

function sun_mcp_optimizer_html_signals(string $html): array
{
    $js_files = [];
    if (preg_match_all('/<script[^>]+src=[\'"]([^\'"]+)[\'"][^>]*>/i', $html, $scripts)) {
        $js_files = $scripts[1];
    }
    $joined_js = strtolower(implode(' ', $js_files));
    $lower = strtolower($html);
    $inline_needles = [
        'metrika' => ['mc.yandex', 'ym(', 'yandex_metrika'],
        'gtm' => ['googletagmanager', 'gtag('],
        'calltracking' => ['callibri', 'calltouch', 'roistat'],
    ];
    $inline = [];
    foreach ($inline_needles as $name => $needles) {
        $in_file = false;
        foreach ($needles as $needle) {
            if (strpos($joined_js, $needle) !== false) {
                $in_file = true;
                break;
            }
        }
        $in_html = false;
        foreach ($needles as $needle) {
            if (strpos($lower, $needle) !== false) {
                $in_html = true;
                break;
            }
        }
        $inline[$name] = $in_html && !$in_file;
    }
    return [
        'form' => (bool) preg_match('/<form[\s>]/i', $html),
        'slider' => (stripos($html, 'swiper') !== false || stripos($html, 'slider') !== false),
        'menu' => (stripos($html, 'menu') !== false),
        'captcha' => (stripos($html, 'recaptcha') !== false || stripos($html, 'captcha') !== false),
        'html2canvas' => (stripos($html, 'html2canvas') !== false),
        'cart' => (stripos($html, 'woocommerce') !== false || stripos($html, 'cart') !== false),
        'metrika_file' => (strpos($joined_js, 'mc.yandex') !== false),
        'gtm_file' => (strpos($joined_js, 'googletagmanager') !== false || strpos($joined_js, 'gtag/js') !== false),
        'calltracking_file' => (strpos($joined_js, 'callibri') !== false || strpos($joined_js, 'calltouch') !== false || strpos($joined_js, 'roistat') !== false),
        'inline' => $inline,
    ];
}

function sun_mcp_optimizer_risk_row(string $step, string $decision, string $risk, string $reason): array
{
    return [
        'step' => $step,
        'decision' => $decision,
        'risk' => $risk,
        'reason' => $reason,
    ];
}

function sun_mcp_optimizer_add_sample_url(array &$urls, string $url, int $limit): void
{
    if (count($urls) >= $limit) {
        return;
    }
    $norm = sun_mcp_optimizer_normalize_url($url);
    if (!sun_mcp_optimizer_is_same_site($norm)) {
        return;
    }
    foreach ($urls as $have) {
        if (untrailingslashit($have) === untrailingslashit($norm)) {
            return;
        }
    }
    $urls[] = $norm;
}

function sun_mcp_optimizer_sample_urls(int $limit = 6): array
{
    $limit = max(1, min(8, $limit));
    $urls = [];
    sun_mcp_optimizer_add_sample_url($urls, home_url('/'), $limit);

    $needles = ['kontakt', 'contact', 'ceny', 'price', 'uslug', 'stati', 'blog', 'form'];
    foreach ($needles as $needle) {
        $found = get_posts([
            'post_type' => ['page', 'post'],
            'post_status' => 'publish',
            's' => $needle,
            'numberposts' => 1,
        ]);
        if ($found) {
            $link = get_permalink($found[0]);
            if (is_string($link)) {
                sun_mcp_optimizer_add_sample_url($urls, $link, $limit);
            }
        }
    }

    $posts = get_posts([
        'post_type' => 'post',
        'post_status' => 'publish',
        'numberposts' => 1,
    ]);
    if ($posts) {
        $link = get_permalink($posts[0]);
        if (is_string($link)) {
            sun_mcp_optimizer_add_sample_url($urls, $link, $limit);
        }
    }

    $pages = get_posts([
        'post_type' => 'page',
        'post_status' => 'publish',
        'numberposts' => 8,
        'orderby' => 'menu_order title',
        'order' => 'ASC',
    ]);
    $front = (int) get_option('page_on_front');
    foreach ($pages as $page) {
        if ((int) $page->ID === $front) {
            continue;
        }
        $link = get_permalink($page);
        if (is_string($link)) {
            sun_mcp_optimizer_add_sample_url($urls, $link, $limit);
        }
    }

    if (function_exists('wc_get_page_permalink')) {
        foreach (['shop', 'cart'] as $wc_page) {
            $link = wc_get_page_permalink($wc_page);
            if (is_string($link) && $link !== '') {
                sun_mcp_optimizer_add_sample_url($urls, $link, $limit);
            }
        }
    }

    foreach (get_post_types(['public' => true], 'names') as $type) {
        if (in_array($type, ['post', 'page', 'attachment'], true)) {
            continue;
        }
        $items = get_posts([
            'post_type' => $type,
            'post_status' => 'publish',
            'numberposts' => 1,
        ]);
        if ($items) {
            $link = get_permalink($items[0]);
            if (is_string($link)) {
                sun_mcp_optimizer_add_sample_url($urls, $link, $limit);
            }
        }
    }

    return $urls;
}

function sun_mcp_optimizer_preflight(array $input)
{
    $inventory = sun_mcp_optimizer_inventory();
    $owners = sun_mcp_optimizer_owners();
    $backup = sun_mcp_optimizer_backup_status($input);
    $theme_family = sun_mcp_optimizer_theme_family();
    $scheme = sun_mcp_optimizer_scheme_hint($owners, $theme_family, $inventory);
    $shop = class_exists('WooCommerce') || is_plugin_active('woocommerce/woocommerce.php');
    $builder = in_array($theme_family, ['avada', 'divi', 'elementor'], true);

    $urls = [];
    if (!empty($input['urls']) && is_array($input['urls'])) {
        foreach ($input['urls'] as $url) {
            $norm = sun_mcp_optimizer_normalize_url((string) $url);
            if (sun_mcp_optimizer_is_same_site($norm)) {
                sun_mcp_optimizer_add_sample_url($urls, $norm, 8);
            }
        }
    }
    if (!$urls) {
        $urls = sun_mcp_optimizer_sample_urls();
    }

    $pages = [];
    $signals = [
        'form' => false,
        'slider' => false,
        'captcha' => false,
        'html2canvas' => false,
        'cart' => false,
        'inline_third_party' => false,
        'third_party_files' => false,
    ];
    foreach ($urls as $url) {
        $page = sun_mcp_optimizer_page_html($url);
        if (is_wp_error($page)) {
            $pages[] = [
                'url' => $url,
                'ok' => false,
                'error' => $page->get_error_message(),
            ];
            continue;
        }
        $found = sun_mcp_optimizer_html_signals($page['html']);
        $pages[] = [
            'url' => $url,
            'ok' => true,
            'status' => $page['status'],
            'signals' => $found,
        ];
        foreach (['form', 'slider', 'captcha', 'html2canvas', 'cart'] as $key) {
            if (!empty($found[$key])) {
                $signals[$key] = true;
            }
        }
        if (!empty($found['metrika_file']) || !empty($found['gtm_file']) || !empty($found['calltracking_file'])) {
            $signals['third_party_files'] = true;
        }
        foreach ($found['inline'] as $is_inline) {
            if ($is_inline) {
                $signals['inline_third_party'] = true;
            }
        }
    }

    $write_blocked = [];
    if (empty($backup['fresh'])) {
        $write_blocked[] = 'No fresh readable backup. Writes stay blocked.';
    }

    $rows = [];
    $rows[] = sun_mcp_optimizer_risk_row(
        'backup',
        empty($backup['fresh']) ? 'skip' : 'do',
        empty($backup['fresh']) ? 'high' : 'low',
        empty($backup['fresh']) ? 'Without a fresh backup optimization must not write.' : 'Fresh backup is recorded.'
    );
    $rows[] = sun_mcp_optimizer_risk_row(
        'second-html-cache',
        'skip',
        'high',
        'A second HTML cache can serve stale pages or break admin and forms.'
    );
    $rows[] = sun_mcp_optimizer_risk_row(
        'images-webp-gaps',
        'do',
        'low',
        'Fill missing WebP through the current image owner. Check HTML, not only disk.'
    );
    $rows[] = sun_mcp_optimizer_risk_row(
        'lcp-lazy-dimensions',
        'do',
        'medium',
        'Safe if the first screen stays without lazy and the LCP image is identified.'
    );
    $rows[] = sun_mcp_optimizer_risk_row(
        'lazy-below-fold',
        $signals['slider'] ? 'later' : 'do',
        $signals['slider'] ? 'medium' : 'low',
        $signals['slider'] ? 'A slider is present. Lazy can hide the first slide if the first screen is guessed wrong.' : 'Lazy below the fold is usually safe after a first-screen check.'
    );

    $compiler = ($owners['theme_compiler'] ?? 'none') !== 'none';
    $rows[] = sun_mcp_optimizer_risk_row(
        'minify',
        ($compiler || ($owners['minify'] ?? 'none') !== 'none') ? 'skip' : 'later',
        ($compiler || ($owners['minify'] ?? 'none') !== 'none') ? 'high' : 'medium',
        $compiler
            ? 'Theme compiler already concatenates scripts. A second minify engine can break the theme.'
            : ((($owners['minify'] ?? 'none') !== 'none')
                ? 'Minify already has an owner. Do not enable a second engine.'
                : 'Minify is free, but only after cache and page checks.')
    );

    $rows[] = sun_mcp_optimizer_risk_row(
        'unused-css-inside-files',
        'skip',
        'high',
        $builder
            ? 'Builder unused CSS often breaks menus, popups and sliders. Not on the first pass.'
            : 'Used CSS needs a visual check and safelist. Not before the safe layer is verified.'
    );

    $rows[] = sun_mcp_optimizer_risk_row(
        'dequeue-whole-unused-files',
        'later',
        'medium',
        'Drop a whole file only after page-check shows the template does not need it.'
    );

    if ($signals['html2canvas']) {
        $rows[] = sun_mcp_optimizer_risk_row(
            'dequeue-html2canvas',
            'later',
            'medium',
            'html2canvas may feed a price or screenshot feature. Do not drop it until that page is checked.'
        );
    }

    if ($signals['third_party_files']) {
        $rows[] = sun_mcp_optimizer_risk_row(
            'delay-third-party-files',
            'later',
            'medium',
            'Delay can speed the first load and still break counters or widgets. Check after the change.'
        );
    }
    if ($signals['inline_third_party']) {
        $rows[] = sun_mcp_optimizer_risk_row(
            'delay-inline-third-party',
            'skip',
            'low',
            'Inline Metrika, GTM or calltracking is not a separate file. Current delay will not catch it.'
        );
    }
    if ($signals['captcha'] || $signals['form']) {
        $rows[] = sun_mcp_optimizer_risk_row(
            'delay-or-dequeue-captcha',
            'skip',
            'high',
            'Forms and captcha must keep working. Do not delay captcha on a form page without a live form check.'
        );
    }

    $rows[] = sun_mcp_optimizer_risk_row(
        'font-display-swap',
        'do',
        'low',
        'font-display swap is usually safe. Trimming weights is a separate later step.'
    );

    $rows[] = sun_mcp_optimizer_risk_row(
        'server-http2-static-cache',
        'later',
        'medium',
        'HTTP/2 and static Cache-Control are server edits. Backup server configs first. The plugin does not write nginx.'
    );

    if ($shop || $signals['cart']) {
        $rows[] = sun_mcp_optimizer_risk_row(
            'cache-warmup-shop',
            'later',
            'high',
            'Cart and account pages must stay out of aggressive cache warmup.'
        );
    }

    if (function_exists('fusion_reset_all_caches')) {
        $rows[] = sun_mcp_optimizer_risk_row(
            'theme-cache-purge',
            'later',
            'medium',
            'Avada cache reset can fail on FTP credentials. Have a manual purge path.'
        );
    }

    $do = [];
    $later = [];
    $skip = [];
    foreach ($rows as $row) {
        if ($row['decision'] === 'do') {
            $do[] = $row['step'];
        } elseif ($row['decision'] === 'later') {
            $later[] = $row['step'];
        } else {
            $skip[] = $row['step'];
        }
    }

    $profile = sprintf(
        'theme=%s compiler=%s cache=%s images=%s minify=%s unused=%s lazy=%s server=%s shop=%s',
        $theme_family,
        $owners['theme_compiler'] ?? 'none',
        $owners['html_cache'] ?? 'none',
        $owners['images'] ?? 'none',
        $owners['minify'] ?? 'none',
        $owners['unused_css'] ?? 'none',
        $owners['lazy'] ?? 'none',
        (string) ($inventory['server']['software'] ?? 'unknown'),
        $shop ? 'yes' : 'no'
    );

    return [
        'plugin_version' => SUN_MCP_OPTIMIZER_VERSION,
        'profile' => $profile,
        'theme_family' => $theme_family,
        'scheme_hint' => $scheme,
        'owners' => $owners,
        'backup' => [
            'fresh' => !empty($backup['fresh']),
            'path' => (string) ($backup['path'] ?? ''),
            'age_hours' => $backup['age_hours'] ?? null,
        ],
        'shop' => $shop,
        'signals' => $signals,
        'pages' => $pages,
        'write_allowed' => $write_blocked === [],
        'write_blocked' => $write_blocked,
        'risks' => $rows,
        'plan' => [
            'do' => $do,
            'later' => $later,
            'skip' => $skip,
        ],
        'note' => 'Read-only. Show this table before any write. Skill scheme rules can narrow the plan further. Plugin does not approve writes.',
    ];
}

<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_plugin_slug_from_url(string $url): string
{
    if (preg_match('#/wp-content/plugins/([^/]+)/#i', $url, $match)) {
        return strtolower((string) $match[1]);
    }
    return '';
}

function sun_mcp_optimizer_plugin_keep_slugs(): array
{
    return [
        'sun-mcp-optimizer',
        'mcp-adapter',
        'woocommerce',
        'wordpress-seo',
        'wordpress-seo-premium',
        'seo-by-rank-math',
        'seo-by-rank-math-pro',
        'wordfence',
        'akismet',
        'updraftplus',
        'contact-form-7',
        'wpforms-lite',
        'wpforms',
        'gravityforms',
        'flamingo',
    ];
}

function sun_mcp_optimizer_plugin_review_slugs(): array
{
    return [
        'hello-dolly',
        'hello.php',
    ];
}

function sun_mcp_optimizer_cache_plugin_slugs(): array
{
    return [
        'wp-optimize' => 'WP-Optimize',
        'wp-rocket' => 'WP Rocket',
        'litespeed-cache' => 'LiteSpeed Cache',
        'flying-press' => 'FlyingPress',
        'w3-total-cache' => 'W3 Total Cache',
        'cache-enabler' => 'Cache Enabler',
        'wp-super-cache' => 'WP Super Cache',
        'wp-fastest-cache' => 'WP Fastest Cache',
        'swift-performance' => 'Swift Performance',
    ];
}

function sun_mcp_optimizer_image_plugin_slugs(): array
{
    return [
        'wp-optimize' => 'WP-Optimize',
        'ewww-image-optimizer' => 'EWWW',
        'imagify' => 'Imagify',
        'shortpixel-image-optimiser' => 'ShortPixel',
        'webp-express' => 'WebP Express',
        'webp-converter-for-media' => 'Converter for Media',
    ];
}

function sun_mcp_optimizer_minify_plugin_slugs(): array
{
    return [
        'wp-optimize' => 'WP-Optimize',
        'autoptimize' => 'Autoptimize',
        'wp-rocket' => 'WP Rocket',
        'litespeed-cache' => 'LiteSpeed Cache',
        'perfmatters' => 'Perfmatters',
        'fast-velocity-minify' => 'Fast Velocity Minify',
        'merge-minify-refresh' => 'Merge + Minify + Refresh',
    ];
}

function sun_mcp_optimizer_active_plugin_rows(): array
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $all = get_plugins();
    $active = (array) get_option('active_plugins', []);
    $rows = [];
    foreach ($all as $file => $data) {
        if (!in_array($file, $active, true)) {
            continue;
        }
        $slug = strtolower((string) dirname($file));
        if ($slug === '.' || $slug === '') {
            $slug = strtolower((string) preg_replace('/\.php$/', '', $file));
        }
        $rows[] = [
            'file' => $file,
            'slug' => $slug,
            'name' => (string) ($data['Name'] ?? $file),
        ];
    }
    return $rows;
}

function sun_mcp_optimizer_overlap_group(array $active_slugs, array $known): array
{
    $found = [];
    foreach ($known as $slug => $label) {
        if (in_array($slug, $active_slugs, true)) {
            $found[] = $label;
        }
    }
    return array_values(array_unique($found));
}

function sun_mcp_optimizer_plugin_audit(array $pages): array
{
    $active = sun_mcp_optimizer_active_plugin_rows();
    $active_slugs = [];
    $names = [];
    foreach ($active as $row) {
        $active_slugs[] = $row['slug'];
        $names[$row['slug']] = $row['name'];
    }

    $ok_pages = [];
    foreach ($pages as $page) {
        if (!empty($page['ok']) && !empty($page['url'])) {
            $ok_pages[] = $page;
        }
    }
    $page_count = count($ok_pages);
    $asset_pages = [];
    foreach ($ok_pages as $page) {
        $urls = array_merge(
            is_array($page['css'] ?? null) ? $page['css'] : [],
            is_array($page['js'] ?? null) ? $page['js'] : []
        );
        $seen = [];
        foreach ($urls as $asset) {
            $slug = sun_mcp_optimizer_plugin_slug_from_url((string) $asset);
            if ($slug === '' || isset($seen[$slug])) {
                continue;
            }
            $seen[$slug] = true;
            if (!isset($asset_pages[$slug])) {
                $asset_pages[$slug] = [];
            }
            $asset_pages[$slug][] = (string) $page['url'];
        }
    }

    $keep = sun_mcp_optimizer_plugin_keep_slugs();
    $review_slugs = sun_mcp_optimizer_plugin_review_slugs();
    $loads_everywhere = [];
    foreach ($asset_pages as $slug => $urls) {
        $urls = array_values(array_unique($urls));
        if ($page_count > 0 && count($urls) >= $page_count && $page_count >= 2) {
            $loads_everywhere[] = [
                'slug' => $slug,
                'name' => $names[$slug] ?? $slug,
                'pages' => count($urls),
                'keep' => in_array($slug, $keep, true),
            ];
        }
    }

    $overlap = [];
    $cache = sun_mcp_optimizer_overlap_group($active_slugs, sun_mcp_optimizer_cache_plugin_slugs());
    if (count($cache) >= 2) {
        $overlap[] = ['task' => 'HTML-кэш', 'plugins' => $cache];
    }
    $images = sun_mcp_optimizer_overlap_group($active_slugs, sun_mcp_optimizer_image_plugin_slugs());
    if (count($images) >= 2) {
        $overlap[] = ['task' => 'картинки / WebP', 'plugins' => $images];
    }
    $minify = sun_mcp_optimizer_overlap_group($active_slugs, sun_mcp_optimizer_minify_plugin_slugs());
    if (count($minify) >= 2) {
        $overlap[] = ['task' => 'минификация', 'plugins' => $minify];
    }

    $leftover = [];
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    foreach (sun_mcp_optimizer_known_optimizers() as $file => $label) {
        $path = WP_PLUGIN_DIR . '/' . $file;
        if (file_exists($path) && !is_plugin_active($file)) {
            $leftover[] = $label;
        }
    }

    $review = [];
    foreach ($active as $row) {
        if (in_array($row['slug'], $review_slugs, true) || $row['file'] === 'hello.php') {
            $review[] = [
                'slug' => $row['slug'],
                'name' => $row['name'],
                'reason' => 'Служебный плагин WordPress, на скорость сайта обычно не нужен.',
            ];
        }
    }

    $needed = [];
    foreach ($active as $row) {
        if (in_array($row['slug'], $keep, true)) {
            $needed[] = $row['name'];
        }
    }

    return [
        'active_count' => count($active),
        'needed' => $needed,
        'overlap' => $overlap,
        'loads_everywhere' => $loads_everywhere,
        'leftover_optimizers' => $leftover,
        'review' => $review,
        'note' => 'Это чтение. Плагины на этом шаге не выключаются.',
    ];
}

function sun_mcp_optimizer_plugin_findings(array $audit): array
{
    $findings = [];
    $count = (int) ($audit['active_count'] ?? 0);
    if ($count >= 18) {
        $findings[] = [
            'title' => 'Много активных плагинов: ' . $count,
            'detail' => 'Часть из них может грузить CSS и JS на все страницы. На проверке плагины не выключаются.',
        ];
    }
    foreach (($audit['overlap'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $plugins = is_array($row['plugins'] ?? null) ? $row['plugins'] : [];
        $findings[] = [
            'title' => 'Несколько плагинов на задачу «' . (string) ($row['task'] ?? '') . '»',
            'detail' => implode(', ', $plugins) . '. Два хозяина одной задачи часто мешают друг другу.',
        ];
    }
    $heavy = [];
    foreach (($audit['loads_everywhere'] ?? []) as $row) {
        if (!is_array($row) || !empty($row['keep'])) {
            continue;
        }
        $heavy[] = (string) ($row['name'] ?? $row['slug'] ?? '');
    }
    if ($heavy) {
        $findings[] = [
            'title' => 'Плагины грузят файлы на всех проверенных страницах',
            'detail' => implode(', ', $heavy) . '. Это ещё не команда их выключать: сначала таблица рисков.',
        ];
    }
    if (!empty($audit['leftover_optimizers'])) {
        $findings[] = [
            'title' => 'На диске лежат выключенные оптимизаторы',
            'detail' => implode(', ', (array) $audit['leftover_optimizers']) . '. Их легко включить вторыми поверх текущего хозяина.',
        ];
    }
    if (!empty($audit['review'])) {
        $names = [];
        foreach ($audit['review'] as $row) {
            if (is_array($row)) {
                $names[] = (string) ($row['name'] ?? '');
            }
        }
        $findings[] = [
            'title' => 'Есть плагины на проверку нужности',
            'detail' => implode(', ', array_filter($names)) . '. Решение об отключении только после таблицы рисков.',
        ];
    }
    return $findings;
}

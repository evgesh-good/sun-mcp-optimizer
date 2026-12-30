<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_known_optimizers(): array
{
    return [
        'wp-optimize/wp-optimize.php' => 'WP-Optimize',
        'wp-rocket/wp-rocket.php' => 'WP Rocket',
        'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
        'autoptimize/autoptimize.php' => 'Autoptimize',
        'perfmatters/perfmatters.php' => 'Perfmatters',
        'webp-express/webp-express.php' => 'WebP Express',
        'ewww-image-optimizer/ewww-image-optimizer.php' => 'EWWW',
        'imagify/imagify.php' => 'Imagify',
        'shortpixel-image-optimiser/wp-shortpixel.php' => 'ShortPixel',
        'flying-press/flying-press.php' => 'FlyingPress',
        'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache',
        'cache-enabler/cache-enabler.php' => 'Cache Enabler',
        'swift-performance/performance.php' => 'Swift Performance',
        'rocket-lazy-load/rocket-lazy-load.php' => 'Rocket Lazy Load',
        'wp-super-cache/wp-cache.php' => 'WP Super Cache',
    ];
}

function sun_mcp_optimizer_plugin_map(): array
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $all = get_plugins();
    $active = (array) get_option('active_plugins', []);
    $rows = [];
    foreach ($all as $file => $data) {
        $rows[] = [
            'file' => $file,
            'name' => (string) ($data['Name'] ?? $file),
            'version' => (string) ($data['Version'] ?? ''),
            'active' => in_array($file, $active, true),
        ];
    }
    return $rows;
}

function sun_mcp_optimizer_inventory(): array
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $theme = wp_get_theme();
    $parent = $theme->parent();
    $optimizers = [];
    foreach (sun_mcp_optimizer_known_optimizers() as $file => $label) {
        $path = WP_PLUGIN_DIR . '/' . $file;
        $optimizers[] = [
            'file' => $file,
            'label' => $label,
            'installed' => file_exists($path),
            'active' => is_plugin_active($file),
        ];
    }

    $wpo_cache = get_option('wpo_cache_config', []);
    $wpo_minify = get_option('wpo_minify_config', []);
    $fusion = get_option('fusion_options', []);
    if (!is_array($wpo_cache)) {
        $wpo_cache = [];
    }
    if (!is_array($wpo_minify)) {
        $wpo_minify = [];
    }
    if (!is_array($fusion)) {
        $fusion = [];
    }

    return [
        'plugin_version' => SUN_MCP_OPTIMIZER_VERSION,
        'plugin_update' => sun_mcp_optimizer_update_status(),
        'wordpress' => get_bloginfo('version'),
        'php' => PHP_VERSION,
        'home' => home_url('/'),
        'theme' => [
            'stylesheet' => get_option('stylesheet'),
            'template' => get_option('template'),
            'name' => $theme->get('Name'),
            'version' => $theme->get('Version'),
            'parent' => $parent ? $parent->get('Name') : '',
        ],
        'dropins' => [
            'advanced_cache' => file_exists(WP_CONTENT_DIR . '/advanced-cache.php'),
            'object_cache' => file_exists(WP_CONTENT_DIR . '/object-cache.php'),
        ],
        'optimizers' => $optimizers,
        'plugins' => sun_mcp_optimizer_plugin_map(),
        'wp_optimize' => [
            'page_caching' => !empty($wpo_cache['enable_page_caching']),
            'webp' => !empty($wpo_cache['use_webp_images']) || (string) get_option('wp-optimize-webp_conversion') === '1',
            'minify_enabled' => !empty($wpo_minify['enabled']),
            'unused_css' => !empty($wpo_minify['enable_unused_css']),
            'css_minify' => !empty($wpo_minify['enable_css_minification']),
            'js_minify' => !empty($wpo_minify['enable_js_minification']),
        ],
        'avada' => [
            'js_compiler' => (string) ($fusion['js_compiler'] ?? ''),
            'critical_css' => (string) ($fusion['critical_css'] ?? ''),
            'lazy_load' => (string) ($fusion['lazy_load'] ?? ''),
            'defer_jquery' => (string) ($fusion['defer_jquery'] ?? ''),
            'font_face_display' => (string) ($fusion['font_face_display'] ?? ''),
        ],
        'server' => [
            'software' => (string) ($_SERVER['SERVER_SOFTWARE'] ?? ''),
            'https' => is_ssl(),
        ],
        'shop' => class_exists('WooCommerce') || is_plugin_active('woocommerce/woocommerce.php'),
        'theme_family' => function_exists('sun_mcp_optimizer_theme_family') ? sun_mcp_optimizer_theme_family() : '',
    ];
}

function sun_mcp_optimizer_first_active(array $files): string
{
    foreach ($files as $file => $label) {
        if (is_plugin_active($file)) {
            return $label;
        }
    }
    return '';
}

function sun_mcp_optimizer_owners(): array
{
    $inv = sun_mcp_optimizer_inventory();
    $image_owner = sun_mcp_optimizer_first_active([
        'wp-optimize/wp-optimize.php' => 'WP-Optimize',
        'ewww-image-optimizer/ewww-image-optimizer.php' => 'EWWW',
        'imagify/imagify.php' => 'Imagify',
        'shortpixel-image-optimiser/wp-shortpixel.php' => 'ShortPixel',
        'webp-express/webp-express.php' => 'WebP Express',
    ]);
    $cache_owner = '';
    if (!empty($inv['wp_optimize']['page_caching'])) {
        $cache_owner = 'WP-Optimize';
    } else {
        $cache_owner = sun_mcp_optimizer_first_active([
            'wp-rocket/wp-rocket.php' => 'WP Rocket',
            'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
            'flying-press/flying-press.php' => 'FlyingPress',
            'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache',
            'cache-enabler/cache-enabler.php' => 'Cache Enabler',
            'wp-super-cache/wp-cache.php' => 'WP Super Cache',
        ]);
    }
    $minify_owner = '';
    if (!empty($inv['wp_optimize']['minify_enabled'])) {
        $minify_owner = 'WP-Optimize';
    } else {
        $minify_owner = sun_mcp_optimizer_first_active([
            'wp-rocket/wp-rocket.php' => 'WP Rocket',
            'autoptimize/autoptimize.php' => 'Autoptimize',
            'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
            'perfmatters/perfmatters.php' => 'Perfmatters',
        ]);
    }
    $unused_owner = sun_mcp_optimizer_first_active([
        'wp-rocket/wp-rocket.php' => 'WP Rocket',
        'perfmatters/perfmatters.php' => 'Perfmatters',
        'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
    ]);
    if ($unused_owner === '' && !empty($inv['wp_optimize']['unused_css']) && !empty($inv['wp_optimize']['minify_enabled'])) {
        $unused_owner = 'WP-Optimize';
    }
    $lazy_owner = '';
    if (!empty($inv['avada']['lazy_load']) && $inv['avada']['lazy_load'] !== 'none') {
        $lazy_owner = 'Avada';
    } else {
        $lazy_owner = sun_mcp_optimizer_first_active([
            'rocket-lazy-load/rocket-lazy-load.php' => 'Rocket Lazy Load',
            'wp-rocket/wp-rocket.php' => 'WP Rocket',
            'perfmatters/perfmatters.php' => 'Perfmatters',
            'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
        ]);
    }

    $theme_compiler = '';
    if (($inv['avada']['js_compiler'] ?? '') === '1') {
        $theme_compiler = 'Avada JS compiler';
    }

    return [
        'images' => 'SUN MCP optimizer',
        'images_html' => $image_owner !== '' ? $image_owner : 'SUN MCP optimizer',
        'html_cache' => $cache_owner !== '' ? $cache_owner : 'none',
        'minify' => $minify_owner !== '' ? $minify_owner : 'none',
        'unused_css' => $unused_owner !== '' ? $unused_owner : 'none',
        'lazy' => $lazy_owner !== '' ? $lazy_owner : 'none',
        'theme_compiler' => $theme_compiler !== '' ? $theme_compiler : 'none',
        'notes' => [
            'One owner per task. Do not enable a second HTML cache, WebP HTML rewriter, or unused-CSS engine.',
            'Image conversion is done by SUN MCP optimizer. Existing WebP HTML rewrite stays with the current HTML owner.',
            'If minify owner is none, minify is free unless the theme compiler must stay exclusive.',
        ],
    ];
}

function sun_mcp_optimizer_rules_list(): array
{
    $rules = get_option('sun_mcp_optimizer_rules', []);
    if (!is_array($rules)) {
        $rules = [];
    }
    return [
        'dequeue' => $rules['dequeue'] ?? [],
        'delayed_scripts' => $rules['delayed_scripts'] ?? [],
        'used_css' => $rules['used_css'] ?? ['enabled' => false],
        'used_js' => $rules['used_js'] ?? ['enabled' => false],
        'lcp' => $rules['lcp'] ?? [],
        'lazy' => $rules['lazy'] ?? ['enabled' => false],
        'dimensions' => $rules['dimensions'] ?? ['enabled' => false],
        'fonts' => $rules['fonts'] ?? [],
    ];
}

function sun_mcp_optimizer_backup_status(array $input): array
{
    $recorded = get_option('sun_mcp_optimizer_backup', []);
    if (!is_array($recorded)) {
        $recorded = [];
    }
    $path = isset($input['path']) ? (string) $input['path'] : (string) ($recorded['path'] ?? '');
    $max_age = isset($input['max_age_hours']) ? (int) $input['max_age_hours'] : 48;
    if ($max_age < 1) {
        $max_age = 48;
    }

    $exists = false;
    $mtime = 0;
    $size = 0;
    $readable = false;
    if ($path !== '' && file_exists($path)) {
        $exists = true;
        $mtime = (int) filemtime($path);
        $size = is_file($path) ? (int) filesize($path) : 0;
        $readable = is_readable($path);
    }
    $age_hours = $mtime > 0 ? round((time() - $mtime) / 3600, 2) : null;
    $fresh = $exists && $readable && $age_hours !== null && $age_hours <= $max_age;

    return [
        'plugin_creates_archive' => false,
        'path' => $path,
        'exists' => $exists,
        'readable' => $readable,
        'size_bytes' => $size,
        'mtime' => $mtime > 0 ? gmdate('c', $mtime) : '',
        'age_hours' => $age_hours,
        'max_age_hours' => $max_age,
        'fresh' => $fresh,
        'recorded' => $recorded,
        'note' => 'Plugin does not create the backup. Pass a readable archive path or record it outside this command.',
    ];
}

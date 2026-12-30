<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_normalize_asset(string $src): string
{
    $src = html_entity_decode($src);
    $src = preg_replace('/\?.*$/', '', $src);
    return strtolower((string) $src);
}

function sun_mcp_optimizer_scripts_duplicates(array $input)
{
    $assets = sun_mcp_optimizer_page_assets($input);
    if (is_wp_error($assets)) {
        return $assets;
    }
    $groups = [];
    foreach ($assets['js'] as $src) {
        $key = sun_mcp_optimizer_normalize_asset($src);
        $groups[$key][] = $src;
    }
    $dupes = [];
    foreach ($groups as $key => $list) {
        if (count($list) > 1) {
            $dupes[] = ['key' => $key, 'count' => count($list), 'src' => $list];
        }
    }
    $needles = ['recaptcha', 'googletagmanager', 'gtag/js', 'mc.yandex', 'callibri'];
    $third = [];
    foreach ($assets['js'] as $src) {
        foreach ($needles as $needle) {
            if (stripos($src, $needle) !== false) {
                $third[$needle][] = $src;
            }
        }
    }
    $third_dupes = [];
    foreach ($third as $needle => $list) {
        if (count($list) > 1) {
            $third_dupes[] = ['needle' => $needle, 'count' => count($list), 'src' => $list];
        }
    }
    return [
        'url' => $assets['url'],
        'duplicate_js' => $dupes,
        'third_party_repeats' => $third_dupes,
    ];
}

function sun_mcp_optimizer_assets_unused_files(array $input)
{
    $page = sun_mcp_optimizer_page_html((string) ($input['url'] ?? ''));
    if (is_wp_error($page)) {
        return $page;
    }
    $assets = sun_mcp_optimizer_parse_assets($page['html']);
    $has_form = (bool) preg_match('/<form[\s>]/i', $page['html']);
    $candidates = [];
    $optional = [
        'html2canvas' => 'Screenshot library, usually unused on ordinary pages.',
        'contact-form-7' => 'Contact Form 7 assets, useful only where a form exists.',
        'wpcf7' => 'Contact Form 7 assets, useful only where a form exists.',
        'recaptcha' => 'Captcha, useful only where a form exists.',
        'jquery.fancybox' => 'Lightbox, keep if galleries or popups need it.',
    ];
    foreach (array_merge($assets['css'], $assets['js']) as $src) {
        foreach ($optional as $needle => $reason) {
            if (stripos($src, $needle) === false) {
                continue;
            }
            $safe_to_drop = true;
            if (in_array($needle, ['contact-form-7', 'wpcf7', 'recaptcha'], true) && $has_form) {
                $safe_to_drop = false;
            }
            $candidates[] = [
                'src' => $src,
                'needle' => $needle,
                'reason' => $reason,
                'has_form' => $has_form,
                'safe_to_drop' => $safe_to_drop,
            ];
        }
    }
    return [
        'url' => $page['url'],
        'has_form' => $has_form,
        'candidates' => $candidates,
        'note' => 'This is a whole-file heuristic, not unused CSS rules inside a file.',
    ];
}

function sun_mcp_optimizer_assets_dequeue(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $needle = isset($input['needle']) ? sanitize_text_field((string) $input['needle']) : '';
    $scope = isset($input['scope']) ? sanitize_text_field((string) $input['scope']) : 'home';
    if (!in_array($scope, ['home', 'all', 'paths'], true)) {
        $scope = 'home';
    }
    $paths = [];
    if (!empty($input['paths']) && is_array($input['paths'])) {
        foreach ($input['paths'] as $path) {
            $paths[] = '/' . ltrim((string) $path, '/');
        }
    }
    $rule = ['needle' => $needle, 'scope' => $scope, 'paths' => $paths];
    if ($needle === '') {
        return ['dry_run' => $dry, 'error' => 'needle is required'];
    }
    $rules = sun_mcp_optimizer_rules();
    $list = isset($rules['dequeue']) && is_array($rules['dequeue']) ? $rules['dequeue'] : [];
    if ($dry) {
        return ['dry_run' => true, 'would_add' => $rule, 'current' => $list];
    }
    $list[] = $rule;
    $rules['dequeue'] = $list;
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'dequeue' => $list];
}

function sun_mcp_optimizer_third_party_delay(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $needles = [];
    if (!empty($input['needles']) && is_array($input['needles'])) {
        foreach ($input['needles'] as $needle) {
            $needles[] = sanitize_text_field((string) $needle);
        }
    } else {
        $needles = ['mc.yandex', 'callibri', 'recaptcha', 'trustindex', 'googletagmanager', 'gtag/js'];
    }
    $rule = [
        'needles' => $needles,
        'skip_recaptcha_when_form' => true,
    ];
    if ($dry) {
        return ['dry_run' => true, 'would_set' => $rule];
    }
    $rules = sun_mcp_optimizer_rules();
    $rules['delayed_scripts'] = $rule;
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'delayed_scripts' => $rule];
}

function sun_mcp_optimizer_fonts_scan(array $input)
{
    $page = sun_mcp_optimizer_page_html((string) ($input['url'] ?? ''));
    if (is_wp_error($page)) {
        return $page;
    }
    $html = $page['html'];
    $google = [];
    if (preg_match_all('/https?:\/\/fonts\.googleapis\.com\/[^\'"\s>]+/i', $html, $m)) {
        $google = array_values(array_unique($m[0]));
    }
    $display = [];
    if (preg_match_all('/font-display\s*:\s*([a-z]+)/i', $html, $d)) {
        $display = array_values(array_unique($d[1]));
    }
    $fusion = get_option('fusion_options', []);
    return [
        'url' => $page['url'],
        'google_fonts' => $google,
        'font_display_in_html' => $display,
        'avada_font_face_display' => is_array($fusion) ? (string) ($fusion['font_face_display'] ?? '') : '',
    ];
}

function sun_mcp_optimizer_fonts_fix(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $next = ['display' => 'swap', 'trim_weights' => !empty($input['trim_weights'])];
    if ($dry) {
        return ['dry_run' => true, 'would_set' => $next];
    }
    $rules = sun_mcp_optimizer_rules();
    $rules['fonts'] = $next;
    sun_mcp_optimizer_save_rules($rules);
    $fusion = get_option('fusion_options', []);
    if (is_array($fusion) && isset($fusion['font_face_display'])) {
        $fusion['font_face_display'] = 'swap';
        update_option('fusion_options', $fusion);
    }
    return ['dry_run' => false, 'fonts' => $next];
}

function sun_mcp_optimizer_css_coverage(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $url = isset($input['url']) ? (string) $input['url'] : home_url('/');
    $css = isset($input['css']) ? (string) $input['css'] : '';
    $safelist = isset($input['safelist']) && is_array($input['safelist']) ? $input['safelist'] : [];
    $row = [
        'url' => $url,
        'css' => $css,
        'safelist' => $safelist,
        'source_hash' => isset($input['source_hash']) ? (string) $input['source_hash'] : '',
        'saved_at' => gmdate('c'),
    ];
    if ($css === '') {
        return ['dry_run' => $dry, 'error' => 'css coverage text is required'];
    }
    if ($dry) {
        return ['dry_run' => true, 'would_save_bytes' => strlen($css), 'url' => $url];
    }
    $rules = sun_mcp_optimizer_rules();
    $used = isset($rules['used_css']) && is_array($rules['used_css']) ? $rules['used_css'] : [];
    $used['enabled'] = !empty($used['enabled']);
    $used['pages'][md5($url)] = $row;
    $rules['used_css'] = $used;
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'saved' => true, 'url' => $url, 'bytes' => strlen($css)];
}

function sun_mcp_optimizer_css_apply_used(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $enabled = array_key_exists('enabled', $input) ? (bool) $input['enabled'] : true;
    $rules = sun_mcp_optimizer_rules();
    $used = isset($rules['used_css']) && is_array($rules['used_css']) ? $rules['used_css'] : [];
    if ($dry) {
        return [
            'dry_run' => true,
            'would_enable' => $enabled,
            'pages' => isset($used['pages']) ? count($used['pages']) : 0,
        ];
    }
    $used['enabled'] = $enabled;
    $rules['used_css'] = $used;
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'used_css' => ['enabled' => $enabled, 'pages' => isset($used['pages']) ? count($used['pages']) : 0]];
}

function sun_mcp_optimizer_js_coverage(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $url = isset($input['url']) ? (string) $input['url'] : home_url('/');
    $note = isset($input['note']) ? (string) $input['note'] : '';
    if ($dry) {
        return ['dry_run' => true, 'url' => $url];
    }
    $rules = sun_mcp_optimizer_rules();
    $used = isset($rules['used_js']) && is_array($rules['used_js']) ? $rules['used_js'] : [];
    $used['pages'][md5($url)] = ['url' => $url, 'note' => $note, 'saved_at' => gmdate('c')];
    $rules['used_js'] = $used;
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'saved' => true];
}

function sun_mcp_optimizer_js_apply(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    return [
        'dry_run' => $dry,
        'applied' => false,
        'note' => 'JS rule stripping is not applied automatically. Use whole-file dequeue first.',
    ];
}

function sun_mcp_optimizer_css_stale(array $input): array
{
    $rules = sun_mcp_optimizer_rules();
    $used = isset($rules['used_css']['pages']) && is_array($rules['used_css']['pages']) ? $rules['used_css']['pages'] : [];
    $files = [];
    $theme = get_stylesheet_directory();
    foreach (['style.css', 'inc/style.css'] as $rel) {
        $path = $theme . '/' . $rel;
        if (is_file($path)) {
            $files[$rel] = md5_file($path);
        }
    }
    $stale = [];
    foreach ($used as $page) {
        $saved = (string) ($page['source_hash'] ?? '');
        $current = md5(wp_json_encode($files));
        if ($saved !== '' && $saved !== $current) {
            $stale[] = ['url' => $page['url'] ?? '', 'saved' => $saved, 'current' => $current];
        }
    }
    return [
        'current_hash' => md5(wp_json_encode($files)),
        'files' => $files,
        'stale' => $stale,
        'enabled' => !empty($rules['used_css']['enabled']),
    ];
}

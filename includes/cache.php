<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_snapshot_payload(): array
{
    return [
        'rules' => get_option('sun_mcp_optimizer_rules', []),
        'wpo_cache_config' => get_option('wpo_cache_config', null),
        'wpo_minify_config' => get_option('wpo_minify_config', null),
        'fusion_performance' => sun_mcp_optimizer_fusion_performance(),
    ];
}

function sun_mcp_optimizer_fusion_performance(): array
{
    $fusion = get_option('fusion_options', []);
    if (!is_array($fusion)) {
        return [];
    }
    $keys = ['js_compiler', 'critical_css', 'lazy_load', 'lazy_load_iframes', 'defer_jquery', 'defer_styles', 'font_face_display', 'css_cache_method'];
    $out = [];
    foreach ($keys as $key) {
        if (array_key_exists($key, $fusion)) {
            $out[$key] = $fusion[$key];
        }
    }
    return $out;
}

function sun_mcp_optimizer_snapshot(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $label = isset($input['label']) ? sanitize_text_field((string) $input['label']) : '';
    $payload = sun_mcp_optimizer_snapshot_payload();
    $id = 'snap_' . gmdate('Ymd_His');
    $row = [
        'id' => $id,
        'time' => gmdate('c'),
        'label' => $label,
        'data' => $payload,
    ];
    if ($dry) {
        return [
            'dry_run' => true,
            'would_save' => $id,
            'keys' => array_keys($payload),
        ];
    }
    $all = get_option('sun_mcp_optimizer_snapshots', []);
    if (!is_array($all)) {
        $all = [];
    }
    $all[$id] = $row;
    if (count($all) > 20) {
        $all = array_slice($all, -20, 20, true);
    }
    update_option('sun_mcp_optimizer_snapshots', $all, false);
    return [
        'dry_run' => false,
        'id' => $id,
        'label' => $label,
    ];
}

function sun_mcp_optimizer_rollback(array $input)
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $all = get_option('sun_mcp_optimizer_snapshots', []);
    if (!is_array($all) || !$all) {
        return new WP_Error('no_snapshot', 'No snapshot to restore.');
    }
    $id = isset($input['id']) ? (string) $input['id'] : '';
    if ($id === '') {
        $ids = array_keys($all);
        $id = (string) end($ids);
    }
    if (empty($all[$id]['data']) || !is_array($all[$id]['data'])) {
        return new WP_Error('missing_snapshot', 'Snapshot not found.');
    }
    $data = $all[$id]['data'];
    if ($dry) {
        return [
            'dry_run' => true,
            'would_restore' => $id,
            'keys' => array_keys($data),
        ];
    }
    if (array_key_exists('rules', $data)) {
        update_option('sun_mcp_optimizer_rules', $data['rules'], false);
    }
    if (array_key_exists('wpo_cache_config', $data) && $data['wpo_cache_config'] !== null) {
        update_option('wpo_cache_config', $data['wpo_cache_config']);
    }
    if (array_key_exists('wpo_minify_config', $data) && $data['wpo_minify_config'] !== null) {
        update_option('wpo_minify_config', $data['wpo_minify_config']);
    }
    if (!empty($data['fusion_performance']) && is_array($data['fusion_performance'])) {
        $fusion = get_option('fusion_options', []);
        if (is_array($fusion)) {
            foreach ($data['fusion_performance'] as $key => $value) {
                $fusion[$key] = $value;
            }
            update_option('fusion_options', $fusion);
        }
    }
    sun_mcp_optimizer_purge_cache(['dry_run' => false]);
    return [
        'dry_run' => false,
        'restored' => $id,
    ];
}

function sun_mcp_optimizer_purge_cache(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $actions = [];
    if (function_exists('wpo_cache_flush')) {
        $actions[] = 'wpo_cache_flush';
    }
    if (function_exists('fusion_reset_all_caches')) {
        $actions[] = 'fusion_reset_all_caches';
    }
    if (function_exists('rocket_clean_domain')) {
        $actions[] = 'rocket_clean_domain';
    }
    if ($dry) {
        return [
            'dry_run' => true,
            'would_run' => $actions,
        ];
    }
    $done = [];
    if (function_exists('wpo_cache_flush')) {
        wpo_cache_flush();
        $done[] = 'wpo_cache_flush';
    }
    if (function_exists('fusion_reset_all_caches')) {
        fusion_reset_all_caches();
        $done[] = 'fusion_reset_all_caches';
    }
    if (function_exists('rocket_clean_domain')) {
        rocket_clean_domain();
        $done[] = 'rocket_clean_domain';
    }
    return [
        'dry_run' => false,
        'ran' => $done,
    ];
}

function sun_mcp_optimizer_cache_warmup(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $urls = [];
    if (!empty($input['urls']) && is_array($input['urls'])) {
        foreach ($input['urls'] as $url) {
            $norm = sun_mcp_optimizer_normalize_url((string) $url);
            if (sun_mcp_optimizer_is_same_site($norm)) {
                $urls[] = $norm;
            }
        }
    }
    if (!$urls) {
        $urls[] = home_url('/');
    }
    if ($dry) {
        return [
            'dry_run' => true,
            'would_warm' => $urls,
        ];
    }
    $results = [];
    foreach ($urls as $url) {
        $response = sun_mcp_optimizer_fetch($url, ['redirection' => 5]);
        $results[] = [
            'url' => $url,
            'status' => is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response),
            'error' => is_wp_error($response) ? $response->get_error_message() : '',
            'wpo_cache' => is_wp_error($response) ? '' : sun_mcp_optimizer_header($response, 'wpo-cache-status'),
        ];
    }
    return [
        'dry_run' => false,
        'warmed' => $results,
    ];
}

function sun_mcp_optimizer_rebuild(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    if ($dry) {
        return [
            'dry_run' => true,
            'steps' => ['purge-cache', 'cache-warmup'],
            'note' => 'Used CSS/JS rebuild is not in v0.1.0 yet.',
        ];
    }
    $purge = sun_mcp_optimizer_purge_cache(['dry_run' => false]);
    $warm = sun_mcp_optimizer_cache_warmup([
        'dry_run' => false,
        'urls' => $input['urls'] ?? [],
    ]);
    return [
        'dry_run' => false,
        'purge' => $purge,
        'warmup' => $warm,
        'note' => 'Used CSS/JS rebuild is not in v0.1.0 yet.',
    ];
}

function sun_mcp_optimizer_journal(array $input): array
{
    $rows = get_option('sun_mcp_optimizer_journal', []);
    if (!is_array($rows)) {
        $rows = [];
    }
    $limit = isset($input['limit']) ? (int) $input['limit'] : 50;
    if ($limit < 1) {
        $limit = 50;
    }
    return [
        'count' => count($rows),
        'items' => array_slice($rows, -$limit),
    ];
}

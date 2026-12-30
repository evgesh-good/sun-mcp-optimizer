<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_input($input): array
{
    return is_array($input) ? $input : [];
}

function sun_mcp_optimizer_dry_run(array $input): bool
{
    if (!array_key_exists('dry_run', $input)) {
        return true;
    }
    return (bool) $input['dry_run'];
}

function sun_mcp_optimizer_can_read(): bool
{
    return current_user_can('edit_pages') || current_user_can('manage_options');
}

function sun_mcp_optimizer_can_write(): bool
{
    return current_user_can('manage_options');
}

function sun_mcp_optimizer_journal_add(string $ability, array $payload = []): void
{
    $rows = get_option('sun_mcp_optimizer_journal', []);
    if (!is_array($rows)) {
        $rows = [];
    }
    $user = wp_get_current_user();
    $rows[] = [
        'time' => gmdate('c'),
        'ability' => $ability,
        'user' => $user && $user->exists() ? $user->user_login : '',
        'dry_run' => !empty($payload['dry_run']),
        'ok' => !isset($payload['ok']) || (bool) $payload['ok'],
        'note' => isset($payload['note']) ? (string) $payload['note'] : '',
    ];
    if (count($rows) > 200) {
        $rows = array_slice($rows, -200);
    }
    update_option('sun_mcp_optimizer_journal', $rows, false);
}

function sun_mcp_optimizer_normalize_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return home_url('/');
    }
    if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
        return home_url('/' . ltrim($url, '/'));
    }
    return $url;
}

function sun_mcp_optimizer_is_same_site(string $url): bool
{
    $host = wp_parse_url($url, PHP_URL_HOST);
    $home = wp_parse_url(home_url('/'), PHP_URL_HOST);
    if (!is_string($host) || !is_string($home)) {
        return false;
    }
    $host = strtolower($host);
    $home = strtolower($home);
    $bare = preg_replace('/^www\./', '', $home);
    return $host === $home || $host === 'www.' . $bare || $host === $bare;
}

function sun_mcp_optimizer_fetch(string $url, array $args = [])
{
    $defaults = [
        'timeout' => 20,
        'redirection' => 0,
        'sslverify' => true,
        'headers' => [
            'User-Agent' => 'SUN-MCP-Optimizer/' . SUN_MCP_OPTIMIZER_VERSION,
        ],
    ];
    return wp_remote_get($url, array_merge($defaults, $args));
}

function sun_mcp_optimizer_header($response, string $name): string
{
    if (is_wp_error($response)) {
        return '';
    }
    $value = wp_remote_retrieve_header($response, $name);
    if (is_array($value)) {
        return implode(', ', $value);
    }
    return (string) $value;
}

<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_plugin_basename(): string
{
    return plugin_basename(SUN_MCP_OPTIMIZER_FILE);
}

function sun_mcp_optimizer_github_repo(): string
{
    return 'evgesh-good/sun-mcp-optimizer';
}

function sun_mcp_optimizer_update_host(): string
{
    $host = wp_parse_url(SUN_MCP_OPTIMIZER_UPDATE_URI, PHP_URL_HOST);
    return is_string($host) ? strtolower($host) : '';
}

function sun_mcp_optimizer_github_headers(): array
{
    return [
        'Accept' => 'application/vnd.github+json',
        'User-Agent' => 'SUN-MCP-Optimizer/' . SUN_MCP_OPTIMIZER_VERSION,
        'X-GitHub-Api-Version' => '2022-11-28',
    ];
}

function sun_mcp_optimizer_update_allowed_download(string $download): bool
{
    $parts = wp_parse_url($download);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    if ($scheme !== 'https') {
        return false;
    }
    $repo = sun_mcp_optimizer_github_repo();
    if ($host === 'github.com') {
        return strpos($path, '/' . $repo . '/releases/download/') === 0;
    }
    return false;
}

function sun_mcp_optimizer_update_sanitize($data): array
{
    if (!is_array($data)) {
        return [];
    }
    $slug = (string) ($data['slug'] ?? '');
    $version = (string) ($data['version'] ?? '');
    $download = (string) ($data['download_url'] ?? '');
    $sha256 = strtolower((string) ($data['sha256'] ?? ''));
    if ($slug !== 'sun-mcp-optimizer') {
        return [];
    }
    if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
        return [];
    }
    if (!sun_mcp_optimizer_update_allowed_download($download)) {
        return [];
    }
    if (!preg_match('/^[a-f0-9]{64}$/', $sha256)) {
        return [];
    }
    return [
        'name' => (string) ($data['name'] ?? 'SUN MCP optimizer'),
        'slug' => $slug,
        'version' => $version,
        'download_url' => $download,
        'sha256' => $sha256,
        'requires' => (string) ($data['requires'] ?? '6.9'),
        'tested' => (string) ($data['tested'] ?? '6.9'),
        'requires_php' => (string) ($data['requires_php'] ?? '7.4'),
        'homepage' => (string) ($data['homepage'] ?? SUN_MCP_OPTIMIZER_UPDATE_URI),
        'changelog' => (string) ($data['changelog'] ?? ''),
    ];
}

function sun_mcp_optimizer_github_asset_url(array $release, string $name): string
{
    foreach (($release['assets'] ?? []) as $asset) {
        if (!is_array($asset)) {
            continue;
        }
        if ((string) ($asset['name'] ?? '') !== $name) {
            continue;
        }
        $url = (string) ($asset['browser_download_url'] ?? '');
        if ($url !== '') {
            return $url;
        }
    }
    return '';
}

function sun_mcp_optimizer_update_remote(bool $force = false): array
{
    if (!$force) {
        $cached = get_site_transient('sun_mcp_optimizer_update');
        if (is_array($cached) && !empty($cached['version'])) {
            return $cached;
        }
        if (is_array($cached) && !empty($cached['error'])) {
            return [];
        }
    }

    $response = wp_remote_get(SUN_MCP_OPTIMIZER_UPDATE_URL, [
        'timeout' => 15,
        'redirection' => 2,
        'sslverify' => true,
        'headers' => sun_mcp_optimizer_github_headers(),
    ]);
    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        set_site_transient('sun_mcp_optimizer_update', ['error' => 'unavailable'], 15 * MINUTE_IN_SECONDS);
        return [];
    }

    $release = json_decode((string) wp_remote_retrieve_body($response), true);
    if (!is_array($release)) {
        set_site_transient('sun_mcp_optimizer_update', ['error' => 'invalid'], 15 * MINUTE_IN_SECONDS);
        return [];
    }

    $tag = ltrim((string) ($release['tag_name'] ?? ''), 'vV');
    $meta_url = sun_mcp_optimizer_github_asset_url($release, 'update.json');
    $zip_url = sun_mcp_optimizer_github_asset_url($release, 'sun-mcp-optimizer.zip');
    if ($meta_url === '' || $zip_url === '' || !preg_match('/^\d+\.\d+\.\d+$/', $tag)) {
        set_site_transient('sun_mcp_optimizer_update', ['error' => 'invalid'], 15 * MINUTE_IN_SECONDS);
        return [];
    }

    $meta_response = wp_remote_get($meta_url, [
        'timeout' => 15,
        'redirection' => 3,
        'sslverify' => true,
        'headers' => [
            'Accept' => 'application/json',
            'User-Agent' => 'SUN-MCP-Optimizer/' . SUN_MCP_OPTIMIZER_VERSION,
        ],
    ]);
    if (is_wp_error($meta_response) || (int) wp_remote_retrieve_response_code($meta_response) !== 200) {
        set_site_transient('sun_mcp_optimizer_update', ['error' => 'unavailable'], 15 * MINUTE_IN_SECONDS);
        return [];
    }

    $clean = sun_mcp_optimizer_update_sanitize(json_decode((string) wp_remote_retrieve_body($meta_response), true));
    if (!$clean || (string) $clean['version'] !== $tag || (string) $clean['download_url'] !== $zip_url) {
        set_site_transient('sun_mcp_optimizer_update', ['error' => 'invalid'], 15 * MINUTE_IN_SECONDS);
        return [];
    }

    set_site_transient('sun_mcp_optimizer_update', $clean, 6 * HOUR_IN_SECONDS);
    return $clean;
}

function sun_mcp_optimizer_update_available(): array
{
    $remote = sun_mcp_optimizer_update_remote(!empty($_GET['force-check']));
    if (!$remote || version_compare((string) $remote['version'], SUN_MCP_OPTIMIZER_VERSION, '<=')) {
        return [];
    }
    return $remote;
}

function sun_mcp_optimizer_update_payload(array $remote): array
{
    return [
        'id' => SUN_MCP_OPTIMIZER_UPDATE_URI,
        'slug' => 'sun-mcp-optimizer',
        'plugin' => sun_mcp_optimizer_plugin_basename(),
        'version' => (string) $remote['version'],
        'url' => (string) ($remote['homepage'] ?? SUN_MCP_OPTIMIZER_UPDATE_URI),
        'package' => (string) $remote['download_url'],
        'requires' => (string) ($remote['requires'] ?? '6.9'),
        'tested' => (string) ($remote['tested'] ?? '6.9'),
        'requires_php' => (string) ($remote['requires_php'] ?? '7.4'),
        'autoupdate' => true,
    ];
}

add_filter('update_plugins_github.com', static function ($update, $plugin_data, $plugin_file) {
    if ($plugin_file !== sun_mcp_optimizer_plugin_basename()) {
        return $update;
    }
    $remote = sun_mcp_optimizer_update_available();
    if (!$remote) {
        return [
            'id' => SUN_MCP_OPTIMIZER_UPDATE_URI,
            'slug' => 'sun-mcp-optimizer',
            'plugin' => $plugin_file,
            'version' => SUN_MCP_OPTIMIZER_VERSION,
            'url' => SUN_MCP_OPTIMIZER_UPDATE_URI,
            'package' => '',
            'requires' => '6.9',
            'tested' => '6.9',
            'requires_php' => '7.4',
            'autoupdate' => true,
        ];
    }
    return sun_mcp_optimizer_update_payload($remote);
}, 10, 3);

add_filter('pre_set_site_transient_update_plugins', static function ($transient) {
    if (!is_object($transient)) {
        return $transient;
    }
    $plugin_file = sun_mcp_optimizer_plugin_basename();
    $remote = sun_mcp_optimizer_update_available();
    if ($remote) {
        $transient->response[$plugin_file] = (object) sun_mcp_optimizer_update_payload($remote);
        unset($transient->no_update[$plugin_file]);
    } else {
        unset($transient->response[$plugin_file]);
        $transient->no_update[$plugin_file] = (object) [
            'id' => SUN_MCP_OPTIMIZER_UPDATE_URI,
            'slug' => 'sun-mcp-optimizer',
            'plugin' => $plugin_file,
            'version' => SUN_MCP_OPTIMIZER_VERSION,
            'url' => SUN_MCP_OPTIMIZER_UPDATE_URI,
            'package' => '',
            'requires' => '6.9',
            'tested' => '6.9',
            'requires_php' => '7.4',
        ];
    }
    return $transient;
});

add_filter('plugins_api', static function ($result, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'sun-mcp-optimizer') {
        return $result;
    }
    $remote = sun_mcp_optimizer_update_remote();
    if (!$remote) {
        return $result;
    }
    return (object) [
        'name' => (string) $remote['name'],
        'slug' => 'sun-mcp-optimizer',
        'version' => (string) $remote['version'],
        'author' => 'SUN',
        'homepage' => (string) $remote['homepage'],
        'requires' => (string) $remote['requires'],
        'tested' => (string) $remote['tested'],
        'requires_php' => (string) $remote['requires_php'],
        'download_link' => (string) $remote['download_url'],
        'sections' => [
            'description' => 'Команды оптимизации скорости WordPress для агента в Cursor.',
            'changelog' => nl2br(esc_html((string) $remote['changelog'])),
        ],
    ];
}, 10, 3);

add_filter('auto_update_plugin', static function ($update, $item) {
    $plugin = is_object($item) ? (string) ($item->plugin ?? '') : '';
    if ($plugin === sun_mcp_optimizer_plugin_basename()) {
        return true;
    }
    return $update;
}, 10, 2);

add_filter('upgrader_pre_download', static function ($reply, $package) {
    if ($reply !== false) {
        return $reply;
    }
    $remote = sun_mcp_optimizer_update_remote();
    if (!$remote || (string) $package !== (string) $remote['download_url']) {
        return $reply;
    }
    if (!function_exists('download_url')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    $tmp = download_url($package, 60);
    if (is_wp_error($tmp)) {
        return $tmp;
    }
    $hash = hash_file('sha256', $tmp);
    if (!is_string($hash) || !hash_equals((string) $remote['sha256'], strtolower($hash))) {
        @unlink($tmp);
        return new WP_Error('sun_mcp_optimizer_bad_hash', 'Файл обновления не совпал с контрольной суммой.');
    }
    return $tmp;
}, 10, 2);

add_action('upgrader_process_complete', static function ($upgrader, $options): void {
    if (($options['type'] ?? '') !== 'plugin') {
        return;
    }
    $plugins = [];
    if (!empty($options['plugins']) && is_array($options['plugins'])) {
        $plugins = $options['plugins'];
    } elseif (!empty($options['plugin'])) {
        $plugins = [(string) $options['plugin']];
    }
    if (in_array(sun_mcp_optimizer_plugin_basename(), $plugins, true)) {
        delete_site_transient('sun_mcp_optimizer_update');
    }
}, 10, 2);

function sun_mcp_optimizer_update_status(): array
{
    $remote = sun_mcp_optimizer_update_remote();
    $cached = get_site_transient('sun_mcp_optimizer_update');
    if (!$remote) {
        $failed = is_array($cached) && !empty($cached['error']);
        return [
            'state' => $failed ? 'error' : 'unknown',
            'label' => $failed ? 'Проверить обновления сейчас не удалось.' : 'Канал обновлений ещё не ответил.',
            'version' => SUN_MCP_OPTIMIZER_VERSION,
            'remote' => '',
        ];
    }
    if (version_compare((string) $remote['version'], SUN_MCP_OPTIMIZER_VERSION, '>')) {
        return [
            'state' => 'available',
            'label' => 'Доступна версия ' . $remote['version'] . '. WordPress поставит её сам.',
            'version' => SUN_MCP_OPTIMIZER_VERSION,
            'remote' => (string) $remote['version'],
        ];
    }
    return [
        'state' => 'current',
        'label' => 'Стоит актуальная версия. Новые версии WordPress ставит сам.',
        'version' => SUN_MCP_OPTIMIZER_VERSION,
        'remote' => (string) $remote['version'],
    ];
}

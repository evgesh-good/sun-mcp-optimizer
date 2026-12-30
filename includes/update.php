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
    if ($host === 'raw.githubusercontent.com') {
        return $path === '/' . $repo . '/main/sun-mcp-optimizer.zip';
    }
    if ($host === 'github.com') {
        return $path === '/' . $repo . '/raw/main/sun-mcp-optimizer.zip'
            || strpos($path, '/' . $repo . '/releases/download/') === 0;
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

function sun_mcp_optimizer_force_update_check(): bool
{
    if (!empty($_GET['force-check']) || !empty($_REQUEST['force-check'])) {
        return true;
    }
    if (!is_admin()) {
        return false;
    }
    $page = isset($GLOBALS['pagenow']) ? (string) $GLOBALS['pagenow'] : '';
    return in_array($page, ['plugins.php', 'update-core.php', 'update.php', 'plugin-install.php'], true);
}

function sun_mcp_optimizer_update_remote(bool $force = false): array
{
    static $memo = null;
    static $memo_force = false;
    if (is_array($memo) && ($memo_force || !$force)) {
        return !empty($memo['version']) ? $memo : [];
    }

    if (!$force) {
        $cached = get_site_transient('sun_mcp_optimizer_update');
        if (is_array($cached) && !empty($cached['version'])) {
            $memo = $cached;
            $memo_force = false;
            return $cached;
        }
        if (is_array($cached) && !empty($cached['error'])) {
            $memo = $cached;
            $memo_force = false;
            return [];
        }
    }

    $response = wp_remote_get(SUN_MCP_OPTIMIZER_UPDATE_URL, [
        'timeout' => 15,
        'redirection' => 3,
        'sslverify' => true,
        'headers' => [
            'Accept' => 'application/json',
            'User-Agent' => 'SUN-MCP-Optimizer/' . SUN_MCP_OPTIMIZER_VERSION,
        ],
    ]);
    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        $memo = ['error' => 'unavailable'];
        $memo_force = $force;
        set_site_transient('sun_mcp_optimizer_update', $memo, 2 * MINUTE_IN_SECONDS);
        return [];
    }

    $body = (string) wp_remote_retrieve_body($response);
    if (strncmp($body, "\xEF\xBB\xBF", 3) === 0) {
        $body = substr($body, 3);
    }
    $clean = sun_mcp_optimizer_update_sanitize(json_decode($body, true));
    if (!$clean) {
        $memo = ['error' => 'invalid'];
        $memo_force = $force;
        set_site_transient('sun_mcp_optimizer_update', $memo, 2 * MINUTE_IN_SECONDS);
        return [];
    }

    $memo = $clean;
    $memo_force = $force;
    set_site_transient('sun_mcp_optimizer_update', $clean, 10 * MINUTE_IN_SECONDS);
    return $clean;
}

function sun_mcp_optimizer_update_available(): array
{
    $remote = sun_mcp_optimizer_update_remote(sun_mcp_optimizer_force_update_check());
    if (!$remote || version_compare((string) $remote['version'], SUN_MCP_OPTIMIZER_VERSION, '<=')) {
        return [];
    }
    return $remote;
}

function sun_mcp_optimizer_inject_update($transient)
{
    if (!is_object($transient)) {
        $transient = new stdClass();
    }
    if (!isset($transient->response) || !is_array($transient->response)) {
        $transient->response = [];
    }
    if (!isset($transient->no_update) || !is_array($transient->no_update)) {
        $transient->no_update = [];
    }
    if (!isset($transient->checked) || !is_array($transient->checked)) {
        $transient->checked = [];
    }

    $plugin_file = sun_mcp_optimizer_plugin_basename();
    $transient->checked[$plugin_file] = SUN_MCP_OPTIMIZER_VERSION;
    $remote = sun_mcp_optimizer_update_available();
    if ($remote) {
        $payload = (object) sun_mcp_optimizer_update_payload($remote);
        $payload->new_version = (string) $remote['version'];
        $transient->response[$plugin_file] = $payload;
        unset($transient->no_update[$plugin_file]);
    } else {
        unset($transient->response[$plugin_file]);
        $transient->no_update[$plugin_file] = (object) [
            'id' => SUN_MCP_OPTIMIZER_UPDATE_URI,
            'slug' => 'sun-mcp-optimizer',
            'plugin' => $plugin_file,
            'version' => SUN_MCP_OPTIMIZER_VERSION,
            'new_version' => SUN_MCP_OPTIMIZER_VERSION,
            'url' => SUN_MCP_OPTIMIZER_UPDATE_URI,
            'package' => '',
            'requires' => '6.9',
            'tested' => '6.9',
            'requires_php' => '7.4',
        ];
    }
    return $transient;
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
        return false;
    }
    $payload = sun_mcp_optimizer_update_payload($remote);
    $payload['new_version'] = (string) $remote['version'];
    return $payload;
}, 10, 3);

add_filter('pre_set_site_transient_update_plugins', 'sun_mcp_optimizer_inject_update');
add_filter('site_transient_update_plugins', 'sun_mcp_optimizer_inject_update');

add_filter('plugins_api', static function ($result, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'sun-mcp-optimizer') {
        return $result;
    }
    $remote = sun_mcp_optimizer_update_remote(sun_mcp_optimizer_force_update_check());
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
    $remote = sun_mcp_optimizer_update_remote(true);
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

function sun_mcp_optimizer_self_update(array $input)
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $remote = sun_mcp_optimizer_update_remote(true);
    $current = SUN_MCP_OPTIMIZER_VERSION;
    if (!$remote) {
        return new WP_Error('update_unavailable', 'Канал обновлений не ответил.');
    }
    $latest = (string) $remote['version'];
    $needed = version_compare($latest, $current, '>');
    if ($dry) {
        return [
            'dry_run' => true,
            'current' => $current,
            'remote' => $latest,
            'would_update' => $needed,
        ];
    }
    if (!$needed) {
        return [
            'dry_run' => false,
            'updated' => false,
            'current' => $current,
            'remote' => $latest,
        ];
    }
    if (!current_user_can('update_plugins')) {
        return new WP_Error('forbidden', 'Недостаточно прав для обновления плагина.');
    }
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    delete_site_transient('sun_mcp_optimizer_update');
    wp_update_plugins();
    $skin = new Automatic_Upgrader_Skin();
    $upgrader = new Plugin_Upgrader($skin);
    $result = $upgrader->upgrade(sun_mcp_optimizer_plugin_basename());
    if (is_wp_error($result)) {
        return $result;
    }
    if ($result !== true) {
        return new WP_Error('upgrade_failed', 'Обновление плагина не завершилось.');
    }
    return [
        'dry_run' => false,
        'updated' => true,
        'from' => $current,
        'to' => $latest,
    ];
}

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

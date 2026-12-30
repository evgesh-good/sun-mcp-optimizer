<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_cursor_key(): string
{
    return (string) get_option('sun_mcp_optimizer_cursor_key', '');
}

function sun_mcp_optimizer_cursor_key_mask(): string
{
    $key = sun_mcp_optimizer_cursor_key();
    if ($key === '') {
        return '';
    }
    $tail = substr($key, -4);
    return '••••' . $tail;
}

function sun_mcp_optimizer_cursor_key_save(string $key): void
{
    $key = trim($key);
    if ($key === '') {
        return;
    }
    update_option('sun_mcp_optimizer_cursor_key', $key, false);
}

function sun_mcp_optimizer_cursor_key_delete(): void
{
    delete_option('sun_mcp_optimizer_cursor_key');
}

function sun_mcp_optimizer_cursor_model(): string
{
    $model = (string) get_option('sun_mcp_optimizer_cursor_model', 'composer-2.5');
    return $model;
}

function sun_mcp_optimizer_proxy_url(): string
{
    return (string) get_option('sun_mcp_optimizer_proxy_url', '');
}

function sun_mcp_optimizer_proxy_parts(): array
{
    $raw = sun_mcp_optimizer_proxy_url();
    if ($raw === '') {
        return [];
    }
    $parts = wp_parse_url($raw);
    if (!is_array($parts) || empty($parts['host'])) {
        return [];
    }
    $parts['port'] = isset($parts['port']) ? (int) $parts['port'] : 80;
    $parts['user'] = isset($parts['user']) ? rawurldecode((string) $parts['user']) : '';
    $parts['pass'] = isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : '';
    return $parts;
}

function sun_mcp_optimizer_proxy_mask(): string
{
    $parts = sun_mcp_optimizer_proxy_parts();
    if (!$parts) {
        return '';
    }
    $user = (string) $parts['user'];
    $label = $user !== '' ? substr($user, 0, 4) . '••••@' : '';
    return $label . $parts['host'] . ':' . $parts['port'];
}

function sun_mcp_optimizer_proxy_save(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $parts = wp_parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['user']) || !isset($parts['pass']) || $parts['pass'] === '') {
        return 'Строка proxy должна быть вида http://логин:пароль@хост:порт';
    }
    $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : 'http';
    if (!in_array($scheme, ['http', 'https'], true)) {
        return 'Proxy должен начинаться с http:// или https://';
    }
    update_option('sun_mcp_optimizer_proxy_url', $url, false);
    return '';
}

function sun_mcp_optimizer_proxy_delete(): void
{
    delete_option('sun_mcp_optimizer_proxy_url');
}

function sun_mcp_optimizer_curl_proxy($handle, $parsed_args, $url): void
{
    unset($parsed_args);
    if (strpos((string) $url, 'https://api.cursor.com/') !== 0) {
        return;
    }
    $parts = sun_mcp_optimizer_proxy_parts();
    if (!$parts || !function_exists('curl_setopt')) {
        return;
    }
    curl_setopt($handle, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
    curl_setopt($handle, CURLOPT_PROXY, $parts['host'] . ':' . $parts['port']);
    curl_setopt($handle, CURLOPT_HTTPPROXYTUNNEL, true);
    if ($parts['user'] !== '') {
        curl_setopt($handle, CURLOPT_PROXYAUTH, CURLAUTH_BASIC);
        curl_setopt($handle, CURLOPT_PROXYUSERPWD, $parts['user'] . ':' . $parts['pass']);
    }
}

add_action('http_api_curl', 'sun_mcp_optimizer_curl_proxy', 10, 3);

function sun_mcp_optimizer_job_write(string $id, array $fields): void
{
    $jobs = sun_mcp_optimizer_jobs_all();
    if (empty($jobs[$id]) || !is_array($jobs[$id])) {
        return;
    }
    foreach ($fields as $key => $value) {
        $jobs[$id][$key] = $value;
    }
    $jobs[$id]['updated_at'] = gmdate('c');
    sun_mcp_optimizer_jobs_save($jobs);
}

function sun_mcp_optimizer_active_job(): array
{
    foreach (sun_mcp_optimizer_jobs_all() as $job) {
        if (is_array($job) && in_array(($job['status'] ?? ''), ['queued', 'manual', 'launched', 'running'], true)) {
            return $job;
        }
    }
    return [];
}

function sun_mcp_optimizer_manual_secret_key(string $job_id): string
{
    return 'sun_mcp_optimizer_manual_' . $job_id;
}

function sun_mcp_optimizer_manual_prepare(array $input)
{
    if (sun_mcp_optimizer_active_job()) {
        return new WP_Error('busy', 'Уже есть незавершённый прогон.');
    }
    if (!class_exists('WP_Application_Passwords') || !wp_is_application_passwords_available()) {
        return new WP_Error('no_app_passwords', 'На сайте выключены пароли приложений. Они нужны агенту, чтобы читать команды плагина.');
    }

    $job = sun_mcp_optimizer_job_create($input);
    $user = wp_get_current_user();
    $created = WP_Application_Passwords::create_new_application_password($user->ID, [
        'name' => 'SUN optimizer ' . $job['id'],
    ]);
    if (is_wp_error($created)) {
        sun_mcp_optimizer_job_write($job['id'], [
            'status' => 'error',
            'error' => $created->get_error_message(),
        ]);
        return $created;
    }

    $password = (string) $created[0];
    $uuid = (string) ($created[1]['uuid'] ?? '');
    sun_mcp_optimizer_job_write($job['id'], [
        'user_id' => (int) $user->ID,
        'app_uuid' => $uuid,
        'status' => 'manual',
        'launch' => 'manual',
        'error' => '',
    ]);
    set_transient(sun_mcp_optimizer_manual_secret_key($job['id']), [
        'user' => (string) $user->user_login,
        'password' => $password,
    ], 2 * HOUR_IN_SECONDS);

    sun_mcp_optimizer_schedule_poll();
    $job = sun_mcp_optimizer_jobs_all()[$job['id']];
    return $job;
}

function sun_mcp_optimizer_manual_secret(string $job_id): array
{
    $secret = get_transient(sun_mcp_optimizer_manual_secret_key($job_id));
    return is_array($secret) ? $secret : [];
}

function sun_mcp_optimizer_manual_close(string $job_id, string $status = 'finished'): void
{
    $jobs = sun_mcp_optimizer_jobs_all();
    if ($job_id === '' || empty($jobs[$job_id]) || !is_array($jobs[$job_id])) {
        return;
    }
    $job = $jobs[$job_id];
    sun_mcp_optimizer_revoke_job_password($job);
    delete_transient(sun_mcp_optimizer_manual_secret_key($job_id));
    sun_mcp_optimizer_job_write($job_id, [
        'status' => $status === 'error' ? 'error' : 'finished',
        'app_uuid' => '',
        'error' => $status === 'error' ? (string) ($job['error'] ?? 'Ручной прогон закрыт') : '',
    ]);
}

function sun_mcp_optimizer_revoke_job_password(array $job): void
{
    $user_id = isset($job['user_id']) ? (int) $job['user_id'] : 0;
    $uuid = isset($job['app_uuid']) ? (string) $job['app_uuid'] : '';
    if ($user_id < 1 || $uuid === '' || !class_exists('WP_Application_Passwords')) {
        return;
    }
    WP_Application_Passwords::delete_application_password($user_id, $uuid);
}

function sun_mcp_optimizer_redact_secrets(string $text): string
{
    $key = sun_mcp_optimizer_cursor_key();
    if ($key !== '') {
        $text = str_replace($key, '[key]', $text);
    }
    $proxy = sun_mcp_optimizer_proxy_parts();
    if (!empty($proxy['pass'])) {
        $text = str_replace((string) $proxy['pass'], '[proxy]', $text);
    }
    if (!empty($proxy['user'])) {
        $text = str_replace((string) $proxy['user'], '[proxy-user]', $text);
    }
    $text = preg_replace('/\b(?:grok_|crsr_)[A-Za-z0-9_\-]+/', '[key]', $text);
    $text = preg_replace('/Bearer\s+\S+/i', 'Bearer [hidden]', (string) $text);
    return is_string($text) ? $text : '';
}

function sun_mcp_optimizer_cursor_error_message(int $code, $response, array $decoded, string $raw): string
{
    $api_code = '';
    $api_message = '';
    if (isset($decoded['error']) && is_array($decoded['error'])) {
        $api_code = (string) ($decoded['error']['code'] ?? '');
        $api_message = (string) ($decoded['error']['message'] ?? '');
    } elseif (!empty($decoded['error']) && is_string($decoded['error'])) {
        $api_code = (string) $decoded['error'];
        $api_message = (string) ($decoded['message'] ?? '');
    } else {
        $api_code = (string) ($decoded['code'] ?? '');
        $api_message = (string) ($decoded['message'] ?? '');
    }

    $parts = ['Cursor API HTTP ' . $code];
    if ($api_code !== '' && strtolower($api_code) !== 'error') {
        $parts[] = $api_code;
    }
    if ($api_message !== '') {
        $parts[] = $api_message;
    } elseif ($raw !== '') {
        $plain = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($raw)));
        if ($plain !== '') {
            $parts[] = substr($plain, 0, 400);
        }
    }

    $request_id = (string) wp_remote_retrieve_header($response, 'x-request-id');
    if ($request_id !== '') {
        $parts[] = 'request ' . $request_id;
    }

    $text = implode(' — ', $parts);
    if (strlen($text) > 800) {
        $text = substr($text, 0, 800);
    }
    return sun_mcp_optimizer_redact_secrets($text);
}

function sun_mcp_optimizer_cursor_request(string $method, string $path, ?array $body = null)
{
    $key = sun_mcp_optimizer_cursor_key();
    if ($key === '') {
        return new WP_Error('no_key', 'Сначала сохраните ключ Cursor API.');
    }
    $args = [
        'method' => $method,
        'timeout' => 60,
        'headers' => [
            'Authorization' => 'Bearer ' . $key,
            'Content-Type' => 'application/json',
        ],
    ];
    if ($body !== null) {
        $args['body'] = wp_json_encode($body);
    }
    $response = wp_remote_request('https://api.cursor.com' . $path, $args);
    if (is_wp_error($response)) {
        return $response;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $raw = (string) wp_remote_retrieve_body($response);
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        $decoded = [];
    }
    if ($code < 200 || $code >= 300) {
        return new WP_Error('cursor_http', sun_mcp_optimizer_cursor_error_message($code, $response, $decoded, $raw));
    }
    return $decoded;
}

function sun_mcp_optimizer_cloud_prompt(array $job): string
{
    $urls = [];
    foreach (($job['urls'] ?? []) as $url) {
        $urls[] = (string) $url;
    }
    if (!$urls) {
        $urls[] = home_url('/');
    }
    return 'Use the wp-speed-optimize skill if it is available. '
        . 'This run is preflight only for ' . home_url('/') . '. '
        . 'The operator may not know this site. Choose representative pages yourself: home plus a few different templates from the sitemap or WordPress content. Do not crawl every URL. '
        . 'Start with these URLs: ' . implode(', ', $urls) . '. '
        . 'Call the site MCP tools opt/preflight with those URLs, plus opt/inventory and opt/owners. '
        . 'Decide do, later and skip. Do not change the WordPress site, cache, CSS, JS or images. '
        . 'Do not call write abilities except opt/job-report with dry_run false. '
        . 'opt/job-report only stores the report in the plugin admin. '
        . 'Job id: ' . $job['id'] . '. '
        . 'Write a short Russian summary: profile, scheme, what to do, what to skip, and whether writes are blocked.';
}

function sun_mcp_optimizer_cloud_launch(array $input)
{
    if (sun_mcp_optimizer_cursor_key() === '') {
        return new WP_Error('no_key', 'Сначала сохраните ключ Cursor API.');
    }
    if (sun_mcp_optimizer_active_job()) {
        return new WP_Error('busy', 'Уже есть незавершённый облачный прогон.');
    }
    if (!class_exists('WP_Application_Passwords') || !wp_is_application_passwords_available()) {
        return new WP_Error('no_app_passwords', 'На сайте выключены пароли приложений. Они нужны агенту, чтобы читать команды плагина.');
    }

    $job = sun_mcp_optimizer_job_create($input);
    $user = wp_get_current_user();
    $created = WP_Application_Passwords::create_new_application_password($user->ID, [
        'name' => 'SUN optimizer ' . $job['id'],
    ]);
    if (is_wp_error($created)) {
        sun_mcp_optimizer_job_write($job['id'], [
            'status' => 'error',
            'error' => $created->get_error_message(),
        ]);
        return $created;
    }
    $password = (string) $created[0];
    $uuid = (string) ($created[1]['uuid'] ?? '');
    sun_mcp_optimizer_job_write($job['id'], [
        'user_id' => (int) $user->ID,
        'app_uuid' => $uuid,
        'status' => 'queued',
    ]);

    $body = [
        'name' => 'WP speed preflight',
        'prompt' => ['text' => sun_mcp_optimizer_cloud_prompt($job)],
        'mcpServers' => [
            [
                'name' => 'sun-optimizer',
                'type' => 'http',
                'url' => sun_mcp_optimizer_mcp_url(),
                'headers' => [
                    'X-WP-Username' => $user->user_login,
                    'X-WP-App-Password' => $password,
                ],
            ],
        ],
    ];
    $model = sun_mcp_optimizer_cursor_model();
    if ($model !== '') {
        $body['model'] = ['id' => $model];
    }

    $result = sun_mcp_optimizer_cursor_request('POST', '/v1/agents', $body);
    if (is_wp_error($result)) {
        sun_mcp_optimizer_revoke_job_password(['user_id' => $user->ID, 'app_uuid' => $uuid]);
        sun_mcp_optimizer_job_write($job['id'], [
            'status' => 'error',
            'error' => $result->get_error_message(),
            'app_uuid' => '',
        ]);
        return $result;
    }

    $agent = isset($result['agent']) && is_array($result['agent']) ? $result['agent'] : [];
    $run = isset($result['run']) && is_array($result['run']) ? $result['run'] : [];
    sun_mcp_optimizer_job_write($job['id'], [
        'status' => 'launched',
        'agent_id' => (string) ($agent['id'] ?? ''),
        'agent_url' => (string) ($agent['url'] ?? ''),
        'run_id' => (string) ($run['id'] ?? ''),
        'error' => '',
    ]);
    sun_mcp_optimizer_schedule_poll();
    $job = sun_mcp_optimizer_jobs_all()[$job['id']];
    return $job;
}

function sun_mcp_optimizer_schedule_poll(): void
{
    if (!wp_next_scheduled('sun_mcp_optimizer_poll')) {
        wp_schedule_single_event(time() + 60, 'sun_mcp_optimizer_poll');
    }
}

function sun_mcp_optimizer_poll_jobs(): void
{
    $pending = false;
    foreach (sun_mcp_optimizer_jobs_all() as $job) {
        if (!is_array($job) || !in_array(($job['status'] ?? ''), ['manual', 'launched', 'running'], true)) {
            continue;
        }
        $pending = true;
        $started = strtotime((string) ($job['created_at'] ?? ''));
        $agent_id = (string) ($job['agent_id'] ?? '');
        $run_id = (string) ($job['run_id'] ?? '');
        $manual = (($job['status'] ?? '') === 'manual') || ($agent_id === '' && $run_id === '');
        $limit = $manual ? 2 * 60 * 60 : 25 * 60;
        if ($started && (time() - $started) > $limit) {
            sun_mcp_optimizer_revoke_job_password($job);
            delete_transient(sun_mcp_optimizer_manual_secret_key((string) $job['id']));
            sun_mcp_optimizer_job_write($job['id'], [
                'status' => 'error',
                'error' => $manual ? 'Ручной прогон истёк' : 'Cloud Agent timed out',
                'app_uuid' => '',
            ]);
            continue;
        }
        if ($manual || $agent_id === '' || $run_id === '') {
            continue;
        }
        $result = sun_mcp_optimizer_cursor_request('GET', '/v1/agents/' . rawurlencode($agent_id) . '/runs/' . rawurlencode($run_id));
        if (is_wp_error($result)) {
            continue;
        }
        $status = (string) ($result['status'] ?? '');
        if (!in_array($status, ['FINISHED', 'ERROR', 'CANCELLED', 'EXPIRED'], true)) {
            sun_mcp_optimizer_job_write($job['id'], ['status' => 'running']);
            continue;
        }
        $summary = (string) ($result['result'] ?? '');
        if (strlen($summary) > 4000) {
            $summary = substr($summary, 0, 4000);
        }
        sun_mcp_optimizer_revoke_job_password($job);
        sun_mcp_optimizer_job_write($job['id'], [
            'status' => $status === 'FINISHED' ? 'finished' : 'error',
            'summary' => $summary !== '' ? $summary : (string) ($job['summary'] ?? ''),
            'error' => $status === 'FINISHED' ? '' : 'Cloud Agent ' . $status,
            'app_uuid' => '',
        ]);
    }
    if ($pending) {
        sun_mcp_optimizer_schedule_poll();
    }
}

add_action('sun_mcp_optimizer_poll', 'sun_mcp_optimizer_poll_jobs');

add_action('admin_init', static function (): void {
    if (!is_admin() || !current_user_can('manage_options')) {
        return;
    }
    if (!isset($_GET['page']) || $_GET['page'] !== 'sun-mcp-optimizer') {
        return;
    }
    sun_mcp_optimizer_poll_jobs();
});

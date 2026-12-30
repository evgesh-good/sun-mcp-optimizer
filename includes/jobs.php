<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_jobs_all(): array
{
    $jobs = get_option('sun_mcp_optimizer_jobs', []);
    return is_array($jobs) ? $jobs : [];
}

function sun_mcp_optimizer_jobs_save(array $jobs): void
{
    if (count($jobs) > 20) {
        $jobs = array_slice($jobs, -20, 20, true);
    }
    update_option('sun_mcp_optimizer_jobs', $jobs, false);
}

function sun_mcp_optimizer_job_create(array $input): array
{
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
        $urls = sun_mcp_optimizer_sample_urls();
    }
    $mode = isset($input['mode']) ? sanitize_key((string) $input['mode']) : 'preflight';
    if ($mode !== 'preflight') {
        $mode = 'preflight';
    }
    $id = 'job_' . gmdate('Ymd_His') . '_' . wp_generate_password(4, false, false);
    $job = [
        'id' => $id,
        'status' => 'queued',
        'mode' => $mode,
        'urls' => $urls,
        'created_at' => gmdate('c'),
        'updated_at' => gmdate('c'),
        'agent_id' => '',
        'agent_url' => '',
        'run_id' => '',
        'summary' => '',
        'error' => '',
    ];
    $jobs = sun_mcp_optimizer_jobs_all();
    $jobs[$id] = $job;
    sun_mcp_optimizer_jobs_save($jobs);
    return $job;
}

function sun_mcp_optimizer_job_update(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $id = isset($input['id']) ? sanitize_text_field((string) $input['id']) : '';
    $jobs = sun_mcp_optimizer_jobs_all();
    if ($id === '' || empty($jobs[$id]) || !is_array($jobs[$id])) {
        return ['dry_run' => $dry, 'error' => 'job not found'];
    }
    $allowed_status = ['queued', 'manual', 'launched', 'running', 'finished', 'error'];
    $next = $jobs[$id];
    if (isset($input['status'])) {
        $status = sanitize_key((string) $input['status']);
        if (in_array($status, $allowed_status, true)) {
            $next['status'] = $status;
        }
    }
    foreach (['agent_id', 'agent_url', 'run_id', 'summary', 'error'] as $key) {
        if (array_key_exists($key, $input)) {
            $next[$key] = sanitize_textarea_field((string) $input[$key]);
        }
    }
    $next['updated_at'] = gmdate('c');
    if ($dry) {
        return ['dry_run' => true, 'would_update' => $next];
    }
    $jobs[$id] = $next;
    sun_mcp_optimizer_jobs_save($jobs);
    if (in_array(($next['status'] ?? ''), ['finished', 'error'], true)) {
        sun_mcp_optimizer_revoke_job_password($next);
        delete_transient(sun_mcp_optimizer_manual_secret_key($id));
        $jobs = sun_mcp_optimizer_jobs_all();
        if (!empty($jobs[$id]) && is_array($jobs[$id])) {
            $jobs[$id]['app_uuid'] = '';
            sun_mcp_optimizer_jobs_save($jobs);
            $next = $jobs[$id];
        }
    }
    return ['dry_run' => false, 'job' => $next];
}

function sun_mcp_optimizer_jobs_list(): array
{
    $jobs = sun_mcp_optimizer_jobs_all();
    return [
        'count' => count($jobs),
        'jobs' => array_values($jobs),
    ];
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sun-opt/v1', '/jobs', [
        [
            'methods' => 'GET',
            'callback' => static function () {
                return sun_mcp_optimizer_jobs_list();
            },
            'permission_callback' => 'sun_mcp_optimizer_can_write',
        ],
        [
            'methods' => 'POST',
            'callback' => static function (WP_REST_Request $request) {
                $params = $request->get_json_params();
                if (!is_array($params)) {
                    $params = [];
                }
                return sun_mcp_optimizer_job_create($params);
            },
            'permission_callback' => 'sun_mcp_optimizer_can_write',
        ],
    ]);

    register_rest_route('sun-opt/v1', '/jobs/(?P<id>[A-Za-z0-9_\-]+)', [
        [
            'methods' => 'POST',
            'callback' => static function (WP_REST_Request $request) {
                $params = $request->get_json_params();
                if (!is_array($params)) {
                    $params = [];
                }
                $params['id'] = (string) $request->get_param('id');
                if (!array_key_exists('dry_run', $params)) {
                    $params['dry_run'] = false;
                }
                return sun_mcp_optimizer_job_update($params);
            },
            'permission_callback' => 'sun_mcp_optimizer_can_write',
        ],
    ]);
});

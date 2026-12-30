<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_mcp_url(): string
{
    return rest_url('sun-mcp-optimizer/v1/mcp');
}

function sun_mcp_optimizer_mcp_versions(): array
{
    return ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
}

function sun_mcp_optimizer_mcp_can_connect()
{
    if (is_user_logged_in() && sun_mcp_optimizer_can_read()) {
        return true;
    }
    return new WP_Error('sun_mcp_optimizer_unauthorized', 'Authentication required.', ['status' => 401]);
}

function sun_mcp_optimizer_mcp_tools(): array
{
    if (!function_exists('wp_get_abilities')) {
        return [];
    }
    $tools = [];
    foreach (wp_get_abilities() as $ability) {
        if (!is_object($ability) || !method_exists($ability, 'get_name')) {
            continue;
        }
        $name = (string) $ability->get_name();
        if (strpos($name, 'opt/') !== 0) {
            continue;
        }
        $schema = method_exists($ability, 'get_input_schema') ? $ability->get_input_schema() : [];
        if (!is_array($schema) || ($schema['type'] ?? '') !== 'object') {
            $schema = ['type' => 'object', 'properties' => new stdClass()];
        }
        $tools[] = [
            'name' => $name,
            'title' => method_exists($ability, 'get_label') ? (string) $ability->get_label() : $name,
            'description' => method_exists($ability, 'get_description') ? (string) $ability->get_description() : '',
            'inputSchema' => $schema,
        ];
    }
    return $tools;
}

function sun_mcp_optimizer_mcp_rpc_error($id, int $code, string $message): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'error' => [
            'code' => $code,
            'message' => $message,
        ],
    ];
}

function sun_mcp_optimizer_mcp_rpc_result($id, $result): array
{
    if (!is_array($result) && !is_object($result)) {
        $result = [];
    }
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => $result,
    ];
}

function sun_mcp_optimizer_mcp_tool_result($id, $payload, bool $is_error = false): array
{
    if (is_wp_error($payload)) {
        $payload = ['error' => $payload->get_error_message()];
        $is_error = true;
    }
    $text = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($text)) {
        $text = '{"error":"encode_failed"}';
        $is_error = true;
    }
    return sun_mcp_optimizer_mcp_rpc_result($id, [
        'content' => [
            [
                'type' => 'text',
                'text' => $text,
            ],
        ],
        'isError' => $is_error,
    ]);
}

function sun_mcp_optimizer_mcp_call_tool($id, array $params): array
{
    $name = (string) ($params['name'] ?? '');
    $arguments = $params['arguments'] ?? [];
    if ($name === '' || strpos($name, 'opt/') !== 0) {
        return sun_mcp_optimizer_mcp_rpc_error($id, -32602, 'Unknown tool.');
    }
    if (!is_array($arguments)) {
        $arguments = [];
    }
    if (!function_exists('wp_get_ability')) {
        return sun_mcp_optimizer_mcp_tool_result($id, ['error' => 'Abilities API is unavailable.'], true);
    }
    $ability = wp_get_ability($name);
    if (!$ability) {
        return sun_mcp_optimizer_mcp_rpc_error($id, -32602, 'Unknown tool.');
    }
    $allowed = $ability->check_permissions($arguments);
    if (is_wp_error($allowed) || $allowed === false) {
        $message = is_wp_error($allowed) ? $allowed->get_error_message() : 'Permission denied.';
        return sun_mcp_optimizer_mcp_tool_result($id, ['error' => $message], true);
    }
    return sun_mcp_optimizer_mcp_tool_result($id, $ability->execute($arguments));
}

function sun_mcp_optimizer_mcp_dispatch(array $message)
{
    $id = $message['id'] ?? null;
    $method = (string) ($message['method'] ?? '');
    $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];
    $is_notification = !array_key_exists('id', $message);

    if ($method === '') {
        return $is_notification ? null : sun_mcp_optimizer_mcp_rpc_error($id, -32600, 'Invalid request.');
    }

    if ($method === 'initialize') {
        $requested = (string) ($params['protocolVersion'] ?? '');
        $versions = sun_mcp_optimizer_mcp_versions();
        $version = in_array($requested, $versions, true) ? $requested : $versions[0];
        return sun_mcp_optimizer_mcp_rpc_result($id, [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => new stdClass(),
            ],
            'serverInfo' => [
                'name' => 'sun-mcp-optimizer',
                'version' => SUN_MCP_OPTIMIZER_VERSION,
            ],
            'instructions' => 'SUN optimizer tools. Read first. Writes need dry_run false only after an explicit command.',
        ]);
    }

    if ($is_notification || strpos($method, 'notifications/') === 0) {
        return null;
    }

    if ($method === 'ping') {
        return sun_mcp_optimizer_mcp_rpc_result($id, new stdClass());
    }

    if ($method === 'tools/list') {
        return sun_mcp_optimizer_mcp_rpc_result($id, [
            'tools' => sun_mcp_optimizer_mcp_tools(),
        ]);
    }

    if ($method === 'tools/call') {
        return sun_mcp_optimizer_mcp_call_tool($id, $params);
    }

    return sun_mcp_optimizer_mcp_rpc_error($id, -32601, 'Method not found.');
}

function sun_mcp_optimizer_mcp_handle(WP_REST_Request $request)
{
    if ($request->get_method() === 'GET' || $request->get_method() === 'DELETE') {
        return new WP_REST_Response(null, 405);
    }

    $raw = (string) $request->get_body();
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return new WP_REST_Response(sun_mcp_optimizer_mcp_rpc_error(null, -32700, 'Parse error.'), 400);
    }

    $batch = array_keys($decoded) === range(0, count($decoded) - 1);
    $messages = $batch ? $decoded : [$decoded];
    $replies = [];
    foreach ($messages as $message) {
        if (!is_array($message)) {
            $replies[] = sun_mcp_optimizer_mcp_rpc_error(null, -32600, 'Invalid request.');
            continue;
        }
        $reply = sun_mcp_optimizer_mcp_dispatch($message);
        if ($reply !== null) {
            $replies[] = $reply;
        }
    }

    if (!$replies) {
        return new WP_REST_Response(null, 202);
    }

    $payload = $batch ? $replies : $replies[0];
    $response = new WP_REST_Response($payload, 200);
    $response->header('Content-Type', 'application/json; charset=' . get_option('blog_charset'));
    return $response;
}

add_action('rest_api_init', static function (): void {
    register_rest_route('sun-mcp-optimizer/v1', '/mcp', [
        [
            'methods' => ['POST'],
            'callback' => 'sun_mcp_optimizer_mcp_handle',
            'permission_callback' => 'sun_mcp_optimizer_mcp_can_connect',
        ],
        [
            'methods' => ['GET', 'DELETE'],
            'callback' => 'sun_mcp_optimizer_mcp_handle',
            'permission_callback' => 'sun_mcp_optimizer_mcp_can_connect',
        ],
    ]);
});

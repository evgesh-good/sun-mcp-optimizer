<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * nginx often strips Authorization. Cursor can send Application Password
 * as X-WP-Username / X-WP-App-Password. Secrets are not stored here.
 */
function sun_mcp_optimizer_incoming_headers(): array
{
    $out = [];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() ?: [] as $name => $value) {
            $out[strtolower((string) $name)] = (string) $value;
        }
    }
    foreach ($_SERVER as $key => $value) {
        if (!is_string($key) || strpos($key, 'HTTP_') !== 0) {
            continue;
        }
        $name = strtolower(str_replace('_', '-', substr($key, 5)));
        if (!isset($out[$name])) {
            $out[$name] = (string) $value;
        }
    }
    return $out;
}

function sun_mcp_optimizer_restore_application_password_auth(): void
{
    $headers = sun_mcp_optimizer_incoming_headers();
    $user = (string) ($headers['x-wp-username'] ?? $_SERVER['HTTP_X_WP_USERNAME'] ?? '');
    $password = (string) ($headers['x-wp-app-password'] ?? $_SERVER['HTTP_X_WP_APP_PASSWORD'] ?? '');
    $header = (string) (
        $headers['authorization']
        ?? $headers['x-authorization']
        ?? $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? ''
    );
    if ($user === '' && $header !== '' && stripos($header, 'basic ') === 0) {
        $decoded = base64_decode(substr($header, 6), true);
        if (is_string($decoded) && strpos($decoded, ':') !== false) {
            [$user, $password] = explode(':', $decoded, 2);
        }
    }
    if ($user === '' && !empty($_SERVER['PHP_AUTH_USER'])) {
        return;
    }
    if ($user === '') {
        return;
    }
    $_SERVER['PHP_AUTH_USER'] = $user;
    $_SERVER['PHP_AUTH_PW'] = $password;
    if (empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode($user . ':' . $password);
    }
}

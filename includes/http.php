<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_curl_protocol(string $url): string
{
    if (!function_exists('curl_init')) {
        return '';
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return '';
    }
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERAGENT => 'SUN-MCP-Optimizer/' . SUN_MCP_OPTIMIZER_VERSION,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
    ]);
    curl_exec($ch);
    $version = curl_getinfo($ch, CURLINFO_HTTP_VERSION);
    curl_close($ch);
    if ($version === CURL_HTTP_VERSION_2_0) {
        return 'HTTP/2';
    }
    if (defined('CURL_HTTP_VERSION_3') && $version === CURL_HTTP_VERSION_3) {
        return 'HTTP/3';
    }
    if ($version === CURL_HTTP_VERSION_1_1) {
        return 'HTTP/1.1';
    }
    if ($version === CURL_HTTP_VERSION_1_0) {
        return 'HTTP/1.0';
    }
    return $version ? (string) $version : '';
}

function sun_mcp_optimizer_probe_url(string $url): array
{
    $chain = [];
    $current = $url;
    $started = microtime(true);
    $last = null;
    for ($i = 0; $i < 8; $i++) {
        $response = sun_mcp_optimizer_fetch($current);
        if (is_wp_error($response)) {
            return [
                'url' => $url,
                'ok' => false,
                'error' => $response->get_error_message(),
                'chain' => $chain,
            ];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $location = sun_mcp_optimizer_header($response, 'location');
        $chain[] = [
            'url' => $current,
            'status' => $status,
            'location' => $location,
        ];
        $last = $response;
        if ($status >= 300 && $status < 400 && $location !== '') {
            $current = sun_mcp_optimizer_normalize_url($location);
            if (strpos($location, 'http') !== 0) {
                $parts = wp_parse_url($chain[$i]['url']);
                $current = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . $location;
            }
            continue;
        }
        break;
    }
    $final = $chain ? $chain[count($chain) - 1]['url'] : $url;
    $ttfb_ms = (int) round((microtime(true) - $started) * 1000);
    return [
        'url' => $url,
        'final_url' => $final,
        'ok' => $last && (int) wp_remote_retrieve_response_code($last) < 400,
        'status' => $last ? (int) wp_remote_retrieve_response_code($last) : 0,
        'redirects' => max(0, count($chain) - 1),
        'chain' => $chain,
        'protocol' => sun_mcp_optimizer_curl_protocol($final),
        'content_encoding' => $last ? sun_mcp_optimizer_header($last, 'content-encoding') : '',
        'cache_control' => $last ? sun_mcp_optimizer_header($last, 'cache-control') : '',
        'expires' => $last ? sun_mcp_optimizer_header($last, 'expires') : '',
        'content_type' => $last ? sun_mcp_optimizer_header($last, 'content-type') : '',
        'ttfb_ms' => $ttfb_ms,
        'server' => $last ? sun_mcp_optimizer_header($last, 'server') : '',
    ];
}

function sun_mcp_optimizer_http_probe(array $input): array
{
    $urls = [];
    if (!empty($input['urls']) && is_array($input['urls'])) {
        foreach ($input['urls'] as $url) {
            $urls[] = sun_mcp_optimizer_normalize_url((string) $url);
        }
    } else {
        $home = home_url('/');
        $urls[] = $home;
        $urls[] = set_url_scheme($home, 'http');
        $host = wp_parse_url($home, PHP_URL_HOST);
        if (is_string($host) && strpos($host, 'www.') !== 0) {
            $urls[] = 'https://www.' . $host . '/';
        }
    }
    $urls = array_values(array_unique($urls));
    $results = [];
    foreach ($urls as $url) {
        $results[] = sun_mcp_optimizer_probe_url($url);
    }
    return [
        'home' => home_url('/'),
        'results' => $results,
    ];
}

function sun_mcp_optimizer_parse_assets(string $html): array
{
    $css = [];
    $js = [];
    if (preg_match_all('/<link[^>]+rel=[\'"]stylesheet[\'"][^>]*>/i', $html, $links)) {
        foreach ($links[0] as $tag) {
            if (preg_match('/href=[\'"]([^\'"]+)/i', $tag, $m)) {
                $css[] = html_entity_decode($m[1]);
            }
        }
    }
    if (preg_match_all('/<script[^>]+src=[\'"]([^\'"]+)[\'"][^>]*>/i', $html, $scripts)) {
        foreach ($scripts[1] as $src) {
            $js[] = html_entity_decode($src);
        }
    }
    return [
        'css' => array_values(array_unique($css)),
        'js' => array_values(array_unique($js)),
    ];
}

function sun_mcp_optimizer_page_html(string $url)
{
    $url = sun_mcp_optimizer_normalize_url($url);
    if (!sun_mcp_optimizer_is_same_site($url)) {
        return new WP_Error('forbidden_url', 'URL must belong to this site.');
    }
    $response = sun_mcp_optimizer_fetch($url, ['redirection' => 5]);
    if (is_wp_error($response)) {
        return $response;
    }
    return [
        'url' => $url,
        'status' => (int) wp_remote_retrieve_response_code($response),
        'html' => (string) wp_remote_retrieve_body($response),
        'headers' => [
            'cache_control' => sun_mcp_optimizer_header($response, 'cache-control'),
            'wpo_cache' => sun_mcp_optimizer_header($response, 'wpo-cache-status'),
            'content_encoding' => sun_mcp_optimizer_header($response, 'content-encoding'),
        ],
    ];
}

function sun_mcp_optimizer_page_assets(array $input)
{
    $page = sun_mcp_optimizer_page_html((string) ($input['url'] ?? ''));
    if (is_wp_error($page)) {
        return $page;
    }
    $assets = sun_mcp_optimizer_parse_assets($page['html']);
    return [
        'url' => $page['url'],
        'status' => $page['status'],
        'html_bytes' => strlen($page['html']),
        'css_count' => count($assets['css']),
        'js_count' => count($assets['js']),
        'css' => $assets['css'],
        'js' => $assets['js'],
        'headers' => $page['headers'],
    ];
}

function sun_mcp_optimizer_page_check(array $input)
{
    $assets = sun_mcp_optimizer_page_assets($input);
    if (is_wp_error($assets)) {
        return $assets;
    }
    $page = sun_mcp_optimizer_page_html((string) ($input['url'] ?? ''));
    if (is_wp_error($page)) {
        return $page;
    }
    $html = $page['html'];
    $lcp_hint = isset($input['lcp_hint']) ? (string) $input['lcp_hint'] : '';
    $lcp_webp = false;
    if ($lcp_hint !== '') {
        $quoted = preg_quote($lcp_hint, '/');
        $lcp_webp = (bool) preg_match('/' . $quoted . '[^"\'\s>]*\.webp/i', $html);
    }
    $js_dupes = [];
    $counts = array_count_values($assets['js']);
    foreach ($counts as $src => $count) {
        if ($count > 1) {
            $js_dupes[] = ['src' => $src, 'count' => $count];
        }
    }
    return [
        'url' => $assets['url'],
        'status' => $assets['status'],
        'html_bytes' => $assets['html_bytes'],
        'css_count' => $assets['css_count'],
        'js_count' => $assets['js_count'],
        'css' => $assets['css'],
        'js' => $assets['js'],
        'headers' => $assets['headers'],
        'markers' => [
            'form' => (bool) preg_match('/<form[\s>]/i', $html),
            'slider' => (stripos($html, 'swiper') !== false || stripos($html, 'slider') !== false),
            'menu' => (stripos($html, 'menu') !== false),
            'picture_webp' => (stripos($html, '<picture') !== false || stripos($html, '.webp') !== false),
            'captcha' => (stripos($html, 'recaptcha') !== false || stripos($html, 'captcha') !== false),
            'html2canvas' => (stripos($html, 'html2canvas') !== false),
        ],
        'lcp_hint' => $lcp_hint,
        'lcp_webp_in_html' => $lcp_webp,
        'duplicate_js' => $js_dupes,
        'cache_status' => $assets['headers']['wpo_cache'],
    ];
}

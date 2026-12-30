<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_site_scan(array $input = []): array
{
    $urls = [];
    if (!empty($input['urls']) && is_array($input['urls'])) {
        foreach ($input['urls'] as $url) {
            $norm = sun_mcp_optimizer_normalize_url((string) $url);
            if (sun_mcp_optimizer_is_same_site($norm)) {
                sun_mcp_optimizer_add_sample_url($urls, $norm, 8);
            }
        }
    }
    if (!$urls) {
        $urls = sun_mcp_optimizer_sample_urls();
    }

    $http = sun_mcp_optimizer_http_probe([]);
    $home_probe = [];
    foreach (($http['results'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $probe_url = (string) ($row['url'] ?? '');
        if ($probe_url === home_url('/') || $probe_url === home_url()) {
            $home_probe = $row;
            break;
        }
    }
    if (!$home_probe && !empty($http['results'][0]) && is_array($http['results'][0])) {
        $home_probe = $http['results'][0];
    }

    $pages = [];
    $asset_pages = [];
    $max_html = 0;
    $max_css = 0;
    $max_js = 0;
    $has_webp = false;
    $has_html2canvas = false;
    $has_form = false;
    $uncached = false;
    $dupes = false;
    foreach ($urls as $url) {
        $check = sun_mcp_optimizer_page_check(['url' => $url]);
        if (is_wp_error($check)) {
            $pages[] = [
                'url' => $url,
                'ok' => false,
                'error' => $check->get_error_message(),
            ];
            continue;
        }
        $html_bytes = (int) ($check['html_bytes'] ?? 0);
        $css_count = (int) ($check['css_count'] ?? 0);
        $js_count = (int) ($check['js_count'] ?? 0);
        $max_html = max($max_html, $html_bytes);
        $max_css = max($max_css, $css_count);
        $max_js = max($max_js, $js_count);
        $markers = is_array($check['markers'] ?? null) ? $check['markers'] : [];
        $has_webp = $has_webp || !empty($markers['picture_webp']);
        $has_html2canvas = $has_html2canvas || !empty($markers['html2canvas']);
        $has_form = $has_form || !empty($markers['form']);
        $cache_status = strtolower((string) ($check['cache_status'] ?? ''));
        if ($cache_status !== '' && $cache_status !== 'cached') {
            $uncached = true;
        }
        if (!empty($check['duplicate_js'])) {
            $dupes = true;
        }
        $page_row = [
            'url' => (string) ($check['url'] ?? $url),
            'ok' => true,
            'html_bytes' => $html_bytes,
            'css_count' => $css_count,
            'js_count' => $js_count,
            'cache_status' => (string) ($check['cache_status'] ?? ''),
            'webp' => !empty($markers['picture_webp']),
        ];
        $pages[] = $page_row;
        $asset_pages[] = $page_row + [
            'css' => is_array($check['css'] ?? null) ? $check['css'] : [],
            'js' => is_array($check['js'] ?? null) ? $check['js'] : [],
        ];
    }

    $owners = sun_mcp_optimizer_owners();
    $plugins = sun_mcp_optimizer_plugin_audit($asset_pages);
    $findings = [];
    $protocol = (string) ($home_probe['protocol'] ?? '');
    $ttfb = (int) ($home_probe['ttfb_ms'] ?? 0);
    if ($protocol !== '' && $protocol !== 'HTTP/2' && $protocol !== 'HTTP/3') {
        $findings[] = [
            'title' => 'Сервер отвечает по ' . $protocol,
            'detail' => 'HTTP/2 или HTTP/3 обычно быстрее отдают много файлов страницы.',
        ];
    }
    if ($ttfb >= 800) {
        $findings[] = [
            'title' => 'Медленный ответ сервера: ' . $ttfb . ' мс',
            'detail' => 'Пока сервер думает, браузер ещё не начинает рисовать страницу.',
        ];
    }
    if ($max_html >= 200000) {
        $findings[] = [
            'title' => 'Тяжёлый HTML: ' . size_format($max_html),
            'detail' => 'Большой документ дольше скачивается и разбирается, особенно на телефоне.',
        ];
    }
    if ($max_css >= 8 || $max_js >= 15) {
        $findings[] = [
            'title' => 'Много файлов CSS и JS: до ' . $max_css . ' CSS и ' . $max_js . ' JS',
            'detail' => 'Каждый лишний файл задерживает показ страницы.',
        ];
    }
    if (!$has_webp) {
        $findings[] = [
            'title' => 'В HTML не видно WebP',
            'detail' => 'Картинки могут отдаваться в более тяжёлом исходном формате.',
        ];
    }
    if ($has_html2canvas) {
        $findings[] = [
            'title' => 'На странице есть html2canvas',
            'detail' => 'Тяжёлая библиотека. Снимать её можно только после проверки, нужна ли она странице.',
        ];
    }
    if ($dupes) {
        $findings[] = [
            'title' => 'Есть повторяющиеся скрипты',
            'detail' => 'Один и тот же файл грузится больше одного раза.',
        ];
    }
    if ($uncached) {
        $findings[] = [
            'title' => 'HTML-кэш не отдал готовую страницу',
            'detail' => 'Повторный заход может снова собирать страницу с нуля.',
        ];
    }
    if (($owners['html_cache'] ?? 'none') === 'none') {
        $findings[] = [
            'title' => 'Нет хозяина HTML-кэша',
            'detail' => 'Без кэша WordPress каждый раз собирает страницу заново.',
        ];
    }
    $ok_pages = 0;
    foreach ($pages as $page) {
        if (!empty($page['ok'])) {
            $ok_pages++;
        }
    }
    if ($ok_pages === 0) {
        $findings[] = [
            'title' => 'Страницы выборки не открылись',
            'detail' => 'Проверка не смогла прочитать HTML. Сначала нужно понять, отвечает ли сайт.',
        ];
    }
    foreach (sun_mcp_optimizer_plugin_findings($plugins) as $plugin_finding) {
        $findings[] = $plugin_finding;
    }

    $worth = count($findings) >= 2;
    $result = [
        'checked_at' => gmdate('c'),
        'urls' => $urls,
        'pages' => $pages,
        'http' => [
            'protocol' => $protocol,
            'ttfb_ms' => $ttfb,
            'status' => (int) ($home_probe['status'] ?? 0),
            'encoding' => (string) ($home_probe['content_encoding'] ?? ''),
        ],
        'facts' => [
            'html' => $max_html ? size_format($max_html) : 'нет данных',
            'css' => (string) $max_css,
            'js' => (string) $max_js,
            'webp' => $has_webp ? 'есть' : 'не видно',
            'cache' => (($owners['html_cache'] ?? 'none') === 'none') ? 'нет' : (string) $owners['html_cache'],
            'form' => $has_form ? 'есть' : 'не видно',
            'plugins' => (string) ((int) ($plugins['active_count'] ?? 0)),
        ],
        'findings' => $findings,
        'plugins' => $plugins,
        'worth' => $worth,
        'verdict' => $worth
            ? 'На сайте есть заметные проблемы скорости. Имеет смысл разбирать оптимизацию дальше.'
            : 'Явных проблем по этой проверке мало. Сначала посмотрите цифры, потом решайте, нужна ли оптимизация.',
        'note' => 'Это техническая проверка плагина, не оценка PageSpeed. Запись на сайт она не делает.',
        'pagespeed' => [],
        'pagespeed_ready' => false,
        'browser' => [],
        'browser_ready' => false,
    ];
    return sun_mcp_optimizer_scan_merge_extras($result);
}

<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_browser_last(): array
{
    $row = get_option('sun_mcp_optimizer_last_browser', []);
    return is_array($row) ? $row : [];
}

function sun_mcp_optimizer_browser_ready(array $row): bool
{
    if (!$row) {
        return false;
    }
    if (!empty($row['error'])) {
        return true;
    }
    return !empty($row['pages']) && is_array($row['pages']);
}

function sun_mcp_optimizer_browser_noise(string $text): bool
{
    $hay = strtolower($text);
    $needles = [
        'requeststorageaccess',
        'third-party cookie',
        'permission denied to access property',
        'blocked a frame with origin',
    ];
    foreach ($needles as $needle) {
        if (strpos($hay, $needle) !== false) {
            return true;
        }
    }
    return false;
}

function sun_mcp_optimizer_browser_clip(string $text, int $limit = 240): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $limit);
    }
    return substr($text, 0, $limit);
}

function sun_mcp_optimizer_browser_save(array $input)
{
    $pages = [];
    foreach ((array) ($input['pages'] ?? []) as $page) {
        if (!is_array($page)) {
            continue;
        }
        $url = sun_mcp_optimizer_normalize_url((string) ($page['url'] ?? ''));
        if ($url === '' || !sun_mcp_optimizer_is_same_site($url)) {
            continue;
        }
        $console = [];
        foreach ((array) ($page['console'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = sun_mcp_optimizer_browser_clip(sanitize_text_field((string) ($item['text'] ?? '')));
            if ($text === '') {
                continue;
            }
            $level = sanitize_key((string) ($item['level'] ?? 'error'));
            if (!in_array($level, ['error', 'warning'], true)) {
                $level = 'error';
            }
            $console[] = [
                'level' => $level,
                'text' => $text,
                'noise' => sun_mcp_optimizer_browser_noise($text),
            ];
            if (count($console) >= 20) {
                break;
            }
        }
        $failed = [];
        foreach ((array) ($page['failed'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $failed_url = esc_url_raw((string) ($item['url'] ?? ''));
            if ($failed_url === '') {
                continue;
            }
            $failed[] = [
                'url' => sun_mcp_optimizer_browser_clip($failed_url, 300),
                'status' => (int) ($item['status'] ?? 0),
                'type' => sanitize_key((string) ($item['type'] ?? '')),
            ];
            if (count($failed) >= 20) {
                break;
            }
        }
        $mixed = [];
        foreach ((array) ($page['mixed'] ?? []) as $mixed_url) {
            $mixed_url = esc_url_raw((string) $mixed_url);
            if ($mixed_url === '') {
                continue;
            }
            $mixed[] = sun_mcp_optimizer_browser_clip($mixed_url, 300);
            if (count($mixed) >= 10) {
                break;
            }
        }
        $pages[] = [
            'url' => $url,
            'console' => $console,
            'failed' => $failed,
            'mixed' => $mixed,
        ];
        if (count($pages) >= 6) {
            break;
        }
    }

    $row = [
        'checked_at' => gmdate('c'),
        'error' => sanitize_text_field((string) ($input['error'] ?? '')),
        'pages' => $pages,
        'dry_run' => sun_mcp_optimizer_dry_run($input),
    ];
    if (!$row['error'] && !$pages) {
        return new WP_Error('empty_browser', 'Нужна хотя бы одна страница своего сайта или текст ошибки.');
    }
    if ($row['dry_run']) {
        return $row;
    }
    unset($row['dry_run']);
    update_option('sun_mcp_optimizer_last_browser', $row, false);
    $scan = get_option('sun_mcp_optimizer_last_scan', []);
    if (is_array($scan) && !empty($scan['verdict'])) {
        update_option('sun_mcp_optimizer_last_scan', sun_mcp_optimizer_scan_merge_extras($scan), false);
    }
    return $row;
}

function sun_mcp_optimizer_browser_summary(array $row): array
{
    $errors = 0;
    $noise = 0;
    $failed = 0;
    $mixed = 0;
    $failed_assets = 0;
    foreach ((array) ($row['pages'] ?? []) as $page) {
        if (!is_array($page)) {
            continue;
        }
        foreach ((array) ($page['console'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!empty($item['noise'])) {
                $noise++;
                continue;
            }
            if (($item['level'] ?? '') === 'error') {
                $errors++;
            }
        }
        foreach ((array) ($page['failed'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $failed++;
            $type = (string) ($item['type'] ?? '');
            if (in_array($type, ['stylesheet', 'script', 'font', 'image', 'document'], true) || $type === '') {
                $failed_assets++;
            }
        }
        $mixed += count((array) ($page['mixed'] ?? []));
    }
    return [
        'errors' => $errors,
        'noise' => $noise,
        'failed' => $failed,
        'failed_assets' => $failed_assets,
        'mixed' => $mixed,
    ];
}

function sun_mcp_optimizer_browser_worth(array $row): bool
{
    if (!empty($row['error'])) {
        return false;
    }
    $summary = sun_mcp_optimizer_browser_summary($row);
    return $summary['errors'] > 0 || $summary['failed_assets'] > 0 || $summary['mixed'] > 0;
}

function sun_mcp_optimizer_scan_strip_browser_findings(array $findings): array
{
    $keep = [];
    foreach ($findings as $row) {
        if (!is_array($row)) {
            continue;
        }
        $title = (string) ($row['title'] ?? '');
        if (
            strpos($title, 'В консоли браузера') === 0
            || strpos($title, 'Есть запросы с ошибкой') === 0
            || strpos($title, 'Есть mixed content') === 0
            || strpos($title, 'Консоль браузера не снята') === 0
        ) {
            continue;
        }
        $keep[] = $row;
    }
    return $keep;
}

function sun_mcp_optimizer_scan_merge_browser(array $scan): array
{
    $row = sun_mcp_optimizer_browser_last();
    $ready = sun_mcp_optimizer_browser_ready($row);
    $scan['browser'] = $ready ? $row : [];
    $scan['browser_ready'] = $ready;
    $scan['findings'] = sun_mcp_optimizer_scan_strip_browser_findings(
        is_array($scan['findings'] ?? null) ? $scan['findings'] : []
    );
    if (!$ready) {
        return $scan;
    }
    if (!empty($row['error'])) {
        $scan['findings'][] = [
            'title' => 'Консоль браузера не снята',
            'detail' => (string) $row['error'],
        ];
        return $scan;
    }
    $summary = sun_mcp_optimizer_browser_summary($row);
    if ($summary['errors'] > 0) {
        $scan['findings'][] = [
            'title' => 'В консоли браузера есть ошибки JavaScript: ' . $summary['errors'],
            'detail' => 'Сначала понять, ломают ли они меню, слайдер, форму или lazy. Чинить вслепую на проверке нельзя.',
        ];
    }
    if ($summary['failed'] > 0) {
        $scan['findings'][] = [
            'title' => 'Есть запросы с ошибкой: ' . $summary['failed'],
            'detail' => 'CSS, JS, шрифт или картинка могут не открываться. Страница при этом иногда выглядит живой.',
        ];
    }
    if ($summary['mixed'] > 0) {
        $scan['findings'][] = [
            'title' => 'Есть mixed content: ' . $summary['mixed'],
            'detail' => 'HTTPS-страница тянет файлы по HTTP. Браузер может их блокировать.',
        ];
    }
    if (sun_mcp_optimizer_browser_worth($row)) {
        $scan['worth'] = true;
        if (!empty($scan['pagespeed_ready']) && empty($scan['pagespeed']['error'])) {
            $scan['verdict'] = 'По проверке сайта, PageSpeed и браузеру сайт стоит разбирать дальше.';
        } else {
            $scan['verdict'] = 'По технической проверке и браузеру сайт стоит разбирать дальше.';
        }
    }
    return $scan;
}

function sun_mcp_optimizer_scan_merge_extras(array $scan): array
{
    $scan = sun_mcp_optimizer_scan_merge_pagespeed($scan);
    return sun_mcp_optimizer_scan_merge_browser($scan);
}

<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_pagespeed_empty_run(): array
{
    return [
        'score' => null,
        'lcp_ms' => null,
        'fcp_ms' => null,
        'cls' => null,
        'tbt_ms' => null,
        'si_ms' => null,
        'tti_ms' => null,
        'ttfb_ms' => null,
        'weight_bytes' => null,
    ];
}

function sun_mcp_optimizer_pagespeed_number($value, bool $float = false)
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_numeric($value)) {
        return null;
    }
    return $float ? (float) $value : (int) round((float) $value);
}

function sun_mcp_optimizer_pagespeed_run($raw): array
{
    $run = sun_mcp_optimizer_pagespeed_empty_run();
    if (!is_array($raw)) {
        return $run;
    }
    $run['score'] = sun_mcp_optimizer_pagespeed_number($raw['score'] ?? null);
    $run['lcp_ms'] = sun_mcp_optimizer_pagespeed_number($raw['lcp_ms'] ?? null);
    $run['fcp_ms'] = sun_mcp_optimizer_pagespeed_number($raw['fcp_ms'] ?? null);
    $run['cls'] = sun_mcp_optimizer_pagespeed_number($raw['cls'] ?? null, true);
    $run['tbt_ms'] = sun_mcp_optimizer_pagespeed_number($raw['tbt_ms'] ?? null);
    $run['si_ms'] = sun_mcp_optimizer_pagespeed_number($raw['si_ms'] ?? null);
    $run['tti_ms'] = sun_mcp_optimizer_pagespeed_number($raw['tti_ms'] ?? null);
    $run['ttfb_ms'] = sun_mcp_optimizer_pagespeed_number($raw['ttfb_ms'] ?? null);
    $run['weight_bytes'] = sun_mcp_optimizer_pagespeed_number($raw['weight_bytes'] ?? null);
    if ($run['score'] !== null) {
        $run['score'] = max(0, min(100, $run['score']));
    }
    return $run;
}

function sun_mcp_optimizer_pagespeed_last(): array
{
    $row = get_option('sun_mcp_optimizer_last_pagespeed', []);
    return is_array($row) ? $row : [];
}

function sun_mcp_optimizer_pagespeed_ready(array $row): bool
{
    if (!$row) {
        return false;
    }
    if (!empty($row['error'])) {
        return true;
    }
    $mobile = is_array($row['mobile'] ?? null) ? $row['mobile'] : [];
    return $mobile !== [] && ($mobile['score'] !== null || $mobile['lcp_ms'] !== null);
}

function sun_mcp_optimizer_pagespeed_save(array $input)
{
    $url = sun_mcp_optimizer_normalize_url((string) ($input['url'] ?? home_url('/')));
    if (!sun_mcp_optimizer_is_same_site($url)) {
        return new WP_Error('forbidden_url', 'URL must belong to this site.');
    }
    $field = [];
    if (!empty($input['field']) && is_array($input['field'])) {
        $field = [
            'overall' => sanitize_text_field((string) ($input['field']['overall'] ?? '')),
            'lcp_ms' => sun_mcp_optimizer_pagespeed_number($input['field']['lcp_ms'] ?? null),
            'inp_ms' => sun_mcp_optimizer_pagespeed_number($input['field']['inp_ms'] ?? null),
            'cls' => sun_mcp_optimizer_pagespeed_number($input['field']['cls'] ?? null, true),
            'fcp_ms' => sun_mcp_optimizer_pagespeed_number($input['field']['fcp_ms'] ?? null),
            'ttfb_ms' => sun_mcp_optimizer_pagespeed_number($input['field']['ttfb_ms'] ?? null),
        ];
    }
    $row = [
        'checked_at' => gmdate('c'),
        'url' => $url,
        'source' => sanitize_key((string) ($input['source'] ?? 'psi')),
        'error' => sanitize_text_field((string) ($input['error'] ?? '')),
        'mobile' => sun_mcp_optimizer_pagespeed_run($input['mobile'] ?? []),
        'desktop' => sun_mcp_optimizer_pagespeed_run($input['desktop'] ?? []),
        'field' => $field,
        'dry_run' => sun_mcp_optimizer_dry_run($input),
    ];
    if ($row['source'] === '') {
        $row['source'] = 'psi';
    }
    if ($row['dry_run']) {
        return $row;
    }
    unset($row['dry_run']);
    update_option('sun_mcp_optimizer_last_pagespeed', $row, false);
    $scan = get_option('sun_mcp_optimizer_last_scan', []);
    if (is_array($scan) && !empty($scan['verdict'])) {
        update_option('sun_mcp_optimizer_last_scan', sun_mcp_optimizer_scan_merge_extras($scan), false);
    }
    return $row;
}

function sun_mcp_optimizer_pagespeed_ms_label($ms): string
{
    if ($ms === null) {
        return 'нет данных';
    }
    if ($ms >= 1000) {
        return rtrim(rtrim(number_format($ms / 1000, 1, ',', ''), '0'), ',') . ' с';
    }
    return (string) $ms . ' мс';
}

function sun_mcp_optimizer_pagespeed_worth(array $row): bool
{
    if (!empty($row['error'])) {
        return false;
    }
    $mobile = is_array($row['mobile'] ?? null) ? $row['mobile'] : [];
    $score = $mobile['score'] ?? null;
    $lcp = $mobile['lcp_ms'] ?? null;
    $cls = $mobile['cls'] ?? null;
    $tbt = $mobile['tbt_ms'] ?? null;
    if ($score !== null && $score < 90) {
        return true;
    }
    if ($lcp !== null && $lcp > 2500) {
        return true;
    }
    if ($cls !== null && $cls > 0.1) {
        return true;
    }
    if ($tbt !== null && $tbt > 200) {
        return true;
    }
    $field = is_array($row['field'] ?? null) ? $row['field'] : [];
    $overall = strtoupper((string) ($field['overall'] ?? ''));
    if (in_array($overall, ['SLOW', 'AVERAGE'], true)) {
        return true;
    }
    if (($field['lcp_ms'] ?? null) !== null && $field['lcp_ms'] > 2500) {
        return true;
    }
    if (($field['cls'] ?? null) !== null && $field['cls'] > 0.1) {
        return true;
    }
    return false;
}

function sun_mcp_optimizer_scan_merge_pagespeed(array $scan): array
{
    $psi = sun_mcp_optimizer_pagespeed_last();
    $ready = sun_mcp_optimizer_pagespeed_ready($psi);
    $scan['pagespeed'] = $ready ? $psi : [];
    $scan['pagespeed_ready'] = $ready;
    $tech_worth = !empty($scan['worth']);
    if ($ready && empty($psi['error'])) {
        $psi_worth = sun_mcp_optimizer_pagespeed_worth($psi);
        $scan['worth'] = $psi_worth || $tech_worth;
        $mobile = is_array($psi['mobile'] ?? null) ? $psi['mobile'] : [];
        $score = $mobile['score'] ?? null;
        $lcp = sun_mcp_optimizer_pagespeed_ms_label($mobile['lcp_ms'] ?? null);
        if ($scan['worth']) {
            $scan['verdict'] = 'По PageSpeed и технической проверке сайт стоит ускорять.';
            if ($score !== null) {
                $scan['verdict'] = 'Мобильный PageSpeed ' . $score . ', LCP ' . $lcp . '. Сайт стоит ускорять.';
            }
        } else {
            $scan['verdict'] = 'По PageSpeed и технической проверке явных проблем мало. Решение за вами.';
            if ($score !== null) {
                $scan['verdict'] = 'Мобильный PageSpeed ' . $score . ', LCP ' . $lcp . '. Явных проблем мало, решение за вами.';
            }
        }
        $scan['note'] = 'Шаг 1: техническая проверка плагина, разбор плагинов, лабораторный PageSpeed и консоль браузера. Запись на сайт они не делают. Советы PageSpeed сами по себе правками не являются.';
    } elseif ($ready && !empty($psi['error'])) {
        $scan['note'] = 'Техническая проверка готова. PageSpeed снять не удалось: ' . $psi['error'] . ' Решение пока по техническим цифрам.';
    } else {
        $scan['note'] = 'Техническая проверка готова. PageSpeed и консоль браузера снимает агент в Cursor и кладёт на этот экран. Пока их нет, вердикт только технический.';
    }
    return $scan;
}

<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_uploads_dir(): string
{
    $uploads = wp_get_upload_dir();
    return (string) ($uploads['basedir'] ?? '');
}

function sun_mcp_optimizer_webp_path(string $source): string
{
    if (class_exists('WPO_WebP_Utils')) {
        return WPO_WebP_Utils::get_destination_path($source);
    }
    return $source . '.webp';
}

function sun_mcp_optimizer_convert_webp(string $source): bool
{
    $dest = sun_mcp_optimizer_webp_path($source);
    if (is_file($dest)) {
        return true;
    }
    if (class_exists('WPO_WebP_Utils') && WPO_WebP_Utils::can_do_webp_conversion()) {
        WPO_WebP_Utils::do_webp_conversion($source);
        if (is_file($dest)) {
            return true;
        }
    }
    if (class_exists('Imagick')) {
        try {
            $image = new Imagick($source);
            $image->setImageFormat('webp');
            $image->setImageCompressionQuality(75);
            $ok = $image->writeImage($dest);
            $image->clear();
            return $ok && is_file($dest);
        } catch (Exception $e) {
            return false;
        }
    }
    if (!function_exists('imagewebp')) {
        return false;
    }
    $info = @getimagesize($source);
    if (!$info) {
        return false;
    }
    $mime = $info['mime'] ?? '';
    if ($mime === 'image/jpeg') {
        $im = @imagecreatefromjpeg($source);
    } elseif ($mime === 'image/png') {
        $im = @imagecreatefrompng($source);
        if ($im) {
            imagepalettetotruecolor($im);
            imagealphablending($im, true);
            imagesavealpha($im, true);
        }
    } else {
        return false;
    }
    if (!$im) {
        return false;
    }
    $ok = imagewebp($im, $dest, 75);
    imagedestroy($im);
    return $ok && is_file($dest);
}

function sun_mcp_optimizer_iter_images(?string $hint = null): Generator
{
    $root = sun_mcp_optimizer_uploads_dir();
    if ($root === '' || !is_dir($root)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif'], true)) {
            continue;
        }
        if ($hint !== null && $hint !== '' && stripos($path, $hint) === false) {
            continue;
        }
        yield $path;
    }
}

function sun_mcp_optimizer_images_scan(array $input): array
{
    $hint = isset($input['hint']) ? (string) $input['hint'] : '';
    $limit = isset($input['limit']) ? (int) $input['limit'] : 50;
    if ($limit < 1) {
        $limit = 50;
    }
    if ($limit > 300) {
        $limit = 300;
    }
    $heavy_bytes = isset($input['heavy_bytes']) ? (int) $input['heavy_bytes'] : 150000;
    $missing = [];
    $heavy = [];
    $odd = [];
    $scanned = 0;
    foreach (sun_mcp_optimizer_iter_images($hint !== '' ? $hint : null) as $path) {
        $scanned++;
        $size = (int) filesize($path);
        $webp = sun_mcp_optimizer_webp_path($path);
        $rel = str_replace(sun_mcp_optimizer_uploads_dir(), '', $path);
        $row = [
            'path' => $path,
            'rel' => $rel,
            'bytes' => $size,
            'webp' => is_file($webp),
            'webp_bytes' => is_file($webp) ? (int) filesize($webp) : 0,
        ];
        if (!is_file($webp) && count($missing) < $limit) {
            $missing[] = $row;
        }
        if ($size >= $heavy_bytes && count($heavy) < $limit) {
            $heavy[] = $row;
        }
        if (preg_match('/[^\x20-\x7E]/', basename($path)) && count($odd) < $limit) {
            $odd[] = $row;
        }
        if ($hint === '' && $scanned >= 4000 && count($missing) >= $limit && count($heavy) >= $limit) {
            break;
        }
    }

    $page_missing_dims = [];
    if (!empty($input['url'])) {
        $page = sun_mcp_optimizer_page_html((string) $input['url']);
        if (!is_wp_error($page) && preg_match_all('/<img\b[^>]*>/i', $page['html'], $imgs)) {
            foreach ($imgs[0] as $tag) {
                $has_w = (bool) preg_match('/\swidth=/i', $tag);
                $has_h = (bool) preg_match('/\sheight=/i', $tag);
                if ($has_w && $has_h) {
                    continue;
                }
                if (preg_match('/\ssrc=[\'"]([^\'"]+)/i', $tag, $m)) {
                    $page_missing_dims[] = html_entity_decode($m[1]);
                }
                if (count($page_missing_dims) >= $limit) {
                    break;
                }
            }
        }
    }

    return [
        'owner' => sun_mcp_optimizer_owners()['images'],
        'scanned' => $scanned,
        'missing_webp' => $missing,
        'heavy' => $heavy,
        'odd_names' => $odd,
        'page_missing_dimensions' => $page_missing_dims,
    ];
}

function sun_mcp_optimizer_images_optimize(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $hint = isset($input['hint']) ? (string) $input['hint'] : '';
    $limit = isset($input['limit']) ? (int) $input['limit'] : 20;
    if ($limit < 1) {
        $limit = 20;
    }
    if ($limit > 100) {
        $limit = 100;
    }
    $targets = [];
    foreach (sun_mcp_optimizer_iter_images($hint !== '' ? $hint : null) as $path) {
        if (is_file(sun_mcp_optimizer_webp_path($path))) {
            continue;
        }
        $targets[] = $path;
        if (count($targets) >= $limit) {
            break;
        }
    }
    if ($dry) {
        return [
            'dry_run' => true,
            'owner' => sun_mcp_optimizer_owners()['images'],
            'would_convert' => $targets,
            'count' => count($targets),
        ];
    }
    $done = [];
    $failed = [];
    foreach ($targets as $path) {
        if (sun_mcp_optimizer_convert_webp($path)) {
            $webp = sun_mcp_optimizer_webp_path($path);
            $done[] = [
                'path' => $path,
                'webp' => $webp,
                'bytes' => (int) filesize($path),
                'webp_bytes' => (int) filesize($webp),
            ];
        } else {
            $failed[] = $path;
        }
    }
    return [
        'dry_run' => false,
        'converted' => $done,
        'failed' => $failed,
    ];
}

function sun_mcp_optimizer_images_verify(array $input)
{
    $url = (string) ($input['url'] ?? home_url('/'));
    $hint = (string) ($input['hint'] ?? '');
    $page = sun_mcp_optimizer_page_html($url);
    if (is_wp_error($page)) {
        return $page;
    }
    $html = $page['html'];
    $found_original = $hint !== '' && stripos($html, $hint) !== false;
    $found_webp = false;
    if ($hint !== '') {
        $found_webp = (bool) preg_match('/' . preg_quote($hint, '/') . '[^"\'\s>]*\.webp/i', $html);
    }
    $disk_webp = [];
    if ($hint !== '') {
        foreach (sun_mcp_optimizer_iter_images($hint) as $path) {
            $webp = sun_mcp_optimizer_webp_path($path);
            $disk_webp[] = [
                'path' => $path,
                'webp_exists' => is_file($webp),
                'webp_bytes' => is_file($webp) ? (int) filesize($webp) : 0,
            ];
            if (count($disk_webp) >= 30) {
                break;
            }
        }
    }
    return [
        'url' => $page['url'],
        'status' => $page['status'],
        'hint' => $hint,
        'original_in_html' => $found_original,
        'webp_in_html' => $found_webp,
        'disk' => $disk_webp,
        'ok' => $hint !== '' && $found_webp,
    ];
}

function sun_mcp_optimizer_rules(): array
{
    $rules = get_option('sun_mcp_optimizer_rules', []);
    return is_array($rules) ? $rules : [];
}

function sun_mcp_optimizer_save_rules(array $rules): void
{
    update_option('sun_mcp_optimizer_rules', $rules, false);
}

function sun_mcp_optimizer_lcp_fix(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $hint = isset($input['hint']) ? sanitize_text_field((string) $input['hint']) : '';
    $url = isset($input['url']) ? (string) $input['url'] : '';
    $rules = sun_mcp_optimizer_rules();
    $next = [
        'hint' => $hint,
        'url' => $url,
        'preload' => true,
    ];
    if ($dry) {
        return ['dry_run' => true, 'would_set' => $next];
    }
    $rules['lcp'] = $next;
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'lcp' => $next];
}

function sun_mcp_optimizer_images_lazy(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $enabled = array_key_exists('enabled', $input) ? (bool) $input['enabled'] : true;
    if ($dry) {
        return ['dry_run' => true, 'would_enable' => $enabled];
    }
    $rules = sun_mcp_optimizer_rules();
    $rules['lazy'] = ['enabled' => $enabled, 'iframes' => true];
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'lazy' => $rules['lazy']];
}

function sun_mcp_optimizer_images_dimensions(array $input): array
{
    $dry = sun_mcp_optimizer_dry_run($input);
    $enabled = array_key_exists('enabled', $input) ? (bool) $input['enabled'] : true;
    if ($dry) {
        return ['dry_run' => true, 'would_enable' => $enabled];
    }
    $rules = sun_mcp_optimizer_rules();
    $rules['dimensions'] = ['enabled' => $enabled];
    sun_mcp_optimizer_save_rules($rules);
    return ['dry_run' => false, 'dimensions' => $rules['dimensions']];
}

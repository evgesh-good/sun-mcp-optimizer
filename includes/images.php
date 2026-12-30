<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_uploads_dir(): string
{
    $uploads = wp_get_upload_dir();
    return (string) ($uploads['basedir'] ?? '');
}

function sun_mcp_optimizer_image_roots(): array
{
    $roots = [];
    $uploads = sun_mcp_optimizer_uploads_dir();
    if ($uploads !== '' && is_dir($uploads)) {
        $roots[] = $uploads;
    }
    $theme = get_stylesheet_directory();
    if ($theme !== '' && is_dir($theme)) {
        $roots[] = $theme;
    }
    $parent = get_template_directory();
    if ($parent !== '' && is_dir($parent) && $parent !== $theme) {
        $roots[] = $parent;
    }
    return $roots;
}

function sun_mcp_optimizer_webp_path(string $source): string
{
    return $source . '.webp';
}

function sun_mcp_optimizer_convert_webp(string $source): bool
{
    $dest = sun_mcp_optimizer_webp_path($source);
    if (is_file($dest)) {
        return true;
    }
    if (!is_file($source) || !is_readable($source)) {
        return false;
    }

    $wrote = false;
    if (class_exists('Imagick')) {
        try {
            $image = new Imagick($source);
            $image->setImageFormat('webp');
            $image->setImageCompressionQuality(75);
            $wrote = (bool) $image->writeImage($dest);
            $image->clear();
        } catch (Exception $e) {
            $wrote = false;
        }
    }

    if (!$wrote || !is_file($dest)) {
        if (!function_exists('imagewebp')) {
            return false;
        }
        $info = @getimagesize($source);
        if (!$info) {
            return false;
        }
        $mime = $info['mime'] ?? '';
        $im = null;
        if ($mime === 'image/jpeg') {
            $im = @imagecreatefromjpeg($source);
        } elseif ($mime === 'image/png') {
            $im = @imagecreatefrompng($source);
            if ($im) {
                imagepalettetotruecolor($im);
                imagealphablending($im, true);
                imagesavealpha($im, true);
            }
        } elseif ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
            $im = @imagecreatefromgif($source);
        }
        if (!$im) {
            return false;
        }
        $wrote = (bool) imagewebp($im, $dest, 75);
        imagedestroy($im);
    }

    if (!$wrote || !is_file($dest)) {
        return false;
    }
    if ((int) filesize($dest) >= (int) filesize($source)) {
        @unlink($dest);
        return false;
    }
    return true;
}

function sun_mcp_optimizer_iter_images(?string $hint = null): Generator
{
    foreach (sun_mcp_optimizer_image_roots() as $root) {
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
        $rel = $path;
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
        'owner' => 'SUN MCP optimizer',
        'engine' => 'sun',
        'converter' => class_exists('Imagick') ? 'imagick' : (function_exists('imagewebp') ? 'gd' : 'none'),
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
            'owner' => 'SUN MCP optimizer',
            'engine' => 'sun',
            'would_convert' => $targets,
            'count' => count($targets),
        ];
    }
    $rules = sun_mcp_optimizer_rules();
    $rules['webp'] = ['enabled' => true];
    sun_mcp_optimizer_save_rules($rules);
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
        'owner' => 'SUN MCP optimizer',
        'engine' => 'sun',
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
        'engine' => 'sun',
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

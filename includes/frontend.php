<?php
if (!defined('ABSPATH')) {
    exit;
}

function sun_mcp_optimizer_frontend_needed(): bool
{
    $rules = sun_mcp_optimizer_rules();
    return !empty($rules['lcp'])
        || !empty($rules['lazy']['enabled'])
        || !empty($rules['dimensions']['enabled'])
        || !empty($rules['webp']['enabled'])
        || !empty($rules['dequeue'])
        || !empty($rules['delayed_scripts'])
        || !empty($rules['fonts'])
        || !empty($rules['used_css']['enabled']);
}

function sun_mcp_optimizer_scope_matches(array $rule): bool
{
    $scope = $rule['scope'] ?? 'home';
    if ($scope === 'all') {
        return true;
    }
    if ($scope === 'home') {
        return is_front_page();
    }
    $path = wp_parse_url(home_url(add_query_arg([])), PHP_URL_PATH);
    $current = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) : '';
    foreach (($rule['paths'] ?? []) as $allowed) {
        if ($current === $allowed || untrailingslashit($current) === untrailingslashit((string) $allowed)) {
            return true;
        }
    }
    return false;
}

function sun_mcp_optimizer_local_image_path(string $src): string
{
    $src = html_entity_decode($src);
    if (strpos($src, '//') === 0) {
        $src = (is_ssl() ? 'https:' : 'http:') . $src;
    }
    if (strpos($src, '/') === 0) {
        $src = home_url($src);
    }
    $src = (string) preg_replace('/[?#].*$/', '', $src);

    $uploads = wp_get_upload_dir();
    $baseurl = (string) ($uploads['baseurl'] ?? '');
    $basedir = (string) ($uploads['basedir'] ?? '');
    if ($baseurl !== '' && strpos($src, $baseurl) === 0) {
        return $basedir . substr($src, strlen($baseurl));
    }

    $theme_url = get_stylesheet_directory_uri();
    $theme_dir = get_stylesheet_directory();
    if ($theme_url !== '' && strpos($src, $theme_url) === 0) {
        return $theme_dir . substr($src, strlen($theme_url));
    }

    $parent_url = get_template_directory_uri();
    $parent_dir = get_template_directory();
    if ($parent_url !== '' && $parent_url !== $theme_url && strpos($src, $parent_url) === 0) {
        return $parent_dir . substr($src, strlen($parent_url));
    }

    return '';
}

function sun_mcp_optimizer_svg_size(string $path): array
{
    $raw = @file_get_contents($path, false, null, 0, 4000);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    if (!preg_match('/<svg\b[^>]*>/i', $raw, $m)) {
        return [];
    }
    $tag = $m[0];
    $width = 0;
    $height = 0;
    if (preg_match('/\bwidth\s*=\s*[\'"]?\s*([0-9]*\.?[0-9]+)/i', $tag, $wm)) {
        $width = (int) round((float) $wm[1]);
    }
    if (preg_match('/\bheight\s*=\s*[\'"]?\s*([0-9]*\.?[0-9]+)/i', $tag, $hm)) {
        $height = (int) round((float) $hm[1]);
    }
    if ($width > 0 && $height > 0) {
        return [$width, $height];
    }
    if (preg_match('/\bviewBox\s*=\s*[\'"]?\s*([0-9.\-]+)\s+([0-9.\-]+)\s+([0-9.]+)\s+([0-9.]+)/i', $tag, $vb)) {
        $vb_w = (int) round((float) $vb[3]);
        $vb_h = (int) round((float) $vb[4]);
        if ($vb_w > 0 && $vb_h > 0) {
            return [$vb_w, $vb_h];
        }
    }
    return [];
}

function sun_mcp_optimizer_local_image_size(string $src): array
{
    $path = sun_mcp_optimizer_local_image_path($src);
    if ($path === '') {
        return [];
    }
    $candidates = [$path];
    if (preg_match('/\.webp$/i', $path)) {
        $candidates[] = (string) preg_replace('/\.webp$/i', '', $path);
    }
    foreach ($candidates as $candidate) {
        if ($candidate === '' || !is_file($candidate)) {
            continue;
        }
        $info = @getimagesize($candidate);
        if ($info) {
            return [(int) $info[0], (int) $info[1]];
        }
        if (preg_match('/\.svg$/i', $candidate)) {
            $svg = sun_mcp_optimizer_svg_size($candidate);
            if ($svg) {
                return $svg;
            }
        }
    }
    return [];
}

function sun_mcp_optimizer_foreign_webp_html(): bool
{
    $active = (array) get_option('active_plugins', []);
    if (in_array('wp-optimize/wp-optimize.php', $active, true)) {
        $wpo_cache = get_option('wpo_cache_config', []);
        if (!is_array($wpo_cache)) {
            $wpo_cache = [];
        }
        if (!empty($wpo_cache['use_webp_images']) || (string) get_option('wp-optimize-webp_conversion') === '1') {
            return true;
        }
    }
    foreach ([
        'ewww-image-optimizer/ewww-image-optimizer.php',
        'imagify/imagify.php',
        'shortpixel-image-optimiser/wp-shortpixel.php',
        'webp-express/webp-express.php',
    ] as $file) {
        if (in_array($file, $active, true)) {
            return true;
        }
    }
    return false;
}

function sun_mcp_optimizer_maybe_webp_url(string $src): string
{
    if (sun_mcp_optimizer_foreign_webp_html()) {
        return $src;
    }
    $path = sun_mcp_optimizer_local_image_path($src);
    if ($path === '' || preg_match('/\.webp$/i', $path)) {
        return $src;
    }
    if (!preg_match('/\.(jpe?g|png)$/i', $path)) {
        return $src;
    }
    $webp = $path . '.webp';
    if (!is_file($webp)) {
        return $src;
    }
    $clean = (string) preg_replace('/[?#].*$/', '', $src);
    return $clean . '.webp';
}

function sun_mcp_optimizer_filter_html(string $html): string
{
    $rules = sun_mcp_optimizer_rules();
    $lcp = isset($rules['lcp']['hint']) ? (string) $rules['lcp']['hint'] : '';

    if (!empty($rules['dequeue']) && is_array($rules['dequeue'])) {
        foreach ($rules['dequeue'] as $rule) {
            if (empty($rule['needle']) || !sun_mcp_optimizer_scope_matches($rule)) {
                continue;
            }
            $needle = preg_quote((string) $rule['needle'], '#');
            $html = preg_replace('#<script[^>]+src=[\'"][^\'"]*' . $needle . '[^\'"]*[\'"][^>]*>\s*</script>#i', '', $html);
            $html = preg_replace('#<link[^>]+href=[\'"][^\'"]*' . $needle . '[^\'"]*[\'"][^>]*>#i', '', $html);
        }
    }

    if (!empty($rules['dimensions']['enabled']) || $lcp !== '' || !empty($rules['lazy']['enabled']) || !empty($rules['webp']['enabled'])) {
        $html = preg_replace_callback('/<img\b[^>]*>/i', static function ($m) use ($rules, $lcp) {
            $tag = $m[0];
            $src = '';
            if (preg_match('/\ssrc\s*=\s*[\'"]([^\'"]+)/i', $tag, $sm)) {
                $src = $sm[1];
            }
            if (!sun_mcp_optimizer_foreign_webp_html() && (!empty($rules['webp']['enabled']) || !empty($rules['dimensions']['enabled']) || $lcp !== '')) {
                $webp_src = $src !== '' ? sun_mcp_optimizer_maybe_webp_url($src) : '';
                if ($webp_src !== '' && $webp_src !== $src) {
                    $tag = preg_replace('/\ssrc\s*=\s*([\'"])' . preg_quote($src, '/') . '\1/i', ' src="' . esc_url($webp_src) . '"', $tag, 1);
                    $src = $webp_src;
                }
            }
            $is_lcp = $lcp !== '' && $src !== '' && stripos($src, $lcp) !== false;
            if ($is_lcp) {
                $tag = preg_replace('/\sloading=[\'"][^\'"]*[\'"]/i', '', $tag);
                if (stripos($tag, 'fetchpriority=') === false) {
                    $tag = preg_replace('/<img\b/i', '<img fetchpriority="high"', $tag, 1);
                }
            } elseif (!empty($rules['lazy']['enabled']) && stripos($tag, 'loading=') === false) {
                $skip_lazy = $src !== '' && (stripos($src, 'logo') !== false || stripos($src, 'favicon') !== false);
                if (!$skip_lazy) {
                    $tag = preg_replace('/<img\b/i', '<img loading="lazy"', $tag, 1);
                }
            }
            if ((!empty($rules['dimensions']['enabled']) || $is_lcp) && $src !== '') {
                $has_w = (bool) preg_match('/\swidth=/i', $tag);
                $has_h = (bool) preg_match('/\sheight=/i', $tag);
                if (!$has_w || !$has_h) {
                    $size = sun_mcp_optimizer_local_image_size($src);
                    if ($size) {
                        if (!$has_w) {
                            $tag = preg_replace('/<img\b/i', '<img width="' . $size[0] . '"', $tag, 1);
                        }
                        if (!$has_h) {
                            $tag = preg_replace('/<img\b/i', '<img height="' . $size[1] . '"', $tag, 1);
                        }
                    }
                }
            }
            return $tag;
        }, $html);
    }

    if (!empty($rules['lazy']['iframes'])) {
        $html = preg_replace_callback('/<iframe\b[^>]*>/i', static function ($m) {
            $tag = $m[0];
            if (stripos($tag, 'loading=') === false) {
                $tag = preg_replace('/<iframe\b/i', '<iframe loading="lazy"', $tag, 1);
            }
            return $tag;
        }, $html);
    }

    if (!empty($rules['delayed_scripts']['needles']) && is_array($rules['delayed_scripts']['needles'])) {
        $has_form = (bool) preg_match('/<form[\s>]/i', $html);
        $html = preg_replace_callback('/<script\b[^>]*src=[\'"]([^\'"]+)[\'"][^>]*>\s*<\/script>/i', static function ($m) use ($rules, $has_form) {
            $src = $m[1];
            foreach ($rules['delayed_scripts']['needles'] as $needle) {
                if ($needle === '') {
                    continue;
                }
                if (stripos($src, (string) $needle) === false) {
                    continue;
                }
                if (!empty($rules['delayed_scripts']['skip_recaptcha_when_form']) && $has_form && stripos($src, 'recaptcha') !== false) {
                    return $m[0];
                }
                return '<script type="text/plain" data-sun-delay="' . esc_attr($src) . '"></script>';
            }
            return $m[0];
        }, $html);
        if (strpos($html, 'data-sun-delay') !== false) {
            $loader = '<script>(function(){var d=false;function l(){if(d)return;d=true;document.querySelectorAll("script[data-sun-delay]").forEach(function(s){var n=document.createElement("script");n.src=s.getAttribute("data-sun-delay");n.async=true;document.body.appendChild(n);});}["scroll","click","keydown","touchstart"].forEach(function(e){window.addEventListener(e,l,{once:true,passive:true});});setTimeout(l,8000);})();</script>';
            $html = str_ireplace('</body>', $loader . '</body>', $html);
        }
    }

    if (!empty($rules['fonts']['display'])) {
        $html = preg_replace('/font-display\s*:\s*block/i', 'font-display:swap', $html);
        if (!empty($rules['fonts']['trim_weights'])) {
            $html = preg_replace_callback('/https?:\/\/fonts\.googleapis\.com\/css[^\'"\s>]+/i', static function ($m) {
                $url = $m[0];
                $url = preg_replace('/:wght@[0-9;,]+/i', ':wght@400;700', $url);
                return $url;
            }, $html);
        }
    }

    if (!empty($rules['used_css']['enabled'])) {
        $key = md5(home_url(add_query_arg([])));
        $page = $rules['used_css']['pages'][$key] ?? null;
        if (!$page) {
            $current = home_url($_SERVER['REQUEST_URI'] ?? '/');
            $page = $rules['used_css']['pages'][md5($current)] ?? null;
        }
        if (is_array($page) && !empty($page['css'])) {
            $css = (string) $page['css'];
            if (!empty($page['safelist']) && is_array($page['safelist'])) {
                $css .= "\n/* safelist kept in source stylesheets */\n";
            }
            $html = preg_replace('/<link[^>]+rel=[\'"]stylesheet[\'"][^>]*>/i', '', $html);
            $html = preg_replace('/<\/head>/i', '<style id="sun-used-css">' . $css . '</style></head>', $html, 1);
        }
    }

    $html = preg_replace_callback('#url\(([\'"]?)((?:https?:)?//[^\'")]+\.(?:jpe?g|png))\1\)#i', static function ($m) {
        $url = $m[2];
        $path = sun_mcp_optimizer_local_image_path($url);
        if ($path === '' || !is_file($path . '.webp')) {
            return $m[0];
        }
        return str_replace($url, $url . '.webp', $m[0]);
    }, $html);

    return $html;
}

add_action('template_redirect', static function (): void {
    if (is_admin() || wp_doing_ajax() || !sun_mcp_optimizer_frontend_needed()) {
        return;
    }
    ob_start('sun_mcp_optimizer_filter_html');
});

add_action('wp_head', static function (): void {
    $rules = sun_mcp_optimizer_rules();
    if (empty($rules['lcp']['preload']) || empty($rules['lcp']['hint'])) {
        return;
    }
    $url = (string) ($rules['lcp']['url'] ?? '');
    if ($url === '') {
        return;
    }
    echo '<link rel="preload" as="image" href="' . esc_url($url) . '" fetchpriority="high">' . "\n";
}, 1);

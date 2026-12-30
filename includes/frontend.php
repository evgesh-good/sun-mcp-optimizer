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

function sun_mcp_optimizer_local_image_size(string $src): array
{
    $src = html_entity_decode($src);
    $uploads = wp_get_upload_dir();
    $baseurl = (string) ($uploads['baseurl'] ?? '');
    $basedir = (string) ($uploads['basedir'] ?? '');
    if ($baseurl === '' || strpos($src, $baseurl) !== 0) {
        $home = home_url('/');
        if (strpos($src, '/') === 0) {
            $src = home_url($src);
        }
        if (strpos($src, $baseurl) !== 0) {
            return [];
        }
    }
    $path = $basedir . substr($src, strlen($baseurl));
    $path = preg_replace('/\.webp$/', '', $path);
    if (!is_file($path)) {
        return [];
    }
    $info = @getimagesize($path);
    if (!$info) {
        return [];
    }
    return [(int) $info[0], (int) $info[1]];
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

    if (!empty($rules['dimensions']['enabled']) || $lcp !== '' || !empty($rules['lazy']['enabled'])) {
        $html = preg_replace_callback('/<img\b[^>]*>/i', static function ($m) use ($rules, $lcp) {
            $tag = $m[0];
            $src = '';
            if (preg_match('/\ssrc\s*=\s*[\'"]([^\'"]+)/i', $tag, $sm)) {
                $src = $sm[1];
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

    $html = preg_replace_callback('#url\(([\'"]?)((?:https?:)?//[^\'")]+/wp-content/uploads/[^\'")]+\.(?:jpe?g|png))\1\)#i', static function ($m) {
        $url = $m[2];
        $abs = $url;
        if (strpos($url, '//') === 0) {
            $abs = 'https:' . $url;
        }
        $uploads = wp_get_upload_dir();
        $baseurl = (string) ($uploads['baseurl'] ?? '');
        $basedir = (string) ($uploads['basedir'] ?? '');
        $pathurl = preg_replace('#^https?:#', '', $abs);
        $basecmp = preg_replace('#^https?:#', '', $baseurl);
        if ($baseurl === '' || strpos($pathurl, $basecmp) !== 0) {
            return $m[0];
        }
        $file = $basedir . substr($pathurl, strlen($basecmp)) . '.webp';
        if (!is_file($file)) {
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

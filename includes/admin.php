<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_menu', static function (): void {
    add_menu_page(
        'SUN optimizer',
        'SUN optimizer',
        'manage_options',
        'sun-mcp-optimizer',
        'sun_mcp_optimizer_admin_page',
        'dashicons-performance',
        81
    );
});

add_action('admin_enqueue_scripts', static function (string $hook): void {
    if ($hook !== 'toplevel_page_sun-mcp-optimizer') {
        return;
    }
    $base = plugin_dir_url(SUN_MCP_OPTIMIZER_FILE) . 'assets/';
    wp_enqueue_style('sun-mcp-optimizer-admin', $base . 'admin.css', [], SUN_MCP_OPTIMIZER_VERSION);
    wp_enqueue_script('sun-mcp-optimizer-admin', $base . 'admin.js', [], SUN_MCP_OPTIMIZER_VERSION, true);
    wp_localize_script('sun-mcp-optimizer-admin', 'sunOptAdmin', [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('sun_opt_ajax'),
    ]);
});

function sun_mcp_optimizer_admin_urls($raw): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $raw))));
}

function sun_mcp_optimizer_admin_close_stale_manual(): void
{
    foreach (sun_mcp_optimizer_jobs_all() as $job) {
        if (!is_array($job)) {
            continue;
        }
        $status = (string) ($job['status'] ?? '');
        $launch = (string) ($job['launch'] ?? '');
        if ($status === 'manual' || ($launch === 'manual' && $status === 'running')) {
            sun_mcp_optimizer_manual_close((string) ($job['id'] ?? ''));
        }
    }
}

function sun_mcp_optimizer_admin_state(): array
{
    $scan = get_option('sun_mcp_optimizer_last_scan', []);
    if (!is_array($scan)) {
        $scan = [];
    }
    if (!empty($scan['verdict'])) {
        $scan = sun_mcp_optimizer_scan_merge_extras($scan);
    }
    $preflight = get_option('sun_mcp_optimizer_last_preflight', []);
    if (!is_array($preflight)) {
        $preflight = [];
    }
    $owners = sun_mcp_optimizer_owners();
    $owner_rows = [];
    foreach (['images', 'html_cache', 'minify', 'unused_css', 'lazy', 'theme_compiler'] as $key) {
        $value = (string) ($owners[$key] ?? '');
        $owner_rows[] = [
            'key' => $key,
            'label' => sun_mcp_optimizer_admin_owner_label($key),
            'value' => ($value !== '' && $value !== 'none') ? $value : 'нет',
        ];
    }
    $risks = [];
    $decision_labels = ['do' => 'делать', 'later' => 'отложить', 'skip' => 'не трогать'];
    foreach (($preflight['risks'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $decision = strtolower((string) ($row['decision'] ?? ''));
        $risks[] = [
            'step' => sun_mcp_optimizer_admin_step_label((string) ($row['step'] ?? '')),
            'decision' => $decision,
            'decision_label' => $decision_labels[$decision] ?? $decision,
            'risk' => sun_mcp_optimizer_admin_risk_label((string) ($row['risk'] ?? '')),
            'reason' => sun_mcp_optimizer_admin_reason((string) ($row['reason'] ?? '')),
        ];
    }
    $journal_rows = [];
    $journal = sun_mcp_optimizer_journal(['limit' => 15]);
    foreach (array_reverse($journal['items'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $journal_rows[] = [
            'time' => (string) ($row['time'] ?? ''),
            'ability' => (string) ($row['ability'] ?? ''),
            'dry_run' => !empty($row['dry_run']),
            'ok' => !empty($row['ok']),
        ];
    }
    $has_plan = !empty($preflight['plan']) && is_array($preflight['plan']);
    $has_scan = !empty($scan['verdict']);
    return [
        'has_scan' => $has_scan,
        'verdict' => (string) ($scan['verdict'] ?? ''),
        'worth' => !empty($scan['worth']),
        'scan_note' => (string) ($scan['note'] ?? ''),
        'facts' => is_array($scan['facts'] ?? null) ? $scan['facts'] : [],
        'findings' => is_array($scan['findings'] ?? null) ? $scan['findings'] : [],
        'http' => is_array($scan['http'] ?? null) ? $scan['http'] : [],
        'scan_urls' => is_array($scan['urls'] ?? null) ? $scan['urls'] : [],
        'pagespeed' => is_array($scan['pagespeed'] ?? null) ? $scan['pagespeed'] : [],
        'pagespeed_ready' => !empty($scan['pagespeed_ready']),
        'plugins' => is_array($scan['plugins'] ?? null) ? $scan['plugins'] : [],
        'browser' => is_array($scan['browser'] ?? null) ? $scan['browser'] : [],
        'browser_ready' => !empty($scan['browser_ready']),
        'profile' => (string) ($preflight['profile'] ?? ''),
        'scheme' => (string) ($preflight['scheme_hint'] ?? ''),
        'has_plan' => $has_plan,
        'write_allowed' => !empty($preflight['write_allowed']),
        'risks' => $risks,
        'checked' => array_values(array_filter(array_map(static function ($page) {
            return is_array($page) ? (string) ($page['url'] ?? '') : '';
        }, is_array($preflight['pages'] ?? null) ? $preflight['pages'] : []))),
        'owners' => $owner_rows,
        'journal' => $journal_rows,
    ];
}

add_action('wp_ajax_sun_opt', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Недостаточно прав.'], 403);
    }
    check_ajax_referer('sun_opt_ajax', 'nonce');
    $do = isset($_POST['do']) ? sanitize_key((string) wp_unslash($_POST['do'])) : '';
    $message = 'Готово.';

    $urls_raw = isset($_POST['urls']) ? wp_unslash($_POST['urls']) : '';
    if ($do === 'scan') {
        $result = sun_mcp_optimizer_site_scan(['urls' => sun_mcp_optimizer_admin_urls($urls_raw)]);
        update_option('sun_mcp_optimizer_last_scan', $result, false);
        $message = 'Проверка сайта готова.';
    } elseif ($do === 'preflight') {
        $scan = get_option('sun_mcp_optimizer_last_scan', []);
        if (!is_array($scan) || empty($scan['verdict'])) {
            wp_send_json_error(['message' => 'Сначала проверьте сайт. Риски снимают только перед правками.', 'state' => sun_mcp_optimizer_admin_state()]);
        }
        $result = sun_mcp_optimizer_preflight(['urls' => sun_mcp_optimizer_admin_urls($urls_raw)]);
        update_option('sun_mcp_optimizer_last_preflight', $result, false);
        $message = 'Риски сняты. Это ещё не оптимизация.';
    } elseif ($do !== 'state') {
        wp_send_json_error(['message' => 'Неизвестное действие.']);
    }

    wp_send_json_success([
        'message' => $message,
        'state' => sun_mcp_optimizer_admin_state(),
    ]);
});

function sun_mcp_optimizer_admin_badge(string $value, string $tone = ''): string
{
    $key = strtolower($tone !== '' ? $tone : $value);
    $class = 'sun-opt__badge';
    if (in_array($key, ['do', 'finished', 'yes', 'ok'], true)) {
        $class .= ' is-do is-ok';
    } elseif (in_array($key, ['later', 'manual', 'queued', 'launched', 'running', 'wait'], true)) {
        $class .= ' is-later is-wait';
    } elseif (in_array($key, ['skip', 'error', 'no', 'bad'], true)) {
        $class .= ' is-skip is-bad';
    }
    return '<span class="' . esc_attr($class) . '">' . esc_html($value) . '</span>';
}

function sun_mcp_optimizer_admin_owner_label(string $key): string
{
    $labels = [
        'images' => 'Картинки',
        'html_cache' => 'HTML-кэш',
        'minify' => 'Минификация',
        'unused_css' => 'Unused CSS',
        'lazy' => 'Lazy load',
        'theme_compiler' => 'Сборка темы',
    ];
    return $labels[$key] ?? $key;
}

function sun_mcp_optimizer_admin_step_label(string $step): string
{
    $labels = [
        'backup' => 'Бэкап',
        'second-html-cache' => 'Второй HTML-кэш',
        'images-webp-gaps' => 'Дыры WebP',
        'lcp-lazy-dimensions' => 'LCP, lazy и размеры',
        'lazy-below-fold' => 'Lazy ниже первого экрана',
        'minify' => 'Минификация',
        'unused-css-inside-files' => 'Unused CSS внутри файлов',
        'dequeue-whole-unused-files' => 'Целые лишние файлы',
        'dequeue-html2canvas' => 'html2canvas',
        'delay-third-party-files' => 'Отложить сторонние файлы',
        'delay-inline-third-party' => 'Inline-счётчики',
        'delay-or-dequeue-captcha' => 'Captcha и формы',
        'font-display-swap' => 'font-display: swap',
        'server-http2-static-cache' => 'HTTP/2 и кэш статики',
        'cache-warmup-shop' => 'Прогрев магазина',
        'theme-cache-purge' => 'Сброс кэша темы',
    ];
    return $labels[$step] ?? $step;
}

function sun_mcp_optimizer_admin_risk_label(string $risk): string
{
    $labels = [
        'high' => 'высокий',
        'medium' => 'средний',
        'low' => 'низкий',
    ];
    return $labels[strtolower($risk)] ?? $risk;
}

function sun_mcp_optimizer_admin_reason(string $reason): string
{
    $labels = [
        'Without a fresh backup optimization must not write.' => 'Без свежего бэкапа оптимизация не должна ничего записывать.',
        'Fresh backup is recorded.' => 'Свежий бэкап записан.',
        'A second HTML cache can serve stale pages or break admin and forms.' => 'Второй HTML-кэш может отдать устаревшие страницы или сломать админку и формы.',
        'Fill missing WebP through the current image owner. Check HTML, not only disk.' => 'Дыры WebP закрывать через текущего хозяина картинок. Проверять HTML, а не только диск.',
        'Safe if the first screen stays without lazy and the LCP image is identified.' => 'Безопасно, если первый экран остаётся без lazy и картинка LCP определена.',
        'A slider is present. Lazy can hide the first slide if the first screen is guessed wrong.' => 'На странице есть слайдер. Lazy может спрятать первый слайд, если первый экран определён неверно.',
        'Lazy below the fold is usually safe after a first-screen check.' => 'Lazy ниже первого экрана обычно безопасен после проверки первого экрана.',
        'Theme compiler already concatenates scripts. A second minify engine can break the theme.' => 'Сборщик темы уже склеивает скрипты. Второй движок минификации может сломать тему.',
        'Minify already has an owner. Do not enable a second engine.' => 'У минификации уже есть хозяин. Второй движок не включать.',
        'Minify is free, but only after cache and page checks.' => 'Минификация свободна, но только после проверки кэша и страниц.',
        'Builder unused CSS often breaks menus, popups and sliders. Not on the first pass.' => 'Unused CSS конструктора часто ломает меню, попапы и слайдеры. На первом проходе не включать.',
        'Used CSS needs a visual check and safelist. Not before the safe layer is verified.' => 'Used CSS нужен визуальный контроль и safelist. Не раньше проверки безопасного слоя.',
        'Drop a whole file only after page-check shows the template does not need it.' => 'Целый файл снимать только после проверки, что шаблон его не использует.',
        'html2canvas may feed a price or screenshot feature. Do not drop it until that page is checked.' => 'html2canvas может питать цены или снимок экрана. Не снимать, пока страница не проверена.',
        'Delay can speed the first load and still break counters or widgets. Check after the change.' => 'Отсрочка может ускорить первую загрузку и сломать счётчики или виджеты. После изменения проверить.',
        'Inline Metrika, GTM or calltracking is not a separate file. Current delay will not catch it.' => 'Встроенные Метрика, GTM или коллтрекинг не отдельный файл. Текущая отсрочка их не поймает.',
        'Forms and captcha must keep working. Do not delay captcha on a form page without a live form check.' => 'Формы и captcha должны работать. Captcha на странице с формой не откладывать без живой проверки формы.',
        'font-display swap is usually safe. Trimming weights is a separate later step.' => 'font-display: swap обычно безопасен. Обрезка начертаний — отдельный поздний шаг.',
        'HTTP/2 and static Cache-Control are server edits. Backup server configs first. The plugin does not write nginx.' => 'HTTP/2 и Cache-Control статики — правки сервера. Сначала бэкап конфигов. Плагин nginx не пишет.',
        'Cart and account pages must stay out of aggressive cache warmup.' => 'Корзину и кабинет нельзя греть агрессивным прогревом кэша.',
        'Avada cache reset can fail on FTP credentials. Have a manual purge path.' => 'Сброс кэша Avada может упасть на FTP. Нужен ручной способ очистки.',
        'No fresh readable backup. Writes stay blocked.' => 'Нет свежего читаемого бэкапа. Запись остаётся закрытой.',
    ];
    return $labels[$reason] ?? $reason;
}

add_action('admin_post_sun_opt_scan', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die('Forbidden');
    }
    check_admin_referer('sun_opt_scan');
    $raw = isset($_POST['urls']) ? (string) wp_unslash($_POST['urls']) : '';
    $urls = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)));
    update_option('sun_mcp_optimizer_last_scan', sun_mcp_optimizer_site_scan(['urls' => $urls]), false);
    wp_safe_redirect(admin_url('admin.php?page=sun-mcp-optimizer&scan=1'));
    exit;
});

add_action('admin_post_sun_opt_preflight', static function (): void {
    if (!current_user_can('manage_options')) {
        wp_die('Forbidden');
    }
    check_admin_referer('sun_opt_preflight');
    $scan = get_option('sun_mcp_optimizer_last_scan', []);
    if (!is_array($scan) || empty($scan['verdict'])) {
        wp_safe_redirect(admin_url('admin.php?page=sun-mcp-optimizer&need_scan=1'));
        exit;
    }
    $raw = isset($_POST['urls']) ? (string) wp_unslash($_POST['urls']) : '';
    $urls = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)));
    $result = sun_mcp_optimizer_preflight(['urls' => $urls]);
    update_option('sun_mcp_optimizer_last_preflight', $result, false);
    wp_safe_redirect(admin_url('admin.php?page=sun-mcp-optimizer&preflight=1'));
    exit;
});

function sun_mcp_optimizer_admin_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    sun_mcp_optimizer_admin_close_stale_manual();
    $owners = sun_mcp_optimizer_owners();
    $scan = get_option('sun_mcp_optimizer_last_scan', []);
    if (!is_array($scan)) {
        $scan = [];
    }
    if (!empty($scan['verdict'])) {
        $scan = sun_mcp_optimizer_scan_merge_extras($scan);
    }
    $preflight = get_option('sun_mcp_optimizer_last_preflight', []);
    if (!is_array($preflight)) {
        $preflight = [];
    }
    $journal = sun_mcp_optimizer_journal(['limit' => 15]);
    $need_scan = !empty($_GET['need_scan']);
    $open = 'score';
    $owner_keys = ['images', 'html_cache', 'minify', 'unused_css', 'lazy', 'theme_compiler'];
    $profile = (string) ($preflight['profile'] ?? '');
    $scheme = (string) ($preflight['scheme_hint'] ?? '');
    $has_scan = !empty($scan['verdict']);
    $has_plan = !empty($preflight['plan']) && is_array($preflight['plan']);
    $facts = is_array($scan['facts'] ?? null) ? $scan['facts'] : [];
    $findings = is_array($scan['findings'] ?? null) ? $scan['findings'] : [];
    $http = is_array($scan['http'] ?? null) ? $scan['http'] : [];
    $scan_urls = is_array($scan['urls'] ?? null) ? $scan['urls'] : [];
    $pagespeed = is_array($scan['pagespeed'] ?? null) ? $scan['pagespeed'] : [];
    $pagespeed_ready = !empty($scan['pagespeed_ready']);
    $plugins = is_array($scan['plugins'] ?? null) ? $scan['plugins'] : [];
    $browser = is_array($scan['browser'] ?? null) ? $scan['browser'] : [];
    $browser_ready = !empty($scan['browser_ready']);
    $psi_mobile = is_array($pagespeed['mobile'] ?? null) ? $pagespeed['mobile'] : [];
    $psi_desktop = is_array($pagespeed['desktop'] ?? null) ? $pagespeed['desktop'] : [];
    $psi_field = is_array($pagespeed['field'] ?? null) ? $pagespeed['field'] : [];
    ?>
    <div class="wrap sun-opt" data-sun-open="<?php echo esc_attr($open); ?>">
        <div class="sun-opt__top">
            <div>
                <h1>SUN optimizer <span class="sun-opt__mark"><?php echo esc_html(SUN_MCP_OPTIMIZER_VERSION); ?></span></h1>
                <p class="sun-opt__lead">Сначала проверка, стоит ли ускорять сайт. Риски снимаются только перед правками. Запись отсюда не запускается.</p>
                <?php $update = sun_mcp_optimizer_update_status(); ?>
                <p class="sun-opt__version is-<?php echo esc_attr((string) $update['state']); ?>">Версия <?php echo esc_html((string) $update['version']); ?>. <?php echo esc_html((string) $update['label']); ?></p>
                <p class="sun-opt__version">Адрес для Cursor: <code><?php echo esc_html(sun_mcp_optimizer_mcp_url()); ?></code></p>
            </div>
            <div class="sun-opt__live" id="sun-opt-live">Готово</div>
        </div>
        <div class="sun-opt__toast" id="sun-opt-toast" hidden></div>

        <?php if ($need_scan) : ?>
            <div class="notice notice-warning"><p>Сначала проверьте сайт. Риски снимают только перед правками.</p></div>
        <?php endif; ?>

        <ol class="sun-opt__chain" id="sun-opt-chain">
            <li class="<?php echo $has_scan ? 'is-done' : 'is-now'; ?>">1. Проверить сайт</li>
            <li class="<?php echo $has_plan ? 'is-done' : ($has_scan ? 'is-now' : ''); ?>">2. Снять риски перед правками</li>
            <li>3. Запись только после бэкапа и явной команды</li>
        </ol>

        <div class="sun-opt__tabs" role="tablist">
            <button type="button" data-sun-tab="score">Работа</button>
            <button type="button" data-sun-tab="journal">Журнал</button>
        </div>

        <section class="sun-opt__panel" data-sun-panel="score">
            <div class="sun-opt__card">
                <h2>1. Проверка сайта</h2>
                <p>Плагин смотрит стек сайта: ответ сервера, HTML, CSS/JS, WebP, кэш и активные плагины. PageSpeed, консоль браузера и сеть снимает агент в Cursor и кладёт сюда. Вместе они отвечают, стоит ли ускорять сайт. Запись на этом шаге не делается.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-sun-action="scan">
                    <?php wp_nonce_field('sun_opt_scan'); ?>
                    <input type="hidden" name="action" value="sun_opt_scan">
                    <p class="sun-opt__hint">Страницы выбирать не нужно. Плагин сам возьмёт главную и несколько разных шаблонов. Весь сайт не обходится.</p>
                    <details class="sun-opt__more">
                        <summary>Указать страницы вручную</summary>
                        <label>
                            <span>По одной в строке. Пусто — выбрать самому.</span>
                            <textarea name="urls" rows="3" placeholder="<?php echo esc_attr(home_url('/')); ?>"></textarea>
                        </label>
                    </details>
                    <div class="sun-opt__actions">
                        <button class="button button-primary">Проверить сайт</button>
                    </div>
                </form>
                <div id="sun-opt-scan">
                <?php if ($has_scan) : ?>
                    <p class="sun-opt__verdict <?php echo !empty($scan['worth']) ? 'is-worth' : 'is-calm'; ?>"><?php echo esc_html((string) $scan['verdict']); ?></p>
                    <p class="sun-opt__hint"><?php echo esc_html((string) ($scan['note'] ?? '')); ?></p>
                    <div class="sun-opt__grid sun-opt__grid--facts">
                        <div class="sun-opt__stat"><span>Протокол</span><strong><?php echo esc_html((string) ($http['protocol'] ?? 'нет данных')); ?></strong></div>
                        <div class="sun-opt__stat"><span>Ответ сервера</span><strong><?php echo esc_html(!empty($http['ttfb_ms']) ? ((string) $http['ttfb_ms'] . ' мс') : 'нет данных'); ?></strong></div>
                        <div class="sun-opt__stat"><span>HTML</span><strong><?php echo esc_html((string) ($facts['html'] ?? 'нет данных')); ?></strong></div>
                        <div class="sun-opt__stat"><span>CSS / JS</span><strong><?php echo esc_html((string) ($facts['css'] ?? '0') . ' / ' . (string) ($facts['js'] ?? '0')); ?></strong></div>
                        <div class="sun-opt__stat"><span>WebP</span><strong><?php echo esc_html((string) ($facts['webp'] ?? 'нет данных')); ?></strong></div>
                        <div class="sun-opt__stat"><span>HTML-кэш</span><strong><?php echo esc_html((string) ($facts['cache'] ?? 'нет данных')); ?></strong></div>
                        <div class="sun-opt__stat"><span>Плагины</span><strong><?php echo esc_html((string) ($facts['plugins'] ?? 'нет данных')); ?></strong></div>
                    </div>
                    <?php if ($findings) : ?>
                        <ul class="sun-opt__findings">
                            <?php foreach ($findings as $row) : ?>
                                <?php if (!is_array($row)) { continue; } ?>
                                <li>
                                    <strong><?php echo esc_html((string) ($row['title'] ?? '')); ?></strong>
                                    <span><?php echo esc_html((string) ($row['detail'] ?? '')); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else : ?>
                        <p class="sun-opt__empty">Заметных проблем по этой проверке нет.</p>
                    <?php endif; ?>
                    <?php if ($scan_urls) : ?>
                        <p class="sun-opt__hint">Проверены страницы: <?php echo esc_html(implode(', ', $scan_urls)); ?></p>
                    <?php endif; ?>
                    <div class="sun-opt__psi">
                        <h3>Плагины</h3>
                        <?php if ($plugins) : ?>
                            <p class="sun-opt__hint">Активных плагинов: <?php echo esc_html((string) ((int) ($plugins['active_count'] ?? 0))); ?>. На этом шаге они не выключаются.</p>
                            <?php if (!empty($plugins['overlap'])) : ?>
                                <ul class="sun-opt__findings">
                                    <?php foreach ($plugins['overlap'] as $row) : ?>
                                        <?php if (!is_array($row)) { continue; } ?>
                                        <li>
                                            <strong><?php echo esc_html('Несколько хозяев: ' . (string) ($row['task'] ?? '')); ?></strong>
                                            <span><?php echo esc_html(implode(', ', (array) ($row['plugins'] ?? []))); ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if (!empty($plugins['loads_everywhere'])) : ?>
                                <ul class="sun-opt__findings">
                                    <?php foreach ($plugins['loads_everywhere'] as $row) : ?>
                                        <?php if (!is_array($row)) { continue; } ?>
                                        <li>
                                            <strong><?php echo esc_html((string) ($row['name'] ?? '')); ?></strong>
                                            <span><?php echo !empty($row['keep']) ? 'Нужен сайту, но грузит файлы на всех проверенных страницах.' : 'Грузит CSS или JS на всех проверенных страницах.'; ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if (empty($plugins['overlap']) && empty($plugins['loads_everywhere']) && empty($plugins['review'])) : ?>
                                <p class="sun-opt__empty">По плагинам явных пересечений на этой выборке нет.</p>
                            <?php endif; ?>
                        <?php else : ?>
                            <p class="sun-opt__empty">Разбор плагинов появится после проверки сайта.</p>
                        <?php endif; ?>
                    </div>
                    <div class="sun-opt__psi">
                        <h3>Консоль и сеть</h3>
                        <?php if ($browser_ready && !empty($browser['error'])) : ?>
                            <p class="sun-opt__empty">Консоль снять не удалось: <?php echo esc_html((string) $browser['error']); ?></p>
                        <?php elseif ($browser_ready) : ?>
                            <?php foreach (($browser['pages'] ?? []) as $page) : ?>
                                <?php if (!is_array($page)) { continue; } ?>
                                <p class="sun-opt__hint"><?php echo esc_html((string) ($page['url'] ?? '')); ?></p>
                                <?php
                                $console_rows = is_array($page['console'] ?? null) ? $page['console'] : [];
                                $failed_rows = is_array($page['failed'] ?? null) ? $page['failed'] : [];
                                $mixed_rows = is_array($page['mixed'] ?? null) ? $page['mixed'] : [];
                                ?>
                                <?php if (!$console_rows && !$failed_rows && !$mixed_rows) : ?>
                                    <p class="sun-opt__empty">На этой странице ошибок консоли и битых запросов не видно.</p>
                                <?php else : ?>
                                    <ul class="sun-opt__findings">
                                        <?php foreach ($console_rows as $item) : ?>
                                            <?php if (!is_array($item)) { continue; } ?>
                                            <li>
                                                <strong><?php echo !empty($item['noise']) ? 'Шум консоли' : 'Ошибка JavaScript'; ?></strong>
                                                <span><?php echo esc_html((string) ($item['text'] ?? '')); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                        <?php foreach ($failed_rows as $item) : ?>
                                            <?php if (!is_array($item)) { continue; } ?>
                                            <li>
                                                <strong><?php echo esc_html('Запрос ' . (string) ((int) ($item['status'] ?? 0))); ?></strong>
                                                <span><?php echo esc_html((string) ($item['url'] ?? '')); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                        <?php foreach ($mixed_rows as $mixed_url) : ?>
                                            <li>
                                                <strong>Mixed content</strong>
                                                <span><?php echo esc_html((string) $mixed_url); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <p class="sun-opt__empty">Консоль и сеть ещё не сняты. Их снимает агент в Cursor: главная и несколько шаблонов, как гость.</p>
                        <?php endif; ?>
                    </div>
                    <div class="sun-opt__psi">
                        <h3>PageSpeed</h3>
                        <?php if ($pagespeed_ready && !empty($pagespeed['error'])) : ?>
                            <p class="sun-opt__empty">PageSpeed снять не удалось: <?php echo esc_html((string) $pagespeed['error']); ?></p>
                        <?php elseif ($pagespeed_ready) : ?>
                            <div class="sun-opt__table">
                            <table class="widefat striped">
                                <thead><tr><th></th><th>Телефон</th><th>Компьютер</th></tr></thead>
                                <tbody>
                                    <tr><td>Оценка</td><td><?php echo esc_html(($psi_mobile['score'] ?? null) !== null ? (string) $psi_mobile['score'] : 'нет данных'); ?></td><td><?php echo esc_html(($psi_desktop['score'] ?? null) !== null ? (string) $psi_desktop['score'] : 'нет данных'); ?></td></tr>
                                    <tr><td>LCP</td><td><?php echo esc_html(sun_mcp_optimizer_pagespeed_ms_label($psi_mobile['lcp_ms'] ?? null)); ?></td><td><?php echo esc_html(sun_mcp_optimizer_pagespeed_ms_label($psi_desktop['lcp_ms'] ?? null)); ?></td></tr>
                                    <tr><td>CLS</td><td><?php echo esc_html(($psi_mobile['cls'] ?? null) !== null ? (string) $psi_mobile['cls'] : 'нет данных'); ?></td><td><?php echo esc_html(($psi_desktop['cls'] ?? null) !== null ? (string) $psi_desktop['cls'] : 'нет данных'); ?></td></tr>
                                    <tr><td>TBT</td><td><?php echo esc_html(sun_mcp_optimizer_pagespeed_ms_label($psi_mobile['tbt_ms'] ?? null)); ?></td><td><?php echo esc_html(sun_mcp_optimizer_pagespeed_ms_label($psi_desktop['tbt_ms'] ?? null)); ?></td></tr>
                                    <tr><td>Вес</td><td><?php echo esc_html(!empty($psi_mobile['weight_bytes']) ? size_format((int) $psi_mobile['weight_bytes']) : 'нет данных'); ?></td><td><?php echo esc_html(!empty($psi_desktop['weight_bytes']) ? size_format((int) $psi_desktop['weight_bytes']) : 'нет данных'); ?></td></tr>
                                </tbody>
                            </table>
                            </div>
                            <?php if ($psi_field) : ?>
                                <p class="sun-opt__hint">Полевые данные Chrome: LCP <?php echo esc_html(sun_mcp_optimizer_pagespeed_ms_label($psi_field['lcp_ms'] ?? null)); ?>, CLS <?php echo esc_html(($psi_field['cls'] ?? null) !== null ? (string) $psi_field['cls'] : 'нет данных'); ?><?php echo !empty($psi_field['overall']) ? ', итог ' . esc_html((string) $psi_field['overall']) : ''; ?>.</p>
                            <?php endif; ?>
                        <?php else : ?>
                            <p class="sun-opt__empty">Цифры PageSpeed ещё не сняты. Их снимает агент в Cursor: главная, телефон и компьютер. Плагин Google сам не вызывает.</p>
                        <?php endif; ?>
                    </div>
                <?php else : ?>
                    <p class="sun-opt__empty">Сначала нажмите «Проверить сайт». Пока нет проверки, риски снимать рано.</p>
                <?php endif; ?>
                </div>
            </div>

            <div class="sun-opt__grid">
                <div class="sun-opt__stat"><span>Профиль</span><strong id="sun-opt-profile"><?php echo $profile !== '' ? esc_html($profile) : 'ещё не снят'; ?></strong></div>
                <div class="sun-opt__stat"><span>Схема</span><strong id="sun-opt-scheme"><?php echo $scheme !== '' ? esc_html($scheme) : 'ещё не выбрана'; ?></strong></div>
                <div class="sun-opt__stat"><span>Запись</span><strong id="sun-opt-write"><?php echo $has_plan ? (!empty($preflight['write_allowed']) ? 'разрешена бэкапом' : 'заблокирована') : ($has_scan ? 'сначала снимите риски' : 'сначала проверьте сайт'); ?></strong></div>
            </div>

            <div class="sun-opt__card">
                <h2>2. Риски перед правками</h2>
                <p>Нужны только если после проверки решите ускорять сайт. Таблица говорит, что делать, что отложить и что не трогать. Сама по себе она ничего не записывает.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-sun-action="preflight">
                    <?php wp_nonce_field('sun_opt_preflight'); ?>
                    <input type="hidden" name="action" value="sun_opt_preflight">
                    <p class="sun-opt__hint">Плагин снова возьмёт выборку страниц. Изучать весь сайт не нужно.</p>
                    <details class="sun-opt__more">
                        <summary>Указать страницы вручную</summary>
                        <label>
                            <span>По одной в строке. Пусто — выбрать самому.</span>
                            <textarea name="urls" rows="3" placeholder="<?php echo esc_attr(home_url('/')); ?>"></textarea>
                        </label>
                    </details>
                    <div class="sun-opt__actions">
                        <button class="button button-primary" id="sun-opt-risk-btn" <?php disabled(!$has_scan); ?>>Снять риски</button>
                    </div>
                </form>
                <div id="sun-opt-risks">
                <?php if ($has_plan) : ?>
                    <div class="sun-opt__table">
                    <table class="widefat striped sun-opt__risks">
                        <thead><tr><th>Шаг</th><th>Решение</th><th>Риск</th><th>Почему</th></tr></thead>
                        <tbody>
                        <?php foreach (($preflight['risks'] ?? []) as $row) : ?>
                            <?php if (!is_array($row)) { continue; } ?>
                            <tr>
                                <td><?php echo esc_html(sun_mcp_optimizer_admin_step_label((string) ($row['step'] ?? ''))); ?></td>
                                <?php
                                $decision = strtolower((string) ($row['decision'] ?? ''));
                                $decision_labels = ['do' => 'делать', 'later' => 'отложить', 'skip' => 'не трогать'];
                                ?>
                                <td><?php echo sun_mcp_optimizer_admin_badge($decision_labels[$decision] ?? $decision, $decision); ?></td>
                                <td><?php echo esc_html(sun_mcp_optimizer_admin_risk_label((string) ($row['risk'] ?? ''))); ?></td>
                                <td><?php echo esc_html(sun_mcp_optimizer_admin_reason((string) ($row['reason'] ?? ''))); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php
                    $checked = [];
                    foreach (($preflight['pages'] ?? []) as $page) {
                        if (is_array($page) && !empty($page['url'])) {
                            $checked[] = (string) $page['url'];
                        }
                    }
                    if ($checked) :
                        ?>
                        <p class="sun-opt__hint">Проверены страницы: <?php echo esc_html(implode(', ', $checked)); ?></p>
                    <?php endif; ?>
                <?php else : ?>
                    <p class="sun-opt__empty"><?php echo $has_scan ? 'Таблица появится после снятия рисков.' : 'Сначала проверка сайта, потом риски.'; ?></p>
                <?php endif; ?>
                </div>
            </div>

            <div class="sun-opt__card">
                <h2>3. Запись на сайт</h2>
                <p>Плагин отсюда оптимизацию не включает. Правки делает агент в Cursor: сначала свежий бэкап, потом явная команда, сначала сухой прогон.</p>
            </div>

            <div class="sun-opt__card">
                <h2>Кто чем владеет</h2>
                <p>Один хозяин на задачу. Чужую функцию плагин не включает, если хозяин другой.</p>
                <div class="sun-opt__owners" id="sun-opt-owners">
                    <?php foreach ($owner_keys as $key) : ?>
                        <div class="sun-opt__owner">
                            <span><?php echo esc_html(sun_mcp_optimizer_admin_owner_label($key)); ?></span>
                            <?php $owner_value = (string) ($owners[$key] ?? ''); ?>
                            <strong><?php echo esc_html($owner_value !== '' && $owner_value !== 'none' ? $owner_value : 'нет'); ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="sun-opt__panel" data-sun-panel="journal">
            <div class="sun-opt__card">
                <h2>Журнал команд</h2>
                <p>Последние вызовы плагина. Секреты сюда не пишутся.</p>
                <div id="sun-opt-journal">
                <?php if (empty($journal['items'])) : ?>
                    <p class="sun-opt__empty">Записей ещё нет.</p>
                <?php else : ?>
                    <div class="sun-opt__table">
                    <table class="widefat striped">
                        <thead><tr><th>Время</th><th>Команда</th><th>Сухой прогон</th><th>Результат</th></tr></thead>
                        <tbody>
                        <?php foreach (array_reverse($journal['items'] ?? []) as $row) : ?>
                            <?php if (!is_array($row)) { continue; } ?>
                            <tr>
                                <td><?php echo esc_html((string) ($row['time'] ?? '')); ?></td>
                                <td><code><?php echo esc_html((string) ($row['ability'] ?? '')); ?></code></td>
                                <td><?php echo sun_mcp_optimizer_admin_badge(!empty($row['dry_run']) ? 'да' : 'нет', !empty($row['dry_run']) ? 'wait' : ''); ?></td>
                                <td><?php echo sun_mcp_optimizer_admin_badge(!empty($row['ok']) ? 'ок' : 'ошибка', !empty($row['ok']) ? 'ok' : 'bad'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>
                </div>
            </div>
        </section>
    </div>
    <?php
}

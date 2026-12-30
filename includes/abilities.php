<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_abilities_api_categories_init', static function (): void {
    if (!function_exists('wp_register_ability_category')) {
        return;
    }
    wp_register_ability_category('opt', [
        'label' => 'SUN optimizer',
        'description' => 'WordPress speed optimization for Cursor MCP.',
    ]);
});

function sun_mcp_optimizer_meta(bool $readonly, bool $destructive = false): array
{
    return [
        'public' => true,
        'mcp' => ['public' => true],
        'annotations' => [
            'readonly' => $readonly,
            'destructive' => $destructive,
            'idempotent' => $readonly,
        ],
    ];
}

function sun_mcp_optimizer_register(string $name, array $args): void
{
    $execute = $args['execute_callback'];
    $args['category'] = 'opt';
    $args['execute_callback'] = static function ($input) use ($execute, $name) {
        $input = sun_mcp_optimizer_input($input);
        $result = $execute($input);
        $ok = !is_wp_error($result);
        sun_mcp_optimizer_journal_add($name, [
            'dry_run' => !empty($input['dry_run']),
            'ok' => $ok,
            'note' => $ok ? '' : $result->get_error_message(),
        ]);
        return $result;
    };
    wp_register_ability($name, $args);
}

add_action('wp_abilities_api_init', static function (): void {
    if (!function_exists('wp_register_ability')) {
        return;
    }

    $empty = [
        'type' => 'object',
        'properties' => [
            'unused' => [
                'type' => 'boolean',
                'description' => 'Unused. Call with {}.',
            ],
        ],
    ];
    $dry = [
        'type' => 'object',
        'properties' => [
            'dry_run' => [
                'type' => 'boolean',
                'description' => 'Default true. Set false only after an explicit write command.',
                'default' => true,
            ],
        ],
    ];

    sun_mcp_optimizer_register('opt/plugin-update', [
        'label' => 'Plugin update',
        'description' => 'Check GitHub for a newer SUN MCP optimizer and install it. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_self_update($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/inventory', [
        'label' => 'Inventory',
        'description' => 'Return WordPress, theme, plugins, optimizers, cache, WebP and minify state.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            return sun_mcp_optimizer_inventory();
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/site-scan', [
        'label' => 'Site scan',
        'description' => 'Read-only speed check: HTTP, sample pages, owners, plugin audit, last PageSpeed and browser snapshots, and whether optimization looks worth doing. Does not write.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'urls' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional same-site URLs. Empty means the plugin samples home and a few different templates.',
                ],
            ],
        ],
        'execute_callback' => static function (array $input) {
            $result = sun_mcp_optimizer_site_scan($input);
            update_option('sun_mcp_optimizer_last_scan', $result, false);
            return $result;
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/pagespeed', [
        'label' => 'PageSpeed snapshot',
        'description' => 'Return the last PageSpeed snapshot stored by the Cursor agent. Does not call Google and does not write.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            $row = sun_mcp_optimizer_pagespeed_last();
            $row['ready'] = sun_mcp_optimizer_pagespeed_ready($row);
            return $row;
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/pagespeed-save', [
        'label' => 'Save PageSpeed snapshot',
        'description' => 'Store compact PageSpeed metrics from the Cursor agent. Does not change the site. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'url' => ['type' => 'string'],
                'source' => ['type' => 'string'],
                'error' => ['type' => 'string'],
                'mobile' => ['type' => 'object'],
                'desktop' => ['type' => 'object'],
                'field' => ['type' => 'object'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_pagespeed_save($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/browser', [
        'label' => 'Browser snapshot',
        'description' => 'Return the last browser console and network snapshot stored by the Cursor agent. Does not open a browser and does not write.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            $row = sun_mcp_optimizer_browser_last();
            $row['ready'] = sun_mcp_optimizer_browser_ready($row);
            return $row;
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/browser-save', [
        'label' => 'Save browser snapshot',
        'description' => 'Store compact console errors, failed requests and mixed content from the Cursor agent. Does not change the site. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'error' => ['type' => 'string'],
                'pages' => ['type' => 'array'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_browser_save($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/preflight', [
        'label' => 'Preflight risks',
        'description' => 'Read-only risk table before optimization: profile, scheme hint, do / later / skip, and whether writes are blocked.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'urls' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional same-site URLs. Empty means the plugin samples home and a few different templates.',
                ],
                'path' => ['type' => 'string', 'description' => 'Optional backup archive path for freshness check.'],
                'max_age_hours' => ['type' => 'integer', 'default' => 48],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_preflight($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/jobs-list', [
        'label' => 'Jobs list',
        'description' => 'Return queued and recent Cloud Agent jobs shown in the plugin admin.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            return sun_mcp_optimizer_jobs_list();
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/job-report', [
        'label' => 'Job report',
        'description' => 'Store a Cloud Agent summary on a job. Does not change the site. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'id' => ['type' => 'string'],
                'status' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
                'error' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            if (empty($input['status'])) {
                $input['status'] = 'finished';
            }
            return sun_mcp_optimizer_job_update($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/owners', [
        'label' => 'Task owners',
        'description' => 'Return the current owner of images, HTML cache, minify, unused CSS and lazy load.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            return sun_mcp_optimizer_owners();
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/page-assets', [
        'label' => 'Page assets',
        'description' => 'Fetch a same-site URL and list stylesheet and script files.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string', 'description' => 'Absolute URL or path. Defaults to home.'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_page_assets($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/http-probe', [
        'label' => 'HTTP probe',
        'description' => 'Check HTTPS redirects, protocol, cache headers, compression and TTFB.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'urls' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional URL list. Defaults to home, http home and www.',
                ],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_http_probe($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/page-check', [
        'label' => 'Page check',
        'description' => 'Check HTML weight, assets, cache status, form/slider/menu markers and duplicate scripts.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
                'lcp_hint' => ['type' => 'string', 'description' => 'Filename fragment of the LCP image.'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_page_check($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/rules-list', [
        'label' => 'Rules list',
        'description' => 'Return stored dequeue, delay and used-CSS rules.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            return sun_mcp_optimizer_rules_list();
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/backup-status', [
        'label' => 'Backup status',
        'description' => 'Check whether a backup archive path exists, is readable and fresh. Does not create a backup.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => 'Absolute path to the backup archive on the server.'],
                'max_age_hours' => ['type' => 'integer', 'default' => 48],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_backup_status($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/journal', [
        'label' => 'Journal',
        'description' => 'Return recent optimizer ability calls.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'default' => 50],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_journal($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/snapshot', [
        'label' => 'Snapshot',
        'description' => 'Save optimizer-related options before a write. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'label' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_snapshot($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/rollback', [
        'label' => 'Rollback',
        'description' => 'Restore a snapshot. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'id' => ['type' => 'string', 'description' => 'Snapshot id. Defaults to the latest.'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_rollback($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false, true),
    ]);

    sun_mcp_optimizer_register('opt/purge-cache', [
        'label' => 'Purge cache',
        'description' => 'Purge WP-Optimize HTML cache and Avada cache when those APIs exist. dry_run defaults to true.',
        'input_schema' => $dry,
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_purge_cache($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/cache-warmup', [
        'label' => 'Cache warmup',
        'description' => 'Request home or given same-site URLs to fill HTML cache. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'urls' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_cache_warmup($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/rebuild', [
        'label' => 'Rebuild',
        'description' => 'Purge caches and warm key URLs. Used CSS rebuild comes later. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'urls' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_rebuild($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/images-scan', [
        'label' => 'Images scan',
        'description' => 'Find heavy images, missing WebP copies, odd filenames and images without dimensions.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'hint' => ['type' => 'string'],
                'url' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'default' => 50],
                'heavy_bytes' => ['type' => 'integer', 'default' => 150000],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_images_scan($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/images-optimize', [
        'label' => 'Images optimize',
        'description' => 'Create missing WebP copies with the plugin converter. Does not call other image plugins. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'hint' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'default' => 20],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_images_optimize($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/images-verify', [
        'label' => 'Images verify',
        'description' => 'Open a URL and check whether the hinted image is served as WebP in HTML.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
                'hint' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_images_verify($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/lcp-fix', [
        'label' => 'LCP fix',
        'description' => 'Store LCP hint, preload, fetchpriority, dimensions and disable lazy on the LCP image. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'hint' => ['type' => 'string'],
                'url' => ['type' => 'string', 'description' => 'Absolute LCP image URL for preload.'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_lcp_fix($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/images-lazy', [
        'label' => 'Images lazy',
        'description' => 'Enable lazy loading for images below the first screen and map iframes. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'enabled' => ['type' => 'boolean', 'default' => true],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_images_lazy($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/images-dimensions', [
        'label' => 'Images dimensions',
        'description' => 'Add width and height to local images that miss them. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'enabled' => ['type' => 'boolean', 'default' => true],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_images_dimensions($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/assets-unused-files', [
        'label' => 'Unused whole files',
        'description' => 'Heuristic list of CSS/JS files that a page may not need.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_assets_unused_files($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/assets-dequeue', [
        'label' => 'Dequeue asset',
        'description' => 'Stop loading a CSS/JS file by URL needle on home, all pages or selected paths. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'needle' => ['type' => 'string'],
                'scope' => ['type' => 'string', 'enum' => ['home', 'all', 'paths']],
                'paths' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_assets_dequeue($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/scripts-duplicates', [
        'label' => 'Script duplicates',
        'description' => 'Find duplicate script URLs and repeated third-party loaders.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_scripts_duplicates($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/third-party-delay', [
        'label' => 'Delay third-party scripts',
        'description' => 'Delay selected third-party scripts until interaction. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'needles' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_third_party_delay($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/fonts-scan', [
        'label' => 'Fonts scan',
        'description' => 'Find Google Fonts, font-display values and Avada font display setting.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_fonts_scan($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);

    sun_mcp_optimizer_register('opt/fonts-fix', [
        'label' => 'Fonts fix',
        'description' => 'Set font-display swap and optionally trim Google Font weights. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'trim_weights' => ['type' => 'boolean', 'default' => false],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_fonts_fix($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/css-coverage', [
        'label' => 'CSS coverage',
        'description' => 'Store browser used-CSS for a URL. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'url' => ['type' => 'string'],
                'css' => ['type' => 'string'],
                'source_hash' => ['type' => 'string'],
                'safelist' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_css_coverage($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/css-apply-used', [
        'label' => 'Apply used CSS',
        'description' => 'Enable or disable serving stored used CSS. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'enabled' => ['type' => 'boolean', 'default' => true],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_css_apply_used($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false, true),
    ]);

    sun_mcp_optimizer_register('opt/js-coverage', [
        'label' => 'JS coverage',
        'description' => 'Store JS coverage notes for a URL. dry_run defaults to true.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'dry_run' => ['type' => 'boolean', 'default' => true],
                'url' => ['type' => 'string'],
                'note' => ['type' => 'string'],
            ],
        ],
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_js_coverage($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/js-apply', [
        'label' => 'Apply used JS',
        'description' => 'JS rule stripping is not automatic. Use whole-file dequeue first.',
        'input_schema' => $dry,
        'execute_callback' => static function (array $input) {
            return sun_mcp_optimizer_js_apply($input);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_write',
        'meta' => sun_mcp_optimizer_meta(false),
    ]);

    sun_mcp_optimizer_register('opt/css-stale', [
        'label' => 'Used CSS stale check',
        'description' => 'Compare stored coverage hash with current theme CSS files.',
        'input_schema' => $empty,
        'execute_callback' => static function () {
            return sun_mcp_optimizer_css_stale([]);
        },
        'permission_callback' => 'sun_mcp_optimizer_can_read',
        'meta' => sun_mcp_optimizer_meta(true),
    ]);
});

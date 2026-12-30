<?php
/**
 * Plugin Name: SUN MCP optimizer
 * Description: MCP abilities for WordPress speed optimization: site scan, PageSpeed snapshot, plugin audit, browser console snapshot, inventory, preflight risks, admin screen, HTTP probe, page check, snapshots, cache rebuild.
 * Version: 0.8.3
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Author: SUN
 * License: GPL-2.0-or-later
 * Text Domain: sun-mcp-optimizer
 * Update URI: https://github.com/evgesh-good/sun-mcp-optimizer
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SUN_MCP_OPTIMIZER_VERSION', '0.8.3');
define('SUN_MCP_OPTIMIZER_FILE', __FILE__);
define('SUN_MCP_OPTIMIZER_DIR', plugin_dir_path(__FILE__));
define('SUN_MCP_OPTIMIZER_UPDATE_URI', 'https://github.com/evgesh-good/sun-mcp-optimizer');
define('SUN_MCP_OPTIMIZER_UPDATE_URL', 'https://raw.githubusercontent.com/evgesh-good/sun-mcp-optimizer/main/update.json');

require_once SUN_MCP_OPTIMIZER_DIR . 'includes/auth.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/helpers.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/inventory.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/http.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/cache.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/images.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/assets.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/frontend.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/preflight.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/pagespeed.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/plugins.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/browser.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/scan.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/jobs.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/cloud.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/admin.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/update.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/abilities.php';
require_once SUN_MCP_OPTIMIZER_DIR . 'includes/mcp.php';

sun_mcp_optimizer_restore_application_password_auth();

add_action('plugins_loaded', static function (): void {
    if (!function_exists('wp_register_ability')) {
        add_action('admin_notices', static function (): void {
            if (!current_user_can('activate_plugins')) {
                return;
            }
            echo '<div class="notice notice-error"><p>SUN MCP optimizer needs WordPress 6.9+ with the Abilities API.</p></div>';
        });
    }
});

<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('sun_mcp_optimizer_journal');
delete_option('sun_mcp_optimizer_snapshots');
delete_option('sun_mcp_optimizer_rules');
delete_option('sun_mcp_optimizer_backup');
delete_option('sun_mcp_optimizer_jobs');
delete_option('sun_mcp_optimizer_last_preflight');
delete_option('sun_mcp_optimizer_last_scan');
delete_option('sun_mcp_optimizer_last_pagespeed');
delete_option('sun_mcp_optimizer_last_browser');
delete_option('sun_mcp_optimizer_cursor_key');
delete_option('sun_mcp_optimizer_cursor_model');
delete_option('sun_mcp_optimizer_proxy_url');
delete_option('sun_mcp_optimizer_last_launch_error');
wp_clear_scheduled_hook('sun_mcp_optimizer_poll');
delete_site_transient('sun_mcp_optimizer_update');

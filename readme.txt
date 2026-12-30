=== SUN MCP optimizer ===
Requires at least: 6.9
Requires PHP: 7.4
Stable tag: 0.8.8

MCP abilities for WordPress speed optimization.

The plugin exposes its own MCP endpoint. MCP Adapter is not required. Application Password stays in the MCP client, not in this plugin.

v0.2.0 adds image scan/optimize/verify, LCP/lazy/dimensions, whole-file CSS/JS rules, script duplicates, third-party delay, fonts, and used-CSS storage.

v0.3.0 adds read-only opt/preflight: site profile, scheme hint, and a do / later / skip risk table before any write.

v0.4.0 adds the SUN optimizer admin screen, a job queue, and opt/job-report.

v0.5.0 launches Cloud Agents from the plugin admin. The Cursor API key is stored in WordPress options and shown only as a mask. A temporary application password is created for the run and revoked when the run ends.

v0.5.1 shows the Cursor API error text, code and request id on the admin screen. Secrets are stripped from that message.

v0.5.2 sends Cursor API requests through an optional HTTP proxy stored in WordPress options. The proxy password is shown only as a mask. Other site requests do not use it.

v0.5.3 adds a manual Cloud Agent launch that does not call the Cursor API. The plugin prepares a job, a temporary application password and a prompt. The password is kept in a short-lived transient and revoked when the run is closed.

v0.5.4 restyles the admin screen into four tabs: score, launch, connection and journal.

v0.5.5 runs admin actions over AJAX. The screen updates without a full reload and polls an active run.

v0.5.6 shows the risk table in Russian: step names, risk levels and reasons. Internal preflight codes stay unchanged.

v0.5.7 keeps risk badges on one line and lets the reason column wrap instead of clipping.

v0.5.8 replaces the admin subtitle with a shorter line.

v0.5.9 explains that risk checks use a few sample pages, not every URL on the site.

v0.5.10 picks sample pages automatically. Manual URL lists stay optional. The Cloud Agent is told to choose representative pages itself.

v0.6.0 puts the admin screen in order: first check whether the site needs speed work, then take risks before writes. Cloud Agents, API key and proxy are removed from the admin. Writes still need a backup and an explicit command. Adds read-only opt/site-scan.

v0.6.1 shows a PageSpeed snapshot on the first check. The Cursor agent measures PageSpeed outside WordPress and stores compact metrics with opt/pagespeed-save. The plugin does not call Google and does not keep a PageSpeed API key.

v0.6.2 adds a plugin audit to the first check and a browser console/network snapshot. The Cursor agent opens pages as a guest and stores compact errors with opt/browser-save. Plugins are not disabled on this step.

v0.7.0 adds a private update channel. After this version is installed once, WordPress checks https://sun-agency.ru/sun-mcp-optimizer/update.json and can install later versions itself. The zip checksum is verified before install.

v0.8.0 adds a built-in MCP server at /wp-json/sun-mcp-optimizer/v1/mcp. The site needs only this plugin. MCP Adapter is no longer required.

v0.8.1 removes a duplicate sun_mcp_optimizer_mcp_url() declaration that caused a fatal error on load.

v0.8.2 checks https://github.com/evgesh-good/sun-mcp-optimizer for updates. The zip checksum is still verified before install.

v0.8.3 fixes the MCP ping reply. The handler returned an object where the JSON-RPC helper required an array, so Cursor could not list tools.

v0.8.4 adds the plugin's own image converter. WebP copies are written as filename.webp through Imagick or GD. The plugin no longer calls WP-Optimize WebP helpers. SVG width and height are read from the SVG file when getimagesize() cannot.

v0.8.5 keeps HTML WebP rewrite with the current image HTML owner. The plugin rewrites img src to WebP only when no other WebP HTML rewriter is active.

v0.8.6 adds opt/plugin-update so the agent can install the next GitHub version without the WordPress plugins screen.

v0.8.7 shows GitHub updates on the WordPress plugins screen. The checker no longer keeps a six-hour cache, and it injects the update even when WordPress skips a fresh plugin check.

v0.8.8 adds a version mark on the SUN optimizer admin screen so an installed update is easy to see.

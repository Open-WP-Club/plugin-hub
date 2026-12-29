=== Plugin Hub ===
Contributors: gkanev
Tags: plugins, github, installer, plugin-manager, open-wp-club
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.10.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Install, update, and manage plugins published by Open WP Club through GitHub.

== Description ==

Plugin Hub provides a WordPress admin interface for browsing, installing, updating, and managing the curated plugins published by Open WP Club and distributed through GitHub.

= Features =

* **Open WP Club Catalog**: Browse the curated plugins published by Open WP Club
* **Easy Installation**: Install plugins directly from GitHub with one click
* **Automatic Updates**: Check for and install updates from GitHub releases
* **Plugin Management**: Activate, deactivate, and delete plugins from a centralized interface
* **Beta Plugin Support**: Option to show or hide beta versions (< 1.0.0)
* **Bulk Actions**: Perform actions on multiple plugins simultaneously
* **Plugin Filtering**: Filter plugins by status (active, inactive, updates available, beta)
* **Cache Management**: Built-in caching for improved performance with manual refresh option
* **Secure**: Implements WordPress security best practices with nonce verification and capability checks
* **MU Plugins**: Install and update Open WP Club must-use plugins from the mu-plugin repository, with optional automatic updates
* **Rollback**: Install a previous published GitHub release when needed
* **Activity Log**: Review manual and automatic plugin-management actions
* **GitHub Authentication**: Optionally use a token for higher API limits
* **Quiet Notifications**: Daily update reports are sent only when their contents change

* **List Tables**: Native WordPress tables with bulk actions, sorting, search and pagination
* **Safety Net**: Backups before updates, automatic rollback after a failed health check, version pinning and optional checksum verification
* **Scheduling and Notifications**: Maintenance windows, release-age delay, e-mail and webhook reports
* **WP-CLI**: Manage everything with `wp plugin-hub`

= Requirements =

* WordPress 6.8 or higher
* PHP 8.2 or higher

== Installation ==

1. Upload the `plugin-hub` folder to the `/wp-content/plugins/` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Navigate to the 'Plugin Hub' page under the Plugins menu
4. Start managing your GitHub-hosted plugins!

== Frequently Asked Questions ==

= What GitHub organization does this plugin support? =

Plugin Hub is configured to work with the Open-WP-Club organization by default. The organization can be modified in the source code if needed.

= How does plugin updating work? =

The plugin checks for updates by comparing version numbers from GitHub releases with installed versions. Updates are pulled from the latest GitHub release tags.

= Can I use this with private repositories? =

Plugin Hub installs packages from public GitHub releases. An optional GitHub token increases API rate limits, but private release assets are not currently supported.

= Can I configure the GitHub token outside the database? =

Yes. Define `PLUGIN_HUB_GITHUB_TOKEN` in `wp-config.php`. The constant takes precedence over the token saved in the Plugin Hub admin screen, which becomes read-only while the constant is configured.

= How often is the plugin list cached? =

The plugin list is cached for 24 hours by default to improve performance. You can manually refresh the cache using the "Refresh Plugin List" button.

= What are beta plugins? =

Beta plugins are those with version numbers less than 1.0.0. You can toggle their visibility in the plugin settings.

== Screenshots ==

1. Main Plugin Hub interface showing available plugins
2. Plugin management with filters and bulk actions
3. Settings panel with beta plugin toggle

== Changelog ==

= 1.10.0 =
* New: a "Keep data when the plugin is deleted" setting. Tick it to keep the settings and data when the plugin is deleted; unticked, deleting it removes them as before.
* Requires PHP 8.2.
* Plugin header completed: requirements, licence and links.

= 1.9.0 =
* Fix: updating or rolling back an active plugin from Plugin Hub (admin screen or WP-CLI) left it deactivated, and the post-update health check ran without it. The plugin is now activated again before the health check; a release that cannot be activated is rolled back automatically.
* Fix: WordPress' own background updater could update catalog plugins without Plugin Hub's backup, health check, release delay, maintenance window or pins. Catalog plugins are now updated automatically only by Plugin Hub; plugins switched on for auto-updates on the Plugins screen move to Plugin Hub's auto-update list, and the Plugins screen shows the Plugin Hub setting.
* Updates started from the Plugins screen or Dashboard > Updates are now checksum-verified, backed up first and written to the activity log.
* Every release can be verified, rollbacks included: Plugin Hub reads the `{plugin}.zip.sha256` file published next to each release zip. With "Require checksums" on, rollbacks without one are refused too. The release workflow publishes the file and a signed build provenance attestation.
* Fix: a refused package (checksum mismatch) was reported as "version mismatch"; the real reason is shown now.
* Fix: on PHP 8.4 and newer the activity log CSV export raised a deprecation notice, which broke the download when errors are displayed.
* GitHub API answers are revalidated with their ETag, so repeated checks of unchanged releases do not count against the rate limit.
* Site Health: new checks for the update schedule, the backup folder, loopback requests (needed for automatic rollback) and the GitHub connection, token and rate limit.
* Release notes are rendered from Markdown (headings, lists, code, links) in the update and details dialogs.
* MU plugins that are not installed show their name and version; a readable name is used when the catalog README cannot be loaded.
* The Remove button and connection state appear right after saving a GitHub token, without a reload.
* On a network, site administrators no longer see install, update, delete, pin or rollback actions they are not allowed to use.
* Compatibility check: when the catalog says a release needs a newer WordPress or PHP than the site runs, it is not offered and cannot be installed, with the reason shown in the list, WP-CLI and the REST API.
* Withdrawn releases and abandoned plugins: the catalog can withdraw ("yank") releases and mark plugins as no longer maintained, with a replacement. Plugin Hub flags them in the list, in Site Health and in the update report, refuses to install or roll back to withdrawn releases, and marks them in the Versions list.
* Compare files: before updating, see which files a release adds, changes or removes compared with the installed plugin (from the zip's index, nothing is installed or extracted).
* Optional build attestation check (off by default): require that every package carries a valid GitHub Actions build provenance attestation from the plugin's own repository. The Sigstore signature, certificate and transparency-log timestamp are verified.
* REST API (`/wp-json/plugin-hub/v1`) to list, install, update, roll back, (de)activate and pin catalog plugins and to compare files, for remote dashboards and scripts. On WordPress 6.9 and newer the same operations are registered as abilities for AI agents and MCP clients.
* Bulk installs and updates finish in the background when the browser tab is closed before they are done.
* WP-CLI: `wp plugin-hub update` names the real reason a blocked update is held back.
* Fewer options are loaded on every page view: only the update count is autoloaded, the rest is read where it is needed.
* WP-CLI: `wp plugin-hub run-schedule` says why it skipped (ran in the last 20 hours or outside the maintenance window) and accepts `--force`.
* The dashboard widget no longer has an "Open Plugin Hub" button.
* Requires WordPress 6.5 and PHP 8.2 (PHP 8.0 and 8.1 no longer receive security fixes); tested up to WordPress 7.2.
* Catalog plugins can publish their own `requires`, `tested` and `requires_php` values; the update screen no longer reports a stale "tested up to" for them.
* Faster plugin list: installed plugins are looked up through an index and their versions come from the already loaded plugin headers instead of re-reading each file.
* Faster backup pruning and deletion: the backup folder is scanned once instead of once per deleted backup.
* The backup folder's .htaccess now denies access on both Apache 2.2 and 2.4.
* The upgrade marker is autoloaded, saving a database query on every page view.
* Saving the auto-update setting validates the plugin name and copes with a damaged option.
* Development: updated PHPStan, PHPUnit, jsdom and other tools; added Playwright end-to-end tests (single site and multisite, PHP 8.2 and 8.6) with accessibility checks, and Infection mutation testing. The API class is split into focused traits in includes/api/; its public methods are unchanged.
* Uninstall removes every Plugin Hub transient, including the checksum, ETag, attestation and comparison caches.

= 1.8.0 =
* Plugin lists are now real WordPress list tables: select-all checkboxes, bulk actions, sortable columns, views, search and pagination for plugins, MU plugins, backups and the activity log.
* Update notices: the Plugin Hub menu shows a badge with the number of pending updates and a dashboard widget summarises updates and recent activity.
* Automatic rollback: after an update the site is checked and the previous version is restored if it fails.
* Backups of a plugin are stored before each update, with retention by count and age and a disk-usage summary; restore from the Backups tab.
* Changelog preview before updating, version pinning (hold, N.x, N.M.x), dependency warnings and optional SHA-256 package verification.
* Maintenance window and release-age delay for automatic updates.
* Notifications by e-mail recipients and Slack, Discord or generic webhooks, optionally only on failures.
* Export and import the configuration (plugins, auto-update, pins, settings).
* Activity log filters, CSV export, selective delete and retention settings.
* Multisite: manage Plugin Hub in Network Admin with network activation.
* WP-CLI: `wp plugin-hub` commands for list, install, update, rollback, backups, pins, MU plugins, export/import and settings.

= 1.7.0 =
* Add a Rollback button for MU plugins. The previous version of an updated file is kept in the uploads folder instead of next to the plugin.
* Switch auto-update off for an MU plugin after a rollback.
* Show the version and WordPress/PHP requirements of available MU plugins.
* Warn before installing MU plugins that they load on every request.
* Add CI that runs PHPUnit and PHPStan, and many more tests for the catalog, install, update, rollback and cron flows.

= 1.6.1 =
* Show a description for every MU plugin in the available list.
* Filter available MU plugins by category and search text.
* Remove the .bak backup after a verified MU plugin update.
* Add more tests.

= 1.6.0 =
* Add an MU plugins tab to install and update Open WP Club must-use plugins from the mu-plugin repository.
* Detect installed MU plugins by file name, compare Version headers and replace only the changed file with a backup and syntax check.
* Install the shared 000-helpers.php automatically when an MU plugin needs it.
* Add optional automatic updates for MU plugins to the daily update report.
* Fix the admin layout: sidebar card spacing, the beta toggle and table overflow.
* Complete Bulgarian translations.

= 1.5.1 =
* Back off for five minutes when the catalog is unavailable, preserving the last known catalog.
* Let explicit Refresh retry immediately and clear failure backoff after recovery.
* Remove current catalog and retry transients during uninstall.

= 1.5.0 =
* Add up to three Partner/Champion supporter credits from the existing first-party catalog.
* Enforce package placement rights and prioritize Champion recognition.
* Embed logos locally without advertiser requests or impression tracking.
* Allow users to persistently hide thanks, or disable them site-wide with PLUGIN_HUB_HIDE_SUPPORTERS.


= 1.5.1 =
* Switched the catalog source from plugins.csv to catalog.json
* Catalog entries are now filtered to type "plugin", so apps and websites in the catalog can no longer appear as installable plugins

= 1.4.0 =
* Tested with WordPress 7.1 and updated custom admin list-table markup
* Fixed manual updates, automatic updates, and rollbacks to use the WordPress upgrader correctly
* Added exact post-update version verification and stable GitHub archive directory handling
* Validated catalog entries, repository URLs, requested releases, and download hosts
* Added last-known-good catalog fallback and release URL caching
* Added direct versioned release downloads before the GitHub REST API fallback
* Prevented stored GitHub tokens from being exposed in page markup
* Hardened release rendering and improved changelog modal accessibility
* Synchronized plugin metadata and improved uninstall cleanup

= 1.3.0 =
* Added GitHub token and API rate-limit support
* Added changelog and release history views
* Added rollback, per-plugin automatic updates, e-mail reports, and activity logging

= 1.1.0 =
* Added PHP 8.0 namespaces for modern code organization
* Improved security with proper escaping and sanitization
* Added comprehensive PHPDoc documentation
* Updated to WordPress Coding Standards
* Added uninstall.php for proper cleanup
* Improved internationalization support
* Better error handling and logging
* Updated minimum requirements (PHP 8.0, WordPress 6.0)
* Enhanced translatability with proper text domain usage
* Security improvements in AJAX handlers

= 1.0.2 =
* Bug fixes and improvements
* Better error handling

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 1.9.0 =
Requires PHP 8.2 or higher and WordPress 6.5 or higher. WordPress' background updater no longer updates Open WP Club plugins on its own; Plugin Hub does, with backups and checks. Adds per-release checksums, compatibility checks, withdrawn-release warnings, file comparison, a REST API and abilities, and Site Health checks.

= 1.8.0 =
Adds backups, automatic rollback, pinning, scheduling, notifications, WP-CLI and native list tables. The update check now runs hourly inside your maintenance window.

= 1.4.0 =
Recommended compatibility and reliability update for WordPress 7.1.

= 1.1.0 =
This version requires PHP 8.0 or higher and WordPress 6.0 or higher. Please ensure your server meets these requirements before upgrading.

== Development ==

Development happens on GitHub. Contributions and bug reports are welcome!

Repository: https://github.com/Open-WP-Club/plugin-hub

== Privacy Policy ==

Plugin Hub contacts GitHub for the published Open WP Club catalog and plugin management. The catalog includes Partner/Champion supporter credits with bounded embedded PNG logos. Displaying credits does not contact advertisers, track impressions or send referral identifiers. Hide/show is stored locally as a user preference. Plugin management records local user IDs in its local activity log. No advertising telemetry is sent to Open WP Club or advertisers.

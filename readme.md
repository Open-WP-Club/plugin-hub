# Plugin Hub

Plugin Hub installs, updates, and manages WordPress plugins published by Open WP Club and distributed through GitHub.

## Features

- Browse the curated Open WP Club plugin catalog
- Install, update, activate, and deactivate plugins directly from the WordPress admin
- Bulk actions for managing multiple plugins at once
- Cache plugin information for improved performance
- Display beta plugins (optional)
- Refresh plugin list manually
- Roll back to a previous published release
- Opt selected plugins into daily automatic updates
- Install and update Open WP Club must-use (MU) plugins from the mu-plugin repository, with descriptions, category filters, rollback and optional automatic updates
- Review an activity log of plugin-management actions
- Native WordPress list tables with select-all checkboxes, bulk actions, sorting, search and pagination
- Pending-update badge in the menu and a dashboard widget
- Backups before updates, automatic rollback after a failed site health check, and restore from the Backups tab
- Pin a plugin to its current version, `N.x` or `N.M.x`; see dependency warnings before deactivating or deleting
- Changelog preview (rendered from the release notes' Markdown) before every update; SHA-256 verification of every release, rollbacks included (`sha256` in the catalog or a `{plugin}.zip.sha256` release asset)
- Maintenance window and release-age delay for automatic updates
- E-mail and Slack/Discord/generic webhook reports, optionally only on failures
- Export and import configuration; multisite Network Admin page with network activation
- Activity log filters, CSV export and retention settings
- WP-CLI: `wp plugin-hub list|install|update|rollback|backups|pin|mu|export|import|settings|run-schedule`
- Use an optional GitHub token for higher API rate limits; unchanged GitHub answers are revalidated with ETags and do not count against the limit
- Updates of catalog plugins started elsewhere in WordPress (Plugins screen, Dashboard > Updates) are verified, backed up and logged; WordPress' background updater leaves them to Plugin Hub
- Site Health checks for the update schedule, backups, loopback requests, the GitHub connection and catalog warnings
- Compatibility check against the catalog's `requires` / `requires_php`: incompatible releases are not offered and cannot be installed
- Withdrawn releases (`yanked`) and abandoned plugins (`abandoned`, `replaced_by`) are flagged in the list, Site Health and the update report; withdrawn releases cannot be installed or rolled back to
- Compare files: see what a release adds, changes or removes before updating
- Optional (off by default) verification of the GitHub Actions build provenance attestation of every package (Sigstore signature, Fulcio certificate, Rekor timestamp)
- REST API under `/wp-json/plugin-hub/v1` and, on WordPress 6.9+, abilities (`plugin-hub/list-plugins`, `get-plugin`, `compare-release`, `install-plugin`, `update-plugin`, `rollback-plugin`) for remote dashboards and AI agents
- Bulk installs and updates keep running in the background if the tab is closed
- Resolve standard versioned release ZIPs directly, without spending GitHub REST API quota

## Catalog fields

Besides `repo_name`, `version`, `repo_url` and `sha256`, a catalog product can set:

| Field | Meaning |
|---|---|
| `requires`, `requires_php`, `tested` | WordPress and PHP requirements of the current release |
| `yanked` | Withdrawn releases: `["1.2.0"]` or `{"1.2.0": "Why it was withdrawn"}` |
| `abandoned` | `true`, or a short note, when the plugin is no longer maintained |
| `replaced_by` | Repository name of the plugin that replaces it |

## REST API

All routes need an authenticated user (cookie + `X-WP-Nonce`, or an application password).

| Method | Route | Capability |
|---|---|---|
| GET | `/plugin-hub/v1/plugins`, `/plugin-hub/v1/plugins/{repo}` | `update_plugins` |
| GET | `/plugin-hub/v1/plugins/{repo}/diff?version=` | `update_plugins` |
| POST | `/plugin-hub/v1/plugins/{repo}/install` | `install_plugins` |
| POST | `/plugin-hub/v1/plugins/{repo}/update`, `/rollback` (`version`), `/pin` (`pin`) | `update_plugins` |
| POST | `/plugin-hub/v1/plugins/{repo}/activate`, `/deactivate` (`network`, `force`) | `activate_plugins` (`manage_network_plugins` with `network`) |

Every operation goes through the same checks as the admin screen (checksums, backups, health check, pins, compatibility) and is written to the activity log.

## Installation

1. Download the plugin zip file or clone the repository into your WordPress plugins directory.
2. Activate the plugin through the WordPress admin interface.

## Usage

1. Navigate to the "Plugin Hub" page in your WordPress admin menu.
2. You'll see a list of available plugins from the Open-WP-Club organization.
3. Use the action buttons next to each plugin to install, update, activate, or deactivate as needed.
4. You can also perform bulk actions by selecting multiple plugins and choosing an action from the dropdown menu.
5. To refresh the plugin list, click the "Refresh Plugin List" button at the top of the page.

## Configuration

- To show or hide beta plugins, use the checkbox in the sidebar of the Plugin Hub page.
- The plugin list is cached for 24 hours and falls back to the last validated catalog if GitHub is temporarily unavailable.
- For production, the GitHub token can be managed outside the database by defining `PLUGIN_HUB_GITHUB_TOKEN` in `wp-config.php`. The constant takes precedence over the admin setting.
- Daily update reports are only sent when the set of updated or available plugins changes.
- Requires WordPress 6.5 or later (tested through 7.2) and PHP 8.2 or later.

<!-- OPENWPCLUB_SPONSORS_START -->
## Open-source supporters

These companies help keep Open WP Club plugins free and maintained.

<a href="https://openwpclub.com/sponsors/"><picture><source media="(prefers-color-scheme: dark)" srcset="https://openwpclub.com/sponsorship/supporters-dark.png"><img src="https://openwpclub.com/sponsorship/supporters.png" alt="Open WP Club supporters" width="960"></picture></a>

## Sponsored placements

Clearly labelled promotional campaigns, separate from our supporters.

<a href="https://openwpclub.com/advertise/"><picture><source media="(prefers-color-scheme: dark)" srcset="https://openwpclub.com/sponsorship/repos/plugin-hub/campaigns-dark.png"><img src="https://openwpclub.com/sponsorship/repos/plugin-hub/campaigns.png" alt="Open WP Club sponsored placements" width="960"></picture></a>

[Support our work](https://openwpclub.com/sponsors/) · [Discuss a campaign](https://openwpclub.com/advertise/)
<!-- OPENWPCLUB_SPONSORS_END -->

## Development

To contribute to this plugin or modify it for your needs:

1. Fork the repository.
2. Create a new branch for your feature or bug fix.
3. Make your changes and test thoroughly.
4. Create a pull request with a clear description of your changes.

Tests:

```bash
composer install && npm install
composer test            # PHPUnit
composer phpstan         # static analysis
npm test                 # JavaScript unit tests
npm run test:e2e:install # once: Chromium for Playwright
npm run test:e2e         # end-to-end tests against a local wp-env WordPress (needs Docker)
npm run test:e2e:multisite # the same on a multisite network
composer mutation        # mutation testing with Infection (needs Docker)
```

See [CONTRIBUTING.md](CONTRIBUTING.md#automated-tests) for details.

## License

This project is licensed under the GPL2 License.

## Support

For support or feature requests, please open an issue on the GitHub repository.

### Supporter recognition and privacy

Plugin Hub receives up to three Partner/Champion open-source supporter credits inside its existing
Open WP Club catalog request to GitHub. The authoritative registry is maintained
at https://openwpclub.com/sponsorship.json. Credits are cached locally and refresh
with the catalog (normally daily). Embedded PNG logos do not contact advertisers
or external image servers, and there are no impression counters, tracking pixels,
referral parameters or additional sponsorship HTTP requests from WordPress.

Thanks appear only on the Plugin Hub page. Use **Hide supporter thanks** to save
your preference across updates, or define `PLUGIN_HUB_HIDE_SUPPORTERS` as `true`
in `wp-config.php` to hide them for the entire site. Scheduled campaigns are not
shown in the WordPress admin; they have separate positions in READMEs and on the
website. Sponsor data never controls installation, updates or access to features.

### Catalog outage handling

When GitHub is unavailable or the catalog is invalid, Plugin Hub uses the last
validated catalog and pauses automatic retries for five minutes. Use **Refresh
Open WP Club catalog** to retry immediately. Uninstall removes both the current
catalog cache and the short retry backoff.

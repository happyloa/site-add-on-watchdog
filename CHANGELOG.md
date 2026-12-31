# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.11.0] - 2026-12-31

### Added

- Report plugins that WordPress.org has closed, with the date and the reason. These plugins get no more updates, but scans treated the answer as a temporary error and never mentioned them.
- Rate each risk as a security risk, needs attention, or update available, and list the most urgent plugins first.
- Update a plugin from its row in the risk table, and open its changelog, closure notice, or WPScan entry.
- Show a count of plugins with a security risk in the admin menu.
- Show the plugins found by each earlier scan in the History tab.
- List vulnerability titles, CVE numbers, and fixed versions in Discord messages, plain-text reports, and CSV downloads.
- Confirm when a plugin is ignored or watched again, and show plugin names in the ignore list.

### Changed

- Look for security fixes in the changelog of every release newer than the installed one. Only the latest release was checked, so a fix in a release the site had skipped was missed. The check also recognizes "vulnerabilities", XSS, CSRF, SQL injection, and CVE numbers, and no longer reacts to phrases such as "security plugins".
- Send Microsoft Teams alerts as Adaptive Cards. Teams workflows do not show the buttons of the older format, and Microsoft turned off Office 365 connector URLs in May 2026.
- Cache only the version and changelog of each plugin instead of its complete directory entry.

### Fixed

- Stop comparing plugins that are updated from another source, as set in their `Update URI` header, with an unrelated WordPress.org plugin of the same name.
- Remove a plugin from the risk table as soon as it is updated or deleted. It used to stay listed until the next scan.
- Show a message when WPScan rejects the API key, and pause the lookups until the key is changed. The error was hidden.
- Cache the WPScan answer that a plugin is unknown. Repeating those lookups on every scan used up the daily request limit.
- Report a failed scan as an error in WP-CLI (exit code 1) and the REST cron endpoint (HTTP 500). Both reported success.
- Say so when notifications could not be sent or no channel is ready. The dashboard always reported success, and a channel enabled later did not receive the existing report.
- Escape `<`, `>`, and `&` in Slack messages, which hid parts of vulnerability titles, and stay within Slack's length limit.
- Add the missing "CVE-" prefix to CVE numbers from WPScan.
- Prevent spreadsheet programs from running cells in CSV downloads as formulas.
- Align the button icons and remove a stray scroll bar next to the tabs.
- Expose the sort direction of the risk table to screen readers.

## [1.10.3] - 2026-12-22

### Fixed

- Send each queued notification once when several processes handle the queue at the same time, such as WP-Cron and a REST cron job. Each process used to send every waiting notification.
- Keep notifications and retries that are added to the queue while another process is sending. They were overwritten when that process finished.
- Stop data saved before the plugin was renamed from coming back after it is cleared. A pending notification from that time was sent again on every queue run, and the old ignore list returned after the last plugin was removed from it.

## [1.10.2] - 2026-12-22

### Changed

- Run the test suite on PHP 8.6.

### Fixed

- Run daily and weekly scans when they are due. Each page load moved a due scan to the next day or week before WP-Cron could start it, so scheduled scans never ran on sites with regular traffic. Testing mode, manual, REST, and WP-CLI scans were not affected.
- Apply small changes to the scan time. Moving a daily scan by up to 72 minutes, or a weekly scan by up to about eight hours, kept the old time.

## [1.10.1] - 2026-12-14

### Changed

- Run packaged scan and email delivery tests on WordPress 7.2.

### Fixed

- Keep previous WPScan findings for the same installed version during outages and rate limits. Directory update notices still refresh.
- Retry malformed WPScan responses on the next scan instead of caching them as empty results for 12 hours.

## [1.10.0] - 2026-11-13

### Added

- Split the dashboard into Risks, History, Settings, and Delivery tabs. The overview now shows when the last scan ran and when the next one is due.
- Check plugins that have no WordPress.org directory entry against WPScan when an API key is configured. The "not in the directory" answer is cached for six hours.
- Delete the plugin's settings, saved risks, ignore list, scan history, notification queue, and scheduled events when the plugin is deleted from the Plugins screen.
- Add copy buttons for the server cron endpoint, secret, and command.

### Changed

- Take the dashboard accent color from the WordPress admin, so it matches the admin color scheme on WordPress 6 and 7.
- Declare `Tested up to` only in `readme.txt`, as the current Plugin Check requires.
- Verify the packaged plugin against WordPress 7.1.4.
- Hide a notification channel's fields while the channel is switched off. Saved values are kept.
- Show the site-wide WP-Cron notice only after the scheduled scan is overdue. Sites that disable WP-Cron and run it from a system cron no longer see a permanent error.
- Remove the "Retry notifications" button that appeared when WP-Cron was disabled. It did the same thing as "Send notifications now".

### Fixed

- Turn email alerts on by default, as the readme has always described. A new install saved the setting as off. Sites that never saved the Watchdog settings will start emailing risk alerts to their administrators after this update; sites that saved the settings keep their choice.
- Stop writing the cron status option and running two option deletes on every page load. A front-end request now makes one plugin query instead of five.
- Stop looking up administrator accounts before `plugins_loaded` on a new install, which logged a WordPress notice in debug mode.
- Leave the recipient field empty when the site owner empties it. It was refilled with the administrator addresses, at the cost of a user query on every request. Administrators are still included when an alert is sent.
- Remove a plugin from the risk table as soon as it is ignored. It used to stay listed until the next scan.
- Show every column of the risk table on narrow screens. Only the plugin name was visible.
- Send the report again when a REST cron scan is requested with `force`, even if nothing changed. The parameter was previously ignored for scans.
- Stop repeating an earlier notice after a later action or a page reload.
- Keep the "Download payload" button usable after the first download.
- Stop recording a diagnostic failure on every scan for plugins that have no WordPress.org directory entry.

## [1.9.0] - 2026-10-28

### Added

- Add a schema version, event type, and event ID to custom webhook metadata. Retries retain the same event ID.
- Document the custom webhook payload and HMAC verification.

### Fixed

- Identify channel test messages without claiming a scan was performed.
- Avoid showing a successful manual scan notice when a scan fails.
- Describe WP-Cron availability without claiming scheduled tasks are running.
- Treat JSON encoding failures as delivery failures instead of sending an empty webhook body.

## [1.8.4] - 2026-10-09

### Fixed

- Show WordPress mail and SMTP errors in Delivery health, with sensitive URL paths and common credential fields redacted.
- Catch exceptions from mail plugins so a failed email does not stop other notification channels or queue retries.
- Remove the temporary mail error listener after every attempt and record each failed email test once.
- Explain that a successful email test confirms acceptance for sending, while inbox delivery depends on the site's mail setup.

### Changed

- Verify the packaged plugin against WordPress 7.1.3 and document email troubleshooting.
- Update PHP CodeSniffer to address CVE-2026-67434 in the development tools.

## [1.8.3] - 2026-09-28

### Changed

- Confirm compatibility against WordPress 7.1.2 while retaining the WordPress.org `Tested up to: 7.1` convention for patch releases.
- Update the release ZIP, CI artifact, and WordPress smoke check to version 1.8.3.
- Align the public readme with the scanner, cache, WPScan, default email alerts, admin menu, and WP-CLI behavior.

### Fixed

- Keep a plugin's previous risk when its WordPress.org lookup or another plugin-specific scan step fails temporarily, while continuing to scan the remaining plugins.
- Retry failed WordPress.org lookups on the next scan instead of caching transient errors as missing plugins for six hours.
- Add regression coverage for risk preservation and lookup retry.

## [1.8.2] - 2026-09-11

### Changed

- Update WordPress compatibility to 7.1.
- Verify the packaged plugin with an activation and notification-free scan on WordPress 7.1 in CI.

### Fixed

- Match exact released versions in changelog headings instead of similarly numbered versions or prereleases.
- Recognize heading levels 2 through 6 and inline heading markup without including unrelated entries.
- Skip versioned changelogs that have no matching release instead of reporting an unrelated security fix.
- Add eight regression cases for changelog version matching.

## [1.8.1] - 2026-08-02

### Changed

- Filter WPScan vulnerability records against each installed plugin version and isolate caches by version.
- Require a genuine `POST` for the external Cron REST endpoint, reject method overrides, and accept the generated secret through the `X-Watchdog-Cron-Key` header or a Bearer token.
- Keep legacy query-key authentication available for existing `POST` jobs while no longer placing secrets in newly generated endpoint URLs.
- Clarify the WordPress.org plugin-slug lookups that are required for public version and changelog comparisons.

### Fixed

- Stop reporting WPScan vulnerabilities whose `fixed_in` version is already installed.
- Honor the WPScan rate-limit and temporary-server-error cooldown before sending additional API requests.
- Replace the non-working external Cron example with an authenticated request.
- Remove the hard-coded TLS verification override from the local Cron fallback.
- Add regression coverage for vulnerability filtering, API cooldowns, and Cron authentication.
- Refresh development-only PHPUnit and WordPress Coding Standards dependencies to patched releases.

## [1.8.0] - 2026-07-18

### Changed

- Refresh plugin metadata and compatibility declarations for WordPress 7.0.
- Move service construction and lifecycle hooks into a dedicated bootstrap.
- Separate platform message formatting from notification transport and retry handling.
- Schedule the first scan in the background instead of making activation depend on remote services.
- Align Slack, Discord, and Microsoft Teams webhook payloads with their current platform limits and formats.
- Use WordPress safe HTTP requests for outgoing webhooks.
- Cache WordPress.org plugin information and isolate failures to the affected plugin during scans.
- Refresh the admin dashboard with overview cards, sticky section navigation, responsive settings, and guarded form submissions.
- Extract risk sorting into a focused, independently tested service.

### Added

- Add a new Watchdog icon and responsive WordPress.org banner set with reproducible asset tooling.
- Add a distribution ignore manifest so development files and directory artwork stay out of installable packages.
- Add a reproducible Windows release builder with WordPress-compatible ZIP paths and a Traditional Chinese TortoiseSVN release guide.
- Regenerate the translation template for every 1.8.0 admin and notification string.

### Fixed

- Contain bootstrap failures so an incomplete or corrupted installation cannot take down the rest of the site.
- Validate every enabled notification channel and disable invalid settings instead of failing silently.
- Add save-and-test actions for Email, Discord, Slack, Teams, and custom webhooks.
- Redact webhook secrets from delivery errors and logs.
- Preserve the previous saved report when a scan provider fails instead of replacing data or aborting the request.
- Register recurring schedules on `init` to avoid early translation loading notices on WordPress 6.7 and newer.
- Preserve the external Cron secret across requests and upgrades so configured scheduler URLs remain valid.
- Run continuous integration across PHP 8.1 through PHP 8.5.
- Replace direct debug logging with a structured `site_add_on_watchdog_diagnostic` action for safe extensibility.
- Use WordPress URL and text sanitization helpers consistently.
- Add the official WordPress Plugin Check to continuous integration.

## [1.7.5.1] - 2026-01-10

### Added

- Proper PHPDoc type hints to the Risk model for better IDE support.
- CHANGELOG.md for easier version history tracking on GitHub.
- Translation template file (`languages/site-add-on-watchdog.pot`) for translators.

### Fixed

- Mixed-language string in admin template for consistent internationalization.
- Sync Version constant with plugin metadata.

## [1.7.5] - 2025-12-XX

### Removed

- Custom "View details" plugin row link to avoid duplicating WordPress output.

## [1.7.4] - 2025-12-XX

### Fixed

- Admin risk table rendering by loading the correct Risk model in the template.

## [1.7.3] - 2025-12-XX

### Fixed

- Normalize risk vulnerability payloads to avoid fatal errors on new installs.

## [1.7.2] - 2025-12-XX

### Changed

- Removed outdated roadmap reference in the readme.
- Clarified FAQ guidance for resending failed notifications.
- Added the GitHub repository link to the readme.

## [1.7.1] - 2025-12-XX

### Added

- Settings and View details links in the plugin row.
- Open the author link in a new tab from the plugins list.

## [1.7.0] - 2025-12-XX

### Security

- Sanitize admin request parameters for sorting, notices, and downloads.

## [1.6.3] - 2025-11-XX

### Changed

- Bump plugin metadata and Version constant.

## [1.6.2] - 2025-11-XX

### Changed

- Bump plugin metadata and Version constant.

## [1.6.1] - 2025-11-XX

### Fixed

- Add missing translator comments for placeholder strings to satisfy plugin check.

## [1.6.0] - 2025-11-XX

### Changed

- Align enqueued asset cache-busting with the 1.6.0 release.
- Verify version references across the codebase for consistency.

## [1.5.3] - 2025-11-XX

### Fixed

- Address plugin check notices by tightening request handling and translator comments.

## [1.5.2] - 2025-11-XX

### Fixed

- Addressed plugin check findings by hardening sanitization, hook usage, and output handling.
- Refined admin notice and history messaging for better WordPress compliance.

## [1.5.1] - 2025-11-XX

### Fixed

- Addressed plugin check findings by improving nonce validation, sanitization, and escaping.
- Replaced discouraged filesystem and tag-stripping calls for compliance.

## [1.5.0] - 2025-10-XX

### Changed

- Rename the main plugin file and asset handles to match the plugin slug and unique prefix.
- Prefix options, transients, hooks, and cron events with `siteadwa_` while migrating existing saved data.
- Move admin inline styles into the enqueued stylesheet and prevent direct template access.

## [1.4.0] - 2025-10-XX

### Fixed

- Improve the scan history card layout so risk pills stay aligned with their titles.
- Send Discord notifications as plain text only to avoid duplicated content blocks.

## [1.3.1] - 2025-10-XX

### Fixed

- Fix notification queue dispatch callbacks to avoid activation/runtime fatals.
- Provide safer defaults for settings persistence when WordPress APIs are unavailable in CLI/CI.
- Harden translation calls in the history template for non-WordPress contexts.

## [1.3.0] - 2025-09-XX

### Changed

- Bump release metadata, stable tag, and asset cache busting.

## [1.2.0] - 2025-09-XX

### Changed

- Update plugin metadata, documentation, and enqueued asset versions.

## [1.0.0] - 2025-09-XX

### Added

- First stable release with production-ready monitoring, notification, and history features.

## [0.5.0] - 2025-08-XX

### Added

- Store every scan in a downloadable history with timestamps and JSON/CSV exports.
- Admin dashboard history panel showing the latest results with retention controls.
- Allow administrators to configure how many historical scans are retained (defaults to 30).

## [0.4.0] - 2025-08-XX

### Added

- Twenty-minute testing frequency to the scan scheduler for staging and QA environments.

## [0.3.0] - 2025-07-XX

### Added

- Schedule frequency options for daily, weekly, or manual-only scans.
- Improved webhook delivery with signature headers and better error handling.
- Refreshed the admin results table with sortable columns and clearer status badges.

## [0.2.0] - 2025-07-XX

### Added

- Prefill email notification recipients with site administrators.
- Refreshed email layout with HTML formatting including version details.

## [0.1.0] - 2025-06-XX

### Added

- Initial release.

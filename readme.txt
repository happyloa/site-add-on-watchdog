=== Site Add-on Watchdog ===
Contributors: aaronhsieh
Tags: security, plugins, monitoring, notifications
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.11.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Monitor installed plugins for security notices, outdated releases, and optional version-aware WPScan disclosures.

== Description ==

Site Add-on Watchdog keeps an eye on your site's plugins and warns you when:

* A newer release is available for an installed plugin, with an additional warning when it is two or more minor releases behind.
* The official changelog of a release you have not installed mentions security or vulnerability fixes.
* WordPress.org has closed an installed plugin, so it no longer gets updates.
* (Optional) WPScan reports vulnerabilities affecting the installed version when you provide your own API key. This also covers plugins that are not listed on WordPress.org.

The plugin runs on a schedule you control—choose daily, weekly, a twenty-minute testing cadence, or rely on manual scans—and stores results locally. To compare public versions and changelogs, Watchdog looks up plugin slugs individually on WordPress.org and caches each answer for six hours, including the answer that a plugin is not in the directory. A lookup that fails is retried on the next scan. Plugins whose `Update URI` header names another update source are not looked up on WordPress.org. WPScan lookups are optional. Email risk alerts to site administrators are enabled by default; webhook channels require setup and activation.

=== Privacy first ===

* Risk processing and storage stay on your site; Watchdog does not send telemetry, site content, or user data.
* WordPress.org receives a request for each installed plugin slug when its cached directory data expires so Watchdog can retrieve public version and changelog data.
* WPScan receives one plugin-slug lookup at a time only when you add your personal API token.
* Email risk alerts to site administrators are enabled by default and can be disabled in settings. Webhook channels send detected plugin risks only after you configure and enable them.

=== External services ===

Watchdog uses the following external services under the stated conditions:

* **WordPress.org Plugin API (required for directory comparisons):** When cached data is unavailable, Watchdog sends each installed plugin slug separately to retrieve its public version and changelog. No site content or user data is included. See the [WordPress.org service](https://api.wordpress.org/) and [privacy policy](https://wordpress.org/about/privacy/).
* **WPScan API (optional):** When you save a WPScan API token, Watchdog sends that token as authorization and submits one plugin slug at a time to retrieve vulnerability records. See [WPScan](https://wpscan.com/), its [terms](https://wpscan.com/terms/), and the applicable [Automattic privacy policy](https://automattic.com/privacy/).
* **Notification destinations:** Email alerts to site administrators are enabled by default and can be disabled. Discord, Slack, Microsoft Teams, and custom webhooks are optional and send only when configured and enabled. Alerts can include plugin names, installed and available versions, risk or vulnerability details, and links back to your WordPress administration area. Those transmissions are governed by your mail provider or destination service; review the applicable policies for [Discord](https://discord.com/terms) ([privacy](https://discord.com/privacy)), [Slack](https://slack.com/terms-of-service) ([privacy](https://slack.com/trust/privacy/privacy-policy)), or [Microsoft](https://www.microsoft.com/servicesagreement) ([privacy](https://privacy.microsoft.com/privacystatement)).

=== Admin tools ===

* Tabbed dashboard with a searchable risk table, scan history, delivery status, and manual actions. The most urgent plugins come first and can be updated from the table.
* Menu badge with the number of plugins that have a security risk.
* Ignore list to suppress noisy plugins.
* Validated notification settings with a save-and-test action for every channel.

=== Notifications ===

* Email: send to one or more recipients separated by commas, semicolons, or spaces; site administrators are always included.
* Discord: post to a channel via webhook.
* Slack: connect via an incoming webhook to post alerts into any workspace channel.
* Microsoft Teams: send notices through the webhook of a Teams workflow.
* Generic webhook: post JSON payload to any endpoint you control, with optional HMAC signatures. Failed deliveries are logged and highlighted on the Watchdog admin screen so you can reconfigure or resend manually.

=== Custom webhook payload ===

The JSON body contains `message`, `risks`, `links`, and `meta`. Existing fields are retained. The `meta.schema_version` integer is 1; `meta.event` is `test` for a channel test and `risk_report` for a report, including reports with zero risks. `meta.event_id` is a UUID generated for each payload and retained when that payload is retried or manually requeued. `meta.generated` is the creation time in Unix seconds; `meta.version` is the plugin version. Receivers may use the event ID to identify duplicate deliveries.

When a secret is configured, `X-Watchdog-Signature` contains `sha256=` followed by the hex HMAC-SHA256 of the exact request body. Verify it with a constant-time comparison before processing. The signature does not itself prevent replay; receivers should check the timestamp and event ID according to their own retry policy. A successful HTTP response confirms acceptance by the endpoint, not downstream processing.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install via the admin dashboard.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Open the top-level **Watchdog** menu in the WordPress sidebar to review the risk table and adjust notifications.
4. (Optional) Add your WPScan API key in the settings to fetch vulnerability intelligence.

== FAQ ==

= Does this plugin share my list of installed plugins? =

Risk processing and storage happen locally, but version comparison requires Watchdog to query WordPress.org for each installed plugin slug when its cache expires. If you add a WPScan API token, plugin slugs are also queried against WPScan. Watchdog does not send site content, user data, or telemetry to those lookup services. Email risk alerts to site administrators are enabled by default; you can disable them in settings. Webhook channels send detected risks only when you configure and enable them.

= How do I get a WPScan API key? =

Register for a free account at [wpscan.com](https://wpscan.com/) and copy the API token from your profile. Paste the token into the Watchdog settings page to enable vulnerability lookups.

= How do I configure Slack or Microsoft Teams notifications? =

Slack requires an Incoming Webhook URL that you can generate from your workspace's App Directory. For Microsoft Teams, create a workflow that starts when a webhook request is received. Microsoft turned off the older Office 365 connector URLs in May 2026. Paste the resulting HTTPS URL into Watchdog, enable the channel, then use its save-and-test button to verify delivery.

= Can I trigger scans manually? =

Yes. Use the "Run manual scan" button on the Watchdog admin page.

= How do I resend a failed notification payload? =

Open the Watchdog admin page and select the **Delivery** tab. If a notification fails, the payload is captured there with buttons to re-queue or download it.

= What happens to my data when I delete the plugin? =

Deleting the plugin from the Plugins screen removes its settings, saved risks, ignore list, scan history, notification queue, and scheduled events. Deactivating it only stops the schedule and keeps the data.

= Where can I find the test suite? =

Tests and the `phpunit.xml.dist` configuration are available in the public repository but are excluded from the published plugin package. Clone the repo from GitHub to run the test suite locally with PHPUnit.

== Troubleshooting ==

=== Scheduled scans are not running ===

Watchdog relies on WP-Cron to trigger scheduled scans and notifications. If you have set `DISABLE_WP_CRON` to `true` or your site receives very little traffic (so WP-Cron rarely runs), configure a system cron job to call either `wp-cron.php` or the plugin's REST endpoint. The **Delivery** tab on the Watchdog admin page shows the endpoint and generated secret. Send the secret in an HTTP header so it does not appear in access logs; a typical example looks like this:

`curl -X POST -H "X-Watchdog-Cron-Key: YOUR_GENERATED_SECRET" https://example.com/wp-json/site-add-on-watchdog/v1/cron`

The endpoint answers with HTTP status 500 when a scan could not be completed.

Testing-mode notifications also rely on this trigger, so be sure your cron job is running when validating delivery.

=== Discord works but email does not arrive ===

Email uses WordPress's `wp_mail()` function and your site's mail configuration. Discord and other webhooks use HTTP, so a working webhook does not confirm that the server can send email.

Use "Save and test email", then check the Delivery tab for a mail or SMTP error. Configure your host's mail service or an SMTP/mail plugin if needed. If WordPress accepts the test but no email arrives, check spam and your mail provider's delivery logs, sender verification, and SPF/DKIM settings. Acceptance for sending does not confirm inbox delivery.

== CLI Usage ==

Watchdog bundles a WP-CLI command so you can run scans outside of the WordPress admin. All examples below assume the command is executed from a shell where `wp` (WP-CLI) is available.

`wp watchdog scan [--notify=<bool>]`

* `--notify` (optional): Accepts `true` or `false` (defaults to `true`). When set to `false`, Watchdog will skip any configured email or webhook notifications and only record the scan locally.

Examples:

* Run a scan and send notifications (default): `wp watchdog scan`
* Run a scan silently (skip notifications): `wp watchdog scan --notify=false`

The command exits with code 1 when the scan could not be completed.

`wp watchdog notifications flush` sends the notifications that are waiting in the queue.

For automated checks, boot a WordPress/WP-CLI environment and run `wp watchdog scan --notify=false` to verify scanning without sending notifications. Run `wp watchdog scan` when you want the configured channels to receive new risk alerts.

== Development ==

The development repository is available on GitHub: https://github.com/happyloa/site-add-on-watchdog. Clone it locally to review the source or run the test suite.

== Changelog ==

= 1.11.0 =
* Report plugins that WordPress.org has closed.
* Find security fixes in every release you have not installed, not only the latest one.
* List the most urgent plugins first, update them from the risk table, and show a security count in the menu.
* Show the plugins found by earlier scans, and include vulnerability details in Discord messages and CSV downloads.
* Send Microsoft Teams alerts in the current Adaptive Card format.
* Remove a plugin from the risk table as soon as it is updated or deleted.
* Stop comparing privately updated plugins with unrelated WordPress.org plugins of the same name.
* Show a message when WPScan rejects the API key, and save daily WPScan requests.
* Report failed scans and undelivered notifications instead of claiming success.

= 1.10.3 =
* Send each queued notification once when several processes, such as WP-Cron and a REST cron job, handle the queue at the same time.
* Keep notifications and retries that are added to the queue while another process is sending.
* Stop pending notifications and ignored plugins saved before the plugin was renamed from coming back after they are cleared.

= 1.10.2 =
* Run daily and weekly scans when they are due. On sites with regular traffic, a due scan was moved to the next day or week before WP-Cron could start it.
* Apply small changes to the daily or weekly scan time.

= 1.10.1 =
* Test the packaged plugin on WordPress 7.2.
* Keep existing alerts for the installed version when WPScan is unavailable. Retry invalid responses on the next scan.

= 1.10.0 =
* Split the dashboard into Risks, History, Settings, and Delivery tabs, and show when the last scan ran and when the next one is due.
* Check plugins that are not in the WordPress.org directory against WPScan when an API key is configured.
* Remove the plugin's saved data when the plugin is deleted.
* Turn email alerts on by default, as documented. New installs had them off. Sites that never saved the Watchdog settings will start emailing alerts to administrators.
* Show the WP-Cron notice only when the scheduled scan is overdue.
* Stop writing to the database on every page load.
* Remove an ignored plugin from the risk table at once, and show every table column on narrow screens.
* Honor `force` on REST cron scan requests and stop repeating old notices.

= 1.9.0 =
* Identify test notifications and add event metadata to custom webhooks.
* Correct scan and WP-Cron status messages.
* Document webhook signatures, retry identifiers, and payload fields.
* Treat JSON encoding errors as delivery failures.

= 1.8.4 =
* Show mail and SMTP failure details in Delivery health while redacting sensitive URLs and common credential fields.
* Keep webhook delivery and queue retries running when a mail plugin throws an exception.
* Record each failed email test once and remove its temporary error listener after every attempt.
* Clarify email test results and mail setup requirements.
* Verify compatibility with WordPress 7.1.3.

= 1.8.3 =
* Confirm compatibility with WordPress 7.1.2; WordPress.org displays the latest 7.1 patch release from the `Tested up to: 7.1` declaration.
* Preserve a plugin's previous risk when its WordPress.org lookup fails temporarily, while continuing to scan other plugins.
* Retry failed WordPress.org lookups on the next scan instead of caching a temporary error for six hours.
* Align the readme, release packaging, and CI smoke check with the current behavior and version.

= 1.8.2 =
* Update WordPress compatibility to 7.1.
* Match exact released versions in changelog headings, including formatted headings and heading levels 2 through 6.
* Avoid false security alerts from similarly numbered versions, prereleases, and unrelated changelog entries.
* Add regression coverage for changelog parsing and a packaged WordPress scan smoke test.

= 1.8.1 =
* Filter WPScan disclosures against the installed plugin version so resolved vulnerabilities are not reported as active.
* Pause additional WPScan requests after rate-limit or temporary server responses.
* Require a genuine POST for the external Cron endpoint, reject method overrides, and support secret delivery through an HTTP header while retaining legacy query-key compatibility.
* Correct external Cron and privacy documentation, and harden the local Cron fallback.
* Add regression coverage for version-aware vulnerability filtering, API cooldowns, and Cron authentication.

= 1.8.0 =
* Refresh the admin dashboard with overview cards, section navigation, responsive settings, and clearer delivery controls.
* Isolate plugin bootstrapping, message formatting, risk sorting, and scan orchestration into focused services.
* Validate and test Email, Discord, Slack, Teams, and generic webhook settings before delivery.
* Update notification payloads and limits for current Slack, Discord, and Microsoft Teams webhook behavior.
* Use safe WordPress HTTP requests, redact secrets from errors, and contain bootstrap or provider failures.
* Cache WordPress.org lookups, preserve prior reports on scan failure, and defer the first remote scan after activation.
* Register recurring schedules after WordPress initializes translations to prevent WordPress 6.7+ debug notices.
* Preserve external Cron secrets across requests and upgrades so configured scheduler URLs remain valid.
* Declare compatibility with WordPress 7.0 and require PHP 8.1 or newer.

For earlier releases, see the full [GitHub changelog](https://github.com/happyloa/site-add-on-watchdog/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 1.11.0 =
Reports closed plugins and security fixes that earlier versions missed. You may receive one more alert for plugins that were already reported, because their reports now hold more detail.

= 1.10.3 =
Fixes repeated and lost notifications when several processes handle the queue at the same time. If you update from 1.10.1 or earlier, daily and weekly scans now run on schedule, so administrators may start receiving alert emails; you can switch Email off under Settings.

= 1.10.2 =
Fixes daily and weekly scans that never ran on sites with regular traffic. Administrators may start receiving alert emails after this update; switch Email off under Settings if you do not want them.

= 1.10.1 =
* Keep existing alerts for the installed version when WPScan is unavailable. Retry invalid responses on the next scan.

= 1.10.0 =
Email alerts to administrators are now on by default as documented. If you never saved the Watchdog settings and do not want them, switch Email off under Settings. Also adds a tabbed dashboard and removes a database write from every page load.

= 1.9.0 =
Adds custom webhook event metadata and clarifies test and scan status messages.

= 1.8.4 =
Shows email failure details, keeps other channels running after mail errors, and clarifies how to check email delivery.

= 1.8.3 =
Improves resilience to temporary WordPress.org API failures and confirms compatibility with WordPress 7.1.2.

= 1.8.2 =
Updates WordPress compatibility to 7.1 and prevents false security alerts caused by matching unrelated changelog versions.

= 1.8.1 =
External Cron calls must now use POST. Update existing GET jobs before upgrading; legacy `?key=` authentication remains temporarily available only for POST requests, while new jobs should use the `X-Watchdog-Cron-Key` header.

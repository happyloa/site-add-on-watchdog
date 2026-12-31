<?php

namespace Watchdog;

use Watchdog\Models\Risk;
use Watchdog\Repository\RiskRepository;
use Watchdog\Services\VersionComparator;
use Watchdog\Services\WPScanClient;
use Watchdog\Version;

class Scanner
{
    private const REMOTE_CACHE_HOURS = 6;
    private const NOT_IN_DIRECTORY = 'not_in_directory';
    private const DIRECTORY_API = 'https://api.wordpress.org/plugins/info/1.2/';

    /** Leaves out product names such as "security plugins", which say nothing about a fix. */
    private const SECURITY_PATTERN = '/\bsecurity\b(?!\s+(?:plugin|scanner|software|tool|key|code|question)s?\b)'
        . '|vulnerabilit(?:y|ies)|\bxss\b|cross[- ]site scripting|\bcsrf\b|\bsql injection\b|\bcve-\d{4}-\d+/i';

    public function __construct(
        private readonly RiskRepository $riskRepository,
        private readonly VersionComparator $versionComparator,
        private readonly WPScanClient $wpscanClient
    ) {
    }

    /**
     * @return Risk[]
     */
    public function scan(): array
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins = get_plugins();
        $ignored = $this->riskRepository->ignored();
        $previousRisks = null;
        $previous = function (string $slug, string $version) use (&$previousRisks): ?Risk {
            if ($previousRisks === null) {
                $previousRisks = [];
                foreach ($this->riskRepository->all() as $risk) {
                    $previousRisks[$risk->pluginSlug] = $risk;
                }
            }
            $prior = $previousRisks[$slug] ?? null;
            return $prior && $prior->localVersion === $version ? $prior : null;
        };

        $risks = [];
        foreach ($plugins as $pluginFile => $pluginData) {
            if (! is_string($pluginFile) || ! is_array($pluginData)) {
                continue;
            }

            $slug = self::slugFromFile($pluginFile);
            if (in_array($slug, $ignored, true)) {
                continue;
            }

            try {
                $risk = $this->scanPlugin($slug, $pluginData, $previous);
            } catch (\Throwable $error) {
                $this->recordPluginScanError($slug, $error);
                $risk = $previous($slug, (string) ($pluginData['Version'] ?? ''));
            }

            if ($risk !== null) {
                $risks[] = $risk;
            }
        }

        return $risks;
    }

    /**
     * @return array<string, array<int, string>> Installed versions keyed by plugin slug.
     */
    public function installedVersions(): array
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $versions = [];
        foreach (get_plugins() as $pluginFile => $pluginData) {
            $versions[self::slugFromFile((string) $pluginFile)][] = (string) ($pluginData['Version'] ?? '');
        }

        return $versions;
    }

    /**
     * @param array<string, mixed> $pluginData
     */
    private function scanPlugin(string $slug, array $pluginData, callable $previous): ?Risk
    {
        $remote         = $this->updatesFromDirectory($pluginData) ? $this->fetchRemoteData($slug) : false;
        $reasons        = [];
        $details        = [];
        $localVersion   = isset($pluginData['Version']) ? (string) $pluginData['Version'] : '';
        $remoteVersion  = is_object($remote) && isset($remote->version) ? (string) $remote->version : null;

        $closure = is_object($remote) && isset($remote->closed) && is_array($remote->closed) ? $remote->closed : null;
        if ($closure !== null) {
            $reasons[]         = $this->closureReason($closure);
            $details['closed'] = $closure;
        }

        if (
            $remoteVersion &&
            $localVersion &&
            version_compare($remoteVersion, $localVersion, '>')
        ) {
            $reasons[] = __(
                'An update is available in the plugin directory.',
                'site-add-on-watchdog'
            );
        }

        if (
            $remoteVersion &&
            $localVersion &&
            $this->versionComparator->isTwoMinorVersionsBehind($localVersion, $remoteVersion)
        ) {
            $reasons[] = __(
                'Local version is two or more minor releases behind the directory version.',
                'site-add-on-watchdog'
            );
        }

        $securityRelease = $remote && isset($remote->sections['changelog'])
            ? $this->findSecurityRelease((string) $remote->sections['changelog'], $localVersion, $remoteVersion)
            : null;
        if ($securityRelease !== null) {
            $reasons[] = $securityRelease === ''
                ? __('Changelog mentions security-related updates.', 'site-add-on-watchdog')
                : sprintf(
                    /* translators: %s: plugin version number. */
                    __('Changelog for version %s mentions security-related updates.', 'site-add-on-watchdog'),
                    $securityRelease
                );
            $details['security_release'] = $securityRelease;
        }

        $vulnerabilities = array_values(array_filter(
            $this->wpscanClient->fetchVulnerabilities($slug, $localVersion),
            'is_array'
        ));
        if ($this->wpscanClient->lastLookupFailed()) {
            // Keep only the previous WPScan findings. Directory data is fresh.
            $vulnerabilities = $previous($slug, $localVersion)?->details['vulnerabilities'] ?? [];
        }
        if ($vulnerabilities !== []) {
            $vulnerabilities = array_map(
                fn (array $vulnerability): array => $this->enrichVulnerability($vulnerability),
                $vulnerabilities
            );

            $reasons[] = __(
                'Active vulnerabilities reported by WPScan.',
                'site-add-on-watchdog'
            );
            $details['vulnerabilities'] = $vulnerabilities;
        }

        if ($reasons === []) {
            return null;
        }

        return new Risk(
            $slug,
            isset($pluginData['Name']) ? (string) $pluginData['Name'] : $slug,
            $localVersion,
            $remoteVersion,
            $reasons,
            $details
        );
    }

    private function enrichVulnerability(array $vulnerability): array
    {
        if (! array_key_exists('cvss_score', $vulnerability)) {
            return $vulnerability;
        }

        $score = $vulnerability['cvss_score'];
        $numericScore = null;

        if (is_numeric($score)) {
            $numericScore = (float) $score;
        }

        if ($numericScore === null) {
            return $vulnerability;
        }

        $severity = $this->cvssScoreToSeverity($numericScore);

        if ($severity === null) {
            return $vulnerability;
        }

        $vulnerability['severity']       = $severity['key'];
        $vulnerability['severity_label'] = $severity['label'];

        return $vulnerability;
    }

    private function cvssScoreToSeverity(float $score): ?array
    {
        if ($score < 0) {
            return null;
        }

        if ($score >= 9.0) {
            return [
                'key'   => 'severe',
                'label' => __('Severe', 'site-add-on-watchdog'),
            ];
        }

        if ($score >= 7.0) {
            return [
                'key'   => 'high',
                'label' => __('High', 'site-add-on-watchdog'),
            ];
        }

        if ($score >= 4.0) {
            return [
                'key'   => 'medium',
                'label' => __('Medium', 'site-add-on-watchdog'),
            ];
        }

        return [
            'key'   => 'low',
            'label' => __('Low', 'site-add-on-watchdog'),
        ];
    }

    public static function slugFromFile(string $pluginFile): string
    {
        $basename = dirname($pluginFile);
        if ($basename === '.' || $basename === '') {
            $basename = basename($pluginFile, '.php');
        }

        return sanitize_title($basename);
    }

    /**
     * WordPress lets a plugin name another update source in its `Update URI`
     * header. Its slug can match an unrelated plugin in the directory.
     *
     * @param array<string, mixed> $pluginData
     */
    private function updatesFromDirectory(array $pluginData): bool
    {
        $updateUri = trim((string) ($pluginData['UpdateURI'] ?? ''));

        return $updateUri === ''
            || preg_match('~^(?:https?://)?(?:wordpress\.org|w\.org)/~i', $updateUri) === 1;
    }

    /**
     * @return object|false Holds `version` and `sections`, or only `closed` for a closed plugin.
     */
    private function fetchRemoteData(string $slug): object|false
    {
        $cacheKey = Version::PREFIX . '_plugin_info_' . sanitize_key($slug);
        $cached   = get_transient($cacheKey);
        if (is_object($cached)) {
            return $cached;
        }
        if ($cached === self::NOT_IN_DIRECTORY) {
            return false;
        }
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

        $result = plugins_api('plugin_information', [
            'slug'   => $slug,
            'fields' => [
                'sections' => true,
                'versions' => false,
            ],
        ]);

        if (is_wp_error($result)) {
            if ($this->isMissingFromDirectory($result)) {
                // Premium and custom plugins have no directory entry. That is a
                // definitive answer, so cache it and keep the WPScan lookup running.
                set_transient($cacheKey, self::NOT_IN_DIRECTORY, $this->remoteCacheTtl());

                return false;
            }

            if ($this->errorMessage($result) === 'closed') {
                $closed = (object) ['closed' => $this->fetchClosure($slug)];
                set_transient($cacheKey, $closed, $this->remoteCacheTtl());

                return $closed;
            }

            // A temporary directory/API failure must not erase a saved risk or
            // suppress retries for the full successful-response cache period.
            throw new \RuntimeException('WordPress.org plugin information is unavailable.');
        }

        // The full answer also holds the description, reviews, and screenshots.
        $remote = (object) [
            'version'  => $result->version ?? null,
            'sections' => ['changelog' => $result->sections['changelog'] ?? ''],
        ];
        set_transient($cacheKey, $remote, $this->remoteCacheTtl());

        return $remote;
    }

    /**
     * plugins_api() only reports that a plugin is closed, so read the date and
     * the reason from the same API. The alert does not depend on them.
     *
     * @return array{date: string, reason: string, reason_text: string}
     */
    private function fetchClosure(string $slug): array
    {
        $response = wp_remote_get(
            self::DIRECTORY_API . '?' . http_build_query([
                'action'  => 'plugin_information',
                'request' => ['slug' => $slug],
            ]),
            ['timeout' => 10]
        );
        $body = is_wp_error($response) ? null : json_decode((string) wp_remote_retrieve_body($response), true);
        $text = static fn (string $key): string => is_array($body) && is_string($body[$key] ?? null)
            ? sanitize_text_field($body[$key])
            : '';

        return [
            'date'        => $text('closed_date'),
            'reason'      => $text('reason'),
            'reason_text' => $text('reason_text'),
        ];
    }

    /**
     * @param array{date: string, reason: string, reason_text: string} $closure
     */
    private function closureReason(array $closure): string
    {
        if ($closure['date'] === '' || $closure['reason_text'] === '') {
            return __('WordPress.org closed this plugin. It no longer gets updates.', 'site-add-on-watchdog');
        }

        return sprintf(
            /* translators: 1: date, 2: reason given by WordPress.org, for example "Security Issue". */
            __(
                'WordPress.org closed this plugin on %1$s. It no longer gets updates. Reason: %2$s.',
                'site-add-on-watchdog'
            ),
            $closure['date'],
            $closure['reason_text']
        );
    }

    /**
     * WordPress.org answers an unknown slug with this exact, untranslated API
     * message. Any other error is treated as temporary.
     */
    private function isMissingFromDirectory(object $error): bool
    {
        return $this->errorMessage($error) === 'Plugin not found.';
    }

    private function errorMessage(object $error): string
    {
        return method_exists($error, 'get_error_message') ? trim((string) $error->get_error_message()) : '';
    }

    private function remoteCacheTtl(): int
    {
        $hour = defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600;

        return self::REMOTE_CACHE_HOURS * $hour;
    }

    private function recordPluginScanError(string $slug, \Throwable $error): void
    {
        do_action('site_add_on_watchdog_diagnostic', 'plugin_scan_failed', [
            'plugin'    => sanitize_key($slug),
            'exception' => get_class($error),
        ]);
    }

    /**
     * Looks for a security fix in every release newer than the installed one.
     *
     * @return string|null The release, an empty string when the changelog has no
     *                     version headings, or null when there is no security fix.
     */
    private function findSecurityRelease(string $changelogHtml, string $localVersion, ?string $remoteVersion): ?string
    {
        if (
            $remoteVersion === null
            || $localVersion === ''
            || ! version_compare($remoteVersion, $localVersion, '>')
        ) {
            return null;
        }

        foreach ($this->missedChangelogEntries($changelogHtml, $localVersion, $remoteVersion) as [$version, $entry]) {
            if (preg_match(self::SECURITY_PATTERN, $this->stripAllTags($entry)) === 1) {
                return $version;
            }
        }

        return null;
    }

    private function stripAllTags(string $text): string
    {
        if (function_exists('wp_strip_all_tags')) {
            return \wp_strip_all_tags($text);
        }

        return preg_replace('/<[^>]*>/', '', $text) ?? '';
    }

    /**
     * @return array<int, array{0: string, 1: string}> Version and HTML of each release the site has not installed.
     */
    private function missedChangelogEntries(string $changelogHtml, string $localVersion, string $remoteVersion): array
    {
        $headingPattern = '/<h([2-6])\b[^>]*>(.*?)<\/h\1>\s*(.*?)(?=<h[2-6]\b|\z)/is';
        if (! preg_match_all($headingPattern, $changelogHtml, $entries, PREG_SET_ORDER)) {
            return [['', $changelogHtml]];
        }

        // The directory version, or else the first number with a dot, so a date
        // in the heading is not read as a version. Skips prereleases such as
        // 1.4.0-beta and numbers inside other words.
        $versionPattern = '/(?<![0-9A-Za-z.])v?(%s)(?![0-9A-Za-z.+-])/i';
        $remotePattern  = sprintf($versionPattern, preg_quote($remoteVersion, '/'));
        $anyPattern     = sprintf($versionPattern, '\d+(?:\.\d+)+');
        $missed         = [];
        foreach ($entries as $entry) {
            $heading = $this->stripAllTags($entry[2]);
            if (! preg_match($remotePattern, $heading, $match) && ! preg_match($anyPattern, $heading, $match)) {
                continue;
            }

            if (
                version_compare($match[1], $localVersion, '>')
                && version_compare($match[1], $remoteVersion, '<=')
            ) {
                $missed[] = [$match[1], $entry[3]];
            }
        }

        return $missed;
    }
}

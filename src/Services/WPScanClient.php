<?php

namespace Watchdog\Services;

use Watchdog\Version;

class WPScanClient
{
    private const CACHE_TTL_HOURS = 12;
    private const ERROR_TTL_HOURS = 6;
    private const ERROR_KEY = Version::PREFIX . '_wpscan_error';

    /**
     * @param string|\Closure|null $apiKey The key, or a callback that returns it. The callback
     *                                     keeps the settings from being read while plugins load.
     */
    public function __construct(private string|\Closure|null $apiKey)
    {
    }

    public function isEnabled(): bool
    {
        return $this->apiKey() !== '';
    }

    private function apiKey(): string
    {
        if ($this->apiKey instanceof \Closure) {
            $this->apiKey = (string) ($this->apiKey)();
        }

        return (string) $this->apiKey;
    }

    private bool $lookupFailed = false;

    public function lastLookupFailed(): bool
    {
        return $this->lookupFailed;
    }

    public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
    {
        $this->lookupFailed = false;
        if (! $this->isEnabled()) {
            return [];
        }

        $pluginVersion = $this->normalizeVersion($pluginVersion);
        if ($pluginVersion === '') {
            return [];
        }

        $cacheKey = $this->getCacheKey($pluginSlug, $pluginVersion);
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        if ($this->isInCooldown()) {
            $this->lookupFailed = true;
            return [];
        }

        // The version-filtered endpoint is Enterprise-only, so filter the public response locally.
        $response = wp_remote_get(
            sprintf('https://wpscan.com/api/v3/plugins/%s', rawurlencode($pluginSlug)),
            [
                'headers' => [
                    'Authorization' => sprintf('Token token=%s', $this->apiKey()),
                    'Accept'        => 'application/json',
                ],
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            $this->lookupFailed = true;
            return [];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 404) {
            // WPScan has no entry for this plugin. Cache that answer, because
            // each repeat counts against the daily request limit.
            set_transient($cacheKey, [], $this->getCacheTtl());
            return [];
        }
        if ($code !== 200) {
            $this->lookupFailed = true;
            $this->recordErrorResponse($code);
            return [];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $rawVulnerabilities = $this->extractVulnerabilities($body, $pluginSlug);
        if ($rawVulnerabilities === null) {
            $this->lookupFailed = true;
            return [];
        }
        if ($rawVulnerabilities === []) {
            delete_transient(self::ERROR_KEY);
            set_transient($cacheKey, [], $this->getCacheTtl());
            return [];
        }

        $activeVulnerabilities = array_values(array_filter(
            $rawVulnerabilities,
            fn (array $vulnerability): bool => $this->affectsVersion($vulnerability, $pluginVersion)
        ));
        $vulnerabilities = array_map(
            fn (array $vulnerability): array => $this->normalizeVulnerability($vulnerability),
            $activeVulnerabilities
        );

        delete_transient(self::ERROR_KEY);
        set_transient($cacheKey, $vulnerabilities, $this->getCacheTtl());

        return $vulnerabilities;
    }

    private function getCacheKey(string $pluginSlug, string $pluginVersion): string
    {
        return sprintf(
            '%s_wpscan_%s',
            Version::PREFIX,
            hash('sha256', sanitize_key($pluginSlug) . "\0" . $pluginVersion)
        );
    }

    private function isInCooldown(): bool
    {
        $error = get_transient(self::ERROR_KEY);
        if (! is_array($error) || ! isset($error['code']) || ! is_numeric($error['code'])) {
            return false;
        }

        $code = (int) $error['code'];

        return $this->shouldPause($code);
    }

    /**
     * A rejected key fails for every plugin, so it pauses the lookups as well.
     */
    private function shouldPause(int $code): bool
    {
        return in_array($code, [401, 403, 429], true) || $code >= 500;
    }

    /**
     * Resumes the lookups, for example after the API key was changed.
     */
    public static function clearPause(): void
    {
        delete_transient(self::ERROR_KEY);
    }

    /**
     * @param mixed $body
     * @return array<int, array<string, mixed>>|null
     */
    private function extractVulnerabilities(mixed $body, string $pluginSlug): ?array
    {
        if (! is_array($body)) {
            return null;
        }

        $pluginData = $body;
        if (isset($body[$pluginSlug]) && is_array($body[$pluginSlug])) {
            $pluginData = $body[$pluginSlug];
        }

        if (! isset($pluginData['vulnerabilities']) || ! is_array($pluginData['vulnerabilities'])) {
            return null;
        }

        $items = $pluginData['vulnerabilities'];
        $valid = array_values(array_filter($items, 'is_array'));
        return $items !== [] && $valid === [] ? null : $valid;
    }

    /**
     * @param array<string, mixed> $vulnerability
     */
    private function affectsVersion(array $vulnerability, string $pluginVersion): bool
    {
        $fixedIn = $vulnerability['fixed_in'] ?? null;
        if ($fixedIn === null || $fixedIn === '') {
            return true;
        }
        if (! is_scalar($fixedIn)) {
            return true;
        }

        $installedVersion = $this->normalizeVersion($pluginVersion);
        $fixedVersion = $this->normalizeVersion((string) $fixedIn);
        if ($installedVersion === '' || $fixedVersion === '') {
            return true;
        }

        return version_compare($installedVersion, $fixedVersion, '<');
    }

    private function normalizeVersion(string $version): string
    {
        return preg_replace('/^v(?=\d)/i', '', trim($version)) ?? '';
    }

    /**
     * @param array<string, mixed> $vulnerability
     * @return array<string, mixed>
     */
    private function normalizeVulnerability(array $vulnerability): array
    {
        $title = isset($vulnerability['title']) && is_scalar($vulnerability['title'])
            ? (string) $vulnerability['title']
            : '';
        $references = isset($vulnerability['references']) && is_array($vulnerability['references'])
            ? $vulnerability['references']
            : [];
        $cve = $vulnerability['cve'] ?? null;
        if (is_array($cve)) {
            $cve = reset($cve);
        }
        if (($cve === null || $cve === '') && isset($references['cve'])) {
            $referenceCve = is_array($references['cve'])
                ? reset($references['cve'])
                : $references['cve'];
            if (is_scalar($referenceCve)) {
                $cve = (string) $referenceCve;
            }
        }
        if (! is_scalar($cve)) {
            $cve = null;
        } elseif (preg_match('/^\d{4}-\d+$/', (string) $cve) === 1) {
            // WPScan references leave out the prefix.
            $cve = 'CVE-' . $cve;
        }

        $cvssScore = $vulnerability['cvss_score'] ?? null;
        if (
            $cvssScore === null
            && isset($vulnerability['cvss'])
            && is_array($vulnerability['cvss'])
        ) {
            $cvssScore = $vulnerability['cvss']['score'] ?? null;
        }
        if (! is_scalar($cvssScore)) {
            $cvssScore = null;
        }

        $fixedIn = $vulnerability['fixed_in'] ?? null;
        if (! is_scalar($fixedIn)) {
            $fixedIn = null;
        }
        $discovered = $vulnerability['discovered_date']
            ?? $vulnerability['published_date']
            ?? null;
        if (! is_scalar($discovered)) {
            $discovered = null;
        }

        $id = $vulnerability['id'] ?? null;

        return [
            'id'          => is_scalar($id) ? (string) $id : null,
            'title'       => $title,
            'references'  => $references,
            'fixed_in'    => $fixedIn,
            'cve'         => $cve === null ? null : (string) $cve,
            'cvss_score'  => $cvssScore,
            'discovered'  => $discovered,
        ];
    }

    private function getCacheTtl(): int
    {
        $hour = defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600;

        return self::CACHE_TTL_HOURS * $hour;
    }

    private function getErrorTtl(): int
    {
        $hour = defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600;

        return self::ERROR_TTL_HOURS * $hour;
    }

    private function recordErrorResponse(int $code): void
    {
        if (! $this->shouldPause($code)) {
            return;
        }

        $message = match ($code) {
            401, 403 => __(
                'WPScan did not accept the API key. Check the key under Settings.',
                'site-add-on-watchdog'
            ),
            429 => __('WPScan API rate limited; queries are paused temporarily.', 'site-add-on-watchdog'),
            default => __('WPScan API is temporarily unavailable; queries are paused.', 'site-add-on-watchdog'),
        };

        set_transient(
            self::ERROR_KEY,
            [
                'code'    => $code,
                'message' => $message,
            ],
            $this->getErrorTtl()
        );
    }
}

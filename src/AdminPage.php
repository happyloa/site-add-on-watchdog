<?php

namespace Watchdog;

use Watchdog\Admin\RiskSorter;
use Watchdog\Models\Risk;
use Watchdog\Notifier;
use Watchdog\Repository\RiskRepository;
use Watchdog\Repository\SettingsRepository;
use Watchdog\Version;

class AdminPage
{
    private const PREFIX = Version::PREFIX;
    private const MENU_SLUG = 'site-add-on-watchdog';
    private const HISTORY_DOWNLOAD_ACTION = self::PREFIX . '_history_download';
    private const NOTICE_ARGS = [
        'updated',
        'scan',
        'notifications',
        'failed_notification',
        'channel_test',
        'channel_test_status',
        'ignored',
        'unignored',
        '_wpnonce',
    ];

    private ?string $menuHook = null;
    private bool $assetsEnqueued = false;
    private readonly RiskSorter $riskSorter;

    public function __construct(
        private readonly RiskRepository $riskRepository,
        private readonly SettingsRepository $settingsRepository,
        private readonly Plugin $plugin,
        private readonly Notifier $notifier,
        ?RiskSorter $riskSorter = null
    ) {
        $this->riskSorter = $riskSorter ?? new RiskSorter();
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);
        add_action('admin_post_' . self::PREFIX . '_save_settings', [$this, 'handleSettings']);
        add_action('admin_post_' . self::PREFIX . '_ignore', [$this, 'handleIgnore']);
        add_action('admin_post_' . self::PREFIX . '_unignore', [$this, 'handleUnignore']);
        add_action('admin_post_' . self::PREFIX . '_scan', [$this, 'handleManualScan']);
        add_action('admin_post_' . self::PREFIX . '_send_notifications', [$this, 'handleSendNotifications']);
        add_action('admin_post_' . self::PREFIX . '_download_history', [$this, 'handleHistoryDownload']);
        add_action(
            'admin_post_' . self::PREFIX . '_resend_failed_notification',
            [$this, 'handleResendFailedNotification']
        );
        add_action(
            'admin_post_' . self::PREFIX . '_download_failed_notification',
            [$this, 'handleFailedNotificationDownload']
        );
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_filter('removable_query_args', [$this, 'filterRemovableQueryArgs']);
    }

    /**
     * Lets WordPress drop one-time notice arguments from the address bar so a
     * reload does not show the same notice again.
     *
     * @param string[] $args
     * @return string[]
     */
    public function filterRemovableQueryArgs(array $args): array
    {
        $page = filter_input(INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if ($page !== self::MENU_SLUG) {
            return $args;
        }

        return array_merge($args, self::NOTICE_ARGS);
    }

    public function addMenu(): void
    {
        $this->menuHook = add_menu_page(
            __('Site Add-on Watchdog', 'site-add-on-watchdog'),
            __('Watchdog', 'site-add-on-watchdog') . $this->menuBadge(),
            'manage_options',
            self::MENU_SLUG,
            [$this, 'render'],
            'dashicons-shield'
        );
    }

    /**
     * Counts only security problems. Routine updates already have a badge in WordPress.
     */
    private function menuBadge(): string
    {
        if (! current_user_can('manage_options')) {
            return '';
        }

        $count = count(array_filter(
            $this->riskRepository->all(),
            fn (Risk $risk): bool => $this->riskSorter->level($risk) === RiskSorter::LEVEL_SECURITY
        ));
        if ($count === 0) {
            return '';
        }

        return sprintf(
            ' <span class="update-plugins count-%1$d"><span class="plugin-count" aria-hidden="true">%2$s</span>'
            . '<span class="screen-reader-text">%3$s</span></span>',
            $count,
            esc_html(number_format_i18n($count)),
            esc_html(sprintf(
                /* translators: %s: number of plugins. */
                _n(
                    '%s plugin with a security risk',
                    '%s plugins with a security risk',
                    $count,
                    'site-add-on-watchdog'
                ),
                number_format_i18n($count)
            ))
        );
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'site-add-on-watchdog'));
        }

        $this->enqueuePageAssets();
        $this->plugin->dropResolvedRisks();

        $watchdogRisks     = $this->riskRepository->all();
        $watchdogIgnored   = $this->riskRepository->ignored();
        $watchdogSettings  = $this->settingsRepository->get();
        $watchdogCronStatus = $this->plugin->getCronStatus();
        $watchdogCronEndpoint = $this->plugin->getCronEndpointUrl();
        $watchdogCronSecret = $this->plugin->getCronSecret();
        $watchdogCronSecretPersisted = $this->settingsRepository->hasPersistedCronSecret();

        $watchdogRiskSortParam = filter_input(INPUT_GET, 'risk_sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $watchdogRiskOrderParam = filter_input(INPUT_GET, 'risk_order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $watchdogRiskSearchParam = filter_input(INPUT_GET, 'risk_search', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $watchdogRiskSort = is_string($watchdogRiskSortParam) ? sanitize_key($watchdogRiskSortParam) : '';
        $watchdogRiskOrder = is_string($watchdogRiskOrderParam) ? sanitize_key($watchdogRiskOrderParam) : '';
        $watchdogRiskSearch = is_string($watchdogRiskSearchParam) ? sanitize_text_field($watchdogRiskSearchParam) : '';
        $watchdogAllowedSorts = ['priority', 'plugin', 'local', 'remote', 'reasons', 'risk_count', 'version_gap'];
        if (! in_array($watchdogRiskSort, $watchdogAllowedSorts, true)) {
            $watchdogRiskSort = '';
        }
        if (! in_array($watchdogRiskOrder, ['asc', 'desc'], true)) {
            $watchdogRiskOrder = '';
        }
        $watchdogRiskSortSelection = $watchdogRiskSort !== '' ? $watchdogRiskSort : 'priority';
        if ($watchdogRiskOrder === '') {
            $watchdogRiskOrder = $watchdogRiskSortSelection === 'priority' ? 'desc' : 'asc';
        }
        $watchdogRiskOrderSelection = $watchdogRiskOrder;
        $watchdogRiskRows = $this->buildRiskRows($this->riskSorter->sort(
            $watchdogRisks,
            $watchdogRiskSortSelection,
            $watchdogRiskOrderSelection
        ));
        $watchdogSecurityCount = count(array_filter(
            $watchdogRiskRows,
            static fn (array $row): bool => $row['level'] === RiskSorter::LEVEL_SECURITY
        ));
        $watchdogPluginNames = $this->pluginNames();

        $watchdogSettingsError = get_transient(self::PREFIX . '_settings_error');
        if ($watchdogSettingsError !== false) {
            delete_transient(self::PREFIX . '_settings_error');
        }

        $watchdogWpScanError = get_transient(self::PREFIX . '_wpscan_error');
        $watchdogScanError = get_transient(self::PREFIX . '_scan_error');
        if ($watchdogScanError !== false) {
            delete_transient(self::PREFIX . '_scan_error');
        }

        $watchdogHistoryRetention = (int) (
            $watchdogSettings['history']['retention'] ?? RiskRepository::DEFAULT_HISTORY_RETENTION
        );
        if ($watchdogHistoryRetention < 1) {
            $watchdogHistoryRetention = RiskRepository::DEFAULT_HISTORY_RETENTION;
        }

        $watchdogHistoryDisplay = (int) apply_filters(
            'site_add_on_watchdog_admin_history_display',
            min($watchdogHistoryRetention, 10)
        );
        if ($watchdogHistoryDisplay < 1) {
            $watchdogHistoryDisplay = min($watchdogHistoryRetention, RiskRepository::DEFAULT_HISTORY_RETENTION);
        }

        $watchdogHistoryRecords   = $this->riskRepository->history($watchdogHistoryDisplay);
        $watchdogHistoryDownloads = [];
        foreach ($watchdogHistoryRecords as $watchdogRecord) {
            $watchdogHistoryDownloads[$watchdogRecord['run_at']] = [
                'json' => $this->buildHistoryDownloadUrl($watchdogRecord['run_at'], 'json'),
                'csv'  => $this->buildHistoryDownloadUrl($watchdogRecord['run_at'], 'csv'),
            ];
        }

        $watchdogLastScanAt = isset($watchdogHistoryRecords[0]['run_at'])
            ? (int) $watchdogHistoryRecords[0]['run_at']
            : null;
        $watchdogNextScanAt = $this->plugin->getNextScanTimestamp();

        $watchdogLastFailedNotification = $this->notifier->getLastFailedNotification();
        $watchdogQueueStatus = $this->notifier->getQueueStatus();

        $watchdogActionPrefix = self::PREFIX;
        $watchdogNoticeNonceValid = $this->isNoticeNonceValid();
        $watchdogUpdatedNotice = filter_input(INPUT_GET, 'updated', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $watchdogScanNotice = filter_input(INPUT_GET, 'scan', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $watchdogNoticeFlags = [
            'updated' => $watchdogNoticeNonceValid && $watchdogUpdatedNotice !== null,
            'scan' => $watchdogNoticeNonceValid && $watchdogScanNotice !== null,
        ];
        $watchdogNotificationResult = '';
        $watchdogNotificationsParam = filter_input(INPUT_GET, 'notifications', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if ($watchdogNoticeNonceValid && is_string($watchdogNotificationsParam)) {
            $watchdogNotificationResult = sanitize_key($watchdogNotificationsParam);
        }
        $watchdogFailedNotificationStatus = '';
        $watchdogFailedNotificationParam = filter_input(
            INPUT_GET,
            'failed_notification',
            FILTER_SANITIZE_FULL_SPECIAL_CHARS
        );
        if ($watchdogNoticeNonceValid && is_string($watchdogFailedNotificationParam)) {
            $watchdogFailedNotificationStatus = sanitize_key($watchdogFailedNotificationParam);
        }
        $watchdogIgnoredNotice = $watchdogNoticeNonceValid ? $this->noticeSlug('ignored') : '';
        $watchdogUnignoredNotice = $watchdogNoticeNonceValid ? $this->noticeSlug('unignored') : '';
        $watchdogChannelTest = '';
        $watchdogChannelTestStatus = '';
        $watchdogChannelTestParam = filter_input(INPUT_GET, 'channel_test', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $watchdogChannelTestStatusParam = filter_input(
            INPUT_GET,
            'channel_test_status',
            FILTER_SANITIZE_FULL_SPECIAL_CHARS
        );
        if ($watchdogNoticeNonceValid && is_string($watchdogChannelTestParam)) {
            $watchdogChannelTest = sanitize_key($watchdogChannelTestParam);
        }
        if ($watchdogNoticeNonceValid && is_string($watchdogChannelTestStatusParam)) {
            $watchdogChannelTestStatus = sanitize_key($watchdogChannelTestStatusParam);
        }

        require __DIR__ . '/../templates/admin-page.php';
    }

    public function enqueueAssets(string $hook): void
    {
        $matchesHook = $this->menuHook !== null
            ? ($hook === $this->menuHook)
            : ($hook === 'toplevel_page_' . self::MENU_SLUG);

        if (! $matchesHook) {
            return;
        }

        $this->enqueuePageAssets();
    }

    public function handleSettings(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_settings');

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $payload = wp_unslash($_POST['settings'] ?? []);
        if (! is_array($payload)) {
            $payload = [];
        }

        $payload = $this->sanitizeSettingsInput($payload);

        $messages     = [];
        $rawRetention = $payload['history']['retention'] ?? null;
        if (is_numeric($rawRetention) && (int) $rawRetention > 15) {
            $payload['history']['retention'] = '15';
            $messages[] = __(
                'History retention cannot exceed 15 scans. The value has been limited to 15.',
                'site-add-on-watchdog'
            );
        }

        if (! isset($payload['notifications']) || ! is_array($payload['notifications'])) {
            $payload['notifications'] = [];
        }

        $validationErrors = $this->settingsRepository->save($payload);
        $messages = array_merge($messages, array_values($validationErrors));
        $this->plugin->schedule();

        if ($messages !== []) {
            set_transient(
                self::PREFIX . '_settings_error',
                implode(' ', $messages),
                30
            );
        }

        $redirectArgs = ['updated' => 'true'];
        $testChannel = sanitize_key(wp_unslash($_POST['test_channel'] ?? ''));
        if ($testChannel !== '') {
            $redirectArgs['channel_test'] = $testChannel;
            $redirectArgs['channel_test_status'] = isset($validationErrors[$testChannel])
                ? 'invalid_settings'
                : $this->notifier->testChannel($testChannel);
        }

        $this->redirectWithNotice($redirectArgs);
        exit;
    }

    public function handleIgnore(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_ignore');

        $slug = sanitize_text_field(wp_unslash($_POST['plugin_slug'] ?? ''));
        if ($slug !== '') {
            $this->riskRepository->addIgnore($slug);
        }

        $this->redirectWithNotice(['ignored' => $slug]);
        exit;
    }

    public function handleUnignore(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_unignore');

        $slug = sanitize_text_field(wp_unslash($_POST['plugin_slug'] ?? ''));
        if ($slug !== '') {
            $this->riskRepository->removeIgnore($slug);
        }

        $this->redirectWithNotice(['unignored' => $slug]);
        exit;
    }

    public function handleManualScan(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_scan');

        $this->plugin->runScan(true, 'manual');

        $this->redirectWithNotice(['scan' => 'done']);
        exit;
    }

    public function handleSendNotifications(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_send_notifications');

        $result = $this->plugin->sendNotifications(true);

        $this->redirectWithNotice(['notifications' => $result]);
        exit;
    }

    public function handleResendFailedNotification(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_resend_failed_notification');

        $resent = $this->notifier->requeueLastFailedNotification();

        $status = $resent ? 'resent' : 'missing';

        $this->redirectWithNotice(['failed_notification' => $status]);
        exit;
    }

    public function handleFailedNotificationDownload(): void
    {
        $this->guardAccess();
        check_admin_referer(self::PREFIX . '_download_failed_notification');

        $failed = $this->notifier->getLastFailedNotification();
        if ($failed === null) {
            wp_die(esc_html__('No failed notification payload is available.', 'site-add-on-watchdog'));
        }

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="watchdog-failed-notification.json"');

        echo wp_json_encode($failed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public function handleHistoryDownload(): void
    {
        $this->guardAccess();
        check_admin_referer(self::HISTORY_DOWNLOAD_ACTION);

        $runAtParam = filter_input(INPUT_GET, 'run_at', FILTER_SANITIZE_NUMBER_INT);
        $runAt = $runAtParam !== null ? absint($runAtParam) : 0;
        if ($runAt <= 0) {
            wp_die(esc_html__('Invalid history request.', 'site-add-on-watchdog'));
        }

        $formatParam = filter_input(INPUT_GET, 'format', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $format = is_string($formatParam) ? sanitize_key($formatParam) : 'json';
        if ($format === '' || ! in_array($format, ['json', 'csv'], true)) {
            $format = 'json';
        }

        $entry = $this->riskRepository->historyEntry($runAt);
        if ($entry === null) {
            wp_die(esc_html__('History entry not found.', 'site-add-on-watchdog'));
        }

        if ($format === 'csv') {
            $this->streamHistoryCsv($entry);

            return;
        }

        $this->streamHistoryJson($entry);
    }

    private function guardAccess(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'site-add-on-watchdog'));
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function sanitizeSettingsInput(array $settings): array
    {
        return array_map(function ($value) {
            if (is_array($value)) {
                return $this->sanitizeSettingsInput($value);
            }

            if (is_scalar($value) || $value === null) {
                return sanitize_text_field((string) $value);
            }

            return '';
        }, $settings);
    }

    private function enqueuePageAssets(): void
    {
        if ($this->assetsEnqueued) {
            return;
        }

        $pluginFile    = dirname(__DIR__) . '/site-add-on-watchdog.php';
        $stylePath     = dirname(__DIR__) . '/assets/css/admin.css';
        $scriptPath    = dirname(__DIR__) . '/assets/js/admin-table.js';
        $styleUrl      = plugins_url('assets/css/admin.css', $pluginFile);
        $scriptUrl     = plugins_url('assets/js/admin-table.js', $pluginFile);
        $assetVersion  = Version::NUMBER;

        wp_enqueue_style(self::PREFIX . '-admin', $styleUrl, [], $assetVersion);
        wp_enqueue_script(self::PREFIX . '-admin-table', $scriptUrl, [], $assetVersion, true);
        wp_localize_script(self::PREFIX . '-admin-table', 'siteAddOnWatchdogTable', [
            /* translators: 1: current page number, 2: total number of pages. */
            'pageStatus' => __('Page %1$d of %2$d', 'site-add-on-watchdog'),
            'noResults' => __('No plugins match your search.', 'site-add-on-watchdog'),
            'copied' => __('Copied', 'site-add-on-watchdog'),
        ]);

        $this->assetsEnqueued = true;
    }

    private function buildHistoryDownloadUrl(int $runAt, string $format): string
    {
        $url = add_query_arg(
            [
                'action' => self::PREFIX . '_download_history',
                'run_at' => $runAt,
                'format' => $format,
            ],
            admin_url('admin-post.php')
        );

        return wp_nonce_url($url, self::HISTORY_DOWNLOAD_ACTION);
    }

    /**
     * @param array{run_at:int, risk_count:int, risks:array<int, array<string, mixed>>} $entry
     */
    private function streamHistoryJson(array $entry): void
    {
        $filename = sprintf('%s-history-%s.json', self::PREFIX, gmdate('Ymd-His', $entry['run_at']));

        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        echo wp_json_encode([
            'run_at'     => $entry['run_at'],
            'risk_count' => $entry['risk_count'],
            'risks'      => $entry['risks'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * @param array{run_at:int, risk_count:int, risks:array<int, array<string, mixed>>} $entry
     */
    private function streamHistoryCsv(array $entry): void
    {
        $filename = sprintf('%s-history-%s.csv', self::PREFIX, gmdate('Ymd-His', $entry['run_at']));

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $rows = [
            ['run_at', 'plugin_slug', 'plugin_name', 'local_version', 'remote_version', 'reasons', 'vulnerabilities'],
        ];

        foreach ($entry['risks'] as $risk) {
            $reasons = '';
            if (isset($risk['reasons']) && is_array($risk['reasons'])) {
                $reasons = implode('; ', array_map(static fn ($reason): string => (string) $reason, $risk['reasons']));
            }

            $remoteVersion = '';
            if (isset($risk['remote_version']) && $risk['remote_version'] !== null) {
                $remoteVersion = (string) $risk['remote_version'];
            }

            $rows[] = [
                (string) $entry['run_at'],
                isset($risk['plugin_slug']) ? (string) $risk['plugin_slug'] : '',
                isset($risk['plugin_name']) ? (string) $risk['plugin_name'] : '',
                isset($risk['local_version']) ? (string) $risk['local_version'] : '',
                $remoteVersion,
                $reasons,
                $this->vulnerabilitySummary($risk),
            ];
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download response.
        echo $this->buildCsvContent($rows);
        exit;
    }

    /**
     * @param array<string, mixed> $risk
     */
    private function vulnerabilitySummary(array $risk): string
    {
        $vulnerabilities = $risk['details']['vulnerabilities'] ?? [];
        if (! is_array($vulnerabilities)) {
            return '';
        }

        return implode('; ', array_filter(array_map(
            static fn (array $item): string => trim(($item['title'] ?? '') . ' ' . ($item['cve'] ?? '')),
            array_filter($vulnerabilities, 'is_array')
        )));
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function buildCsvContent(array $rows): string
    {
        $lines = array_map([$this, 'formatCsvRow'], $rows);

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * @param array<int, string> $row
     */
    private function formatCsvRow(array $row): string
    {
        $row     = array_map(static fn ($value): string => (string) $value, $row);
        $escaped = array_map(static function (string $field): string {
            // Spreadsheets run a cell that starts with one of these as a formula.
            if (preg_match('/^[=+\-@\t\r]/', $field) === 1) {
                $field = "'" . $field;
            }

            $needsQuotes = strpbrk($field, ",\"\r\n") !== false;
            $field       = str_replace('"', '""', $field);

            if ($needsQuotes) {
                $field = '"' . $field . '"';
            }

            return $field;
        }, $row);

        return implode(',', $escaped);
    }

    /**
     * @param array<string, string> $args
     */
    private function redirectWithNotice(array $args): void
    {
        $args['_wpnonce'] = wp_create_nonce(self::PREFIX . '_admin_notice');

        wp_safe_redirect(add_query_arg($args, $this->returnUrl()));
    }

    /**
     * The page to return to, without the notice arguments of an earlier action.
     * Leaving them in would replay an old notice next to the new one.
     */
    private function returnUrl(): string
    {
        $referer = wp_get_referer();
        if (! $referer) {
            return admin_url('admin.php?page=' . self::MENU_SLUG);
        }

        return remove_query_arg(self::NOTICE_ARGS, $referer);
    }

    private function noticeSlug(string $arg): string
    {
        $value = filter_input(INPUT_GET, $arg, FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        return is_string($value) ? sanitize_title($value) : '';
    }

    /**
     * @return array<string, string> Plugin names keyed by slug.
     */
    private function pluginNames(): array
    {
        $names = [];
        foreach (get_plugins() as $file => $data) {
            $names[Scanner::slugFromFile((string) $file)] = (string) ($data['Name'] ?? '');
        }

        return array_filter($names);
    }

    /**
     * One-click update links for the plugins WordPress itself offers an update for.
     *
     * @return array<string, string> URLs keyed by slug.
     */
    private function updateLinks(): array
    {
        if (! current_user_can('update_plugins')) {
            return [];
        }

        $updates = get_site_transient('update_plugins');
        $links   = [];
        foreach (array_keys((array) ($updates->response ?? [])) as $file) {
            $links[Scanner::slugFromFile((string) $file)] = wp_nonce_url(
                network_admin_url('update.php?action=upgrade-plugin&plugin=' . rawurlencode((string) $file)),
                'upgrade-plugin_' . $file
            );
        }

        return $links;
    }

    private function isNoticeNonceValid(): bool
    {
        $nonce = filter_input(INPUT_GET, '_wpnonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (! is_string($nonce) || $nonce === '') {
            return false;
        }

        $nonce = sanitize_text_field($nonce);

        return wp_verify_nonce($nonce, self::PREFIX . '_admin_notice') === 1;
    }

    /**
     * Prepares the sort and search attributes the risk table script reads.
     *
     * @param Risk[] $risks
     * @return array<int, array{
     *     risk: Risk,
     *     level: string,
     *     update_url: string,
     *     vulnerabilities: array<int, array<string, mixed>>,
     *     attributes: array<string, string>
     * }>
     */
    private function buildRiskRows(array $risks): array
    {
        $rows        = [];
        $updateLinks = $risks === [] ? [] : $this->updateLinks();

        foreach ($risks as $risk) {
            $reasonText = $this->riskSorter->reasonText($risk);

            $rows[] = [
                'risk'            => $risk,
                'level'           => $this->riskSorter->level($risk),
                'update_url'      => $updateLinks[$risk->pluginSlug] ?? '',
                'vulnerabilities' => $this->riskSorter->vulnerabilities($risk),
                'attributes'      => [
                    'data-sort-priority'    => (string) $this->riskSorter->priority($risk),
                    'data-sort-plugin'      => $this->riskSorter->normalizeText($risk->pluginName),
                    'data-sort-local'       => $this->riskSorter->normalizeText($risk->localVersion),
                    'data-sort-remote'      => $this->riskSorter->normalizeText((string) $risk->remoteVersion),
                    'data-sort-reasons'     => $this->riskSorter->normalizeText($reasonText),
                    'data-sort-risk-count'  => (string) $this->riskSorter->signalCount($risk),
                    'data-sort-version-gap' => (string) $this->riskSorter->versionGap($risk),
                    'data-filter-text'      => $this->riskSorter->normalizeText(implode(' ', [
                        $risk->pluginName,
                        $risk->localVersion,
                        (string) $risk->remoteVersion,
                        $reasonText,
                    ])),
                ],
            ];
        }

        return $rows;
    }
}

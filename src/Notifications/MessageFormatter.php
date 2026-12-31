<?php

namespace Watchdog\Notifications;

use Watchdog\Models\Risk;
use Watchdog\Version;

/**
 * Creates platform-specific notification payloads without sending them.
 */
final class MessageFormatter
{
    /** Slack rejects a message with more than 50 blocks or a longer section. */
    private const SLACK_MAX_RISKS = 35;
    private const SLACK_SECTION_LIMIT = 3000;

    /** Teams rejects messages over about 28 KB. */
    private const TEAMS_MAX_RISKS = 20;
    private const TEAMS_TEXT_LIMIT = 900;

    /**
     * @param Risk[] $risks
     */
    public function plainText(array $risks, bool $isTest = false): string
    {
        if ($isTest) {
            return __('This is a test notification. No scan was performed.', 'site-add-on-watchdog');
        }

        if ($risks === []) {
            return implode("\n", [
                __('No plugin risks detected on your site at this time.', 'site-add-on-watchdog'),
                '',
                sprintf(
                    /* translators: %s: Plugins admin URL. */
                    __('Review plugins here: %s', 'site-add-on-watchdog'),
                    esc_url(admin_url('plugins.php'))
                ),
            ]);
        }

        $lines = [
            __('Potential plugin risks detected on your site:', 'site-add-on-watchdog'),
            '',
        ];

        foreach ($risks as $risk) {
            $lines[] = $risk->pluginName;
            $lines[] = sprintf(
                /* translators: %s: currently installed plugin version. */
                __('Current version: %s', 'site-add-on-watchdog'),
                $risk->localVersion ?? __('Unknown', 'site-add-on-watchdog')
            );
            $lines[] = sprintf(
                /* translators: %s: latest available plugin version. */
                __('Available version: %s', 'site-add-on-watchdog'),
                $risk->remoteVersion ?? __('N/A', 'site-add-on-watchdog')
            );
            foreach (array_merge($risk->reasons, $this->vulnerabilityLines($risk)) as $line) {
                $lines[] = '- ' . $line;
            }
            $lines[] = '';
        }

        $lines[] = sprintf(
            /* translators: %s: Updates admin URL. */
            __('Update plugins here: %s', 'site-add-on-watchdog'),
            esc_url(admin_url('update-core.php'))
        );

        return implode("\n", $lines);
    }

    /**
     * @param Risk[] $risks
     * @return array<string, mixed>
     */
    public function slack(array $risks, string $plainTextReport, bool $isTest = false): array
    {
        $hasRisks  = $risks !== [];
        $adminUrl  = admin_url('admin.php?page=site-add-on-watchdog');
        $updateUrl = admin_url('update-core.php');
        $blocks    = [
            [
                'type' => 'header',
                'text' => [
                    'type'  => 'plain_text',
                    'text'  => $isTest
                        ? __('Site Add-on Watchdog Test', 'site-add-on-watchdog')
                        : __('Site Add-on Watchdog Risk Alert', 'site-add-on-watchdog'),
                    'emoji' => true,
                ],
            ],
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $isTest ? $plainTextReport : ($hasRisks
                        ? __('Potential plugin risks detected on your site:', 'site-add-on-watchdog')
                        : __('No plugin risks detected on your site at this time.', 'site-add-on-watchdog')),
                ],
            ],
        ];

        if ($hasRisks) {
            $blocks[] = ['type' => 'divider'];
        }

        foreach (array_slice($risks, 0, self::SLACK_MAX_RISKS) as $risk) {
            $blocks[] = [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $this->slackRiskSection($risk),
                ],
            ];
        }

        $omitted = $this->omittedText(count($risks) - self::SLACK_MAX_RISKS);
        if ($omitted !== '') {
            $blocks[] = [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => $omitted],
            ];
        }

        $blocks[] = [
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'mrkdwn',
                    'text' => sprintf(
                        '<%s|%s>',
                        $adminUrl,
                        __('Open the Watchdog dashboard', 'site-add-on-watchdog')
                    ),
                ],
            ],
        ];
        $blocks[] = [
            'type' => 'actions',
            'elements' => [
                [
                    'type' => 'button',
                    'text' => [
                        'type' => 'plain_text',
                        'text' => __('Review updates', 'site-add-on-watchdog'),
                        'emoji' => true,
                    ],
                    'url' => $updateUrl,
                    'style' => 'primary',
                ],
                [
                    'type' => 'button',
                    'text' => [
                        'type' => 'plain_text',
                        'text' => __('View dashboard', 'site-add-on-watchdog'),
                        'emoji' => true,
                    ],
                    'url' => $adminUrl,
                ],
            ],
        ];

        return [
            'text' => $this->truncateSlack($this->escapeSlack($plainTextReport)),
            'blocks' => $blocks,
            'attachments' => [
                [
                    'color' => '#2271b1',
                    'text' => __('Stay ahead of plugin risks with Site Add-on Watchdog.', 'site-add-on-watchdog'),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function discord(string $plainTextReport): array
    {
        return [
            'username' => 'Site Add-on Watchdog',
            'content' => $this->truncate($plainTextReport, 2000),
            'allowed_mentions' => ['parse' => []],
        ];
    }

    /**
     * Builds an Adaptive Card. Teams Workflows webhooks do not show the buttons
     * of the older MessageCard format.
     *
     * @param Risk[] $risks
     * @return array<string, mixed>
     */
    public function teams(array $risks, bool $isTest = false): array
    {
        $title = $isTest
            ? __('Site Add-on Watchdog Test', 'site-add-on-watchdog')
            : __('Site Add-on Watchdog Risk Alert', 'site-add-on-watchdog');
        if ($isTest) {
            $intro = $this->plainText([], true);
        } elseif ($risks === []) {
            $intro = __('No plugin risks detected on your site at this time.', 'site-add-on-watchdog');
        } else {
            $intro = __('Potential plugin risks detected on your site:', 'site-add-on-watchdog');
        }

        $body = [
            $this->teamsText($title, ['size' => 'Large', 'weight' => 'Bolder']),
            $this->teamsText($intro),
        ];

        foreach (array_slice($risks, 0, self::TEAMS_MAX_RISKS) as $risk) {
            $details = array_map(
                static fn (string $line): string => '- ' . $line,
                array_merge($risk->reasons, $this->vulnerabilityLines($risk))
            );

            $body[] = [
                'type' => 'Container',
                'separator' => true,
                'spacing' => 'Medium',
                'items' => [
                    $this->teamsText($risk->pluginName, ['weight' => 'Bolder']),
                    [
                        'type' => 'FactSet',
                        'facts' => [
                            [
                                'title' => __('Current version', 'site-add-on-watchdog'),
                                'value' => $risk->localVersion,
                            ],
                            [
                                'title' => __('Directory version', 'site-add-on-watchdog'),
                                'value' => $risk->remoteVersion ?? __('N/A', 'site-add-on-watchdog'),
                            ],
                        ],
                    ],
                    $this->teamsText($this->truncate(implode("\n", $details), self::TEAMS_TEXT_LIMIT)),
                ],
            ];
        }

        $omitted = $this->omittedText(count($risks) - self::TEAMS_MAX_RISKS);
        if ($omitted !== '') {
            $body[] = $this->teamsText($omitted);
        }

        return [
            'type' => 'message',
            'attachments' => [
                [
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl' => null,
                    'content' => [
                        '$schema' => 'https://adaptivecards.io/schemas/adaptive-card.json',
                        'type' => 'AdaptiveCard',
                        'version' => '1.2',
                        'body' => $body,
                        'actions' => [
                            [
                                'type' => 'Action.OpenUrl',
                                'title' => __('Review updates', 'site-add-on-watchdog'),
                                'url' => admin_url('update-core.php'),
                            ],
                            [
                                'type' => 'Action.OpenUrl',
                                'title' => __('Open Watchdog dashboard', 'site-add-on-watchdog'),
                                'url' => admin_url('admin.php?page=site-add-on-watchdog'),
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, string> $style
     * @return array<string, mixed>
     */
    private function teamsText(string $text, array $style = []): array
    {
        return ['type' => 'TextBlock', 'text' => $text, 'wrap' => true] + $style;
    }

    /**
     * @param Risk[] $risks
     * @return array<string, mixed>
     */
    public function customWebhook(array $risks, string $plainTextReport, bool $isTest = false): array
    {
        return [
            'message' => $plainTextReport,
            'risks' => array_map(static fn (Risk $risk): array => $risk->toArray(), $risks),
            'links' => [
                'dashboard' => admin_url('admin.php?page=site-add-on-watchdog'),
                'updates' => admin_url('update-core.php'),
            ],
            'meta' => [
                'schema_version' => 1,
                'event' => $isTest ? 'test' : 'risk_report',
                'event_id' => wp_generate_uuid4(),
                'count' => count($risks),
                'generated' => time(),
                'source' => 'Site Add-on Watchdog',
                'version' => Version::NUMBER,
            ],
        ];
    }

    /**
     * @param Risk[] $risks
     */
    public function email(array $risks, bool $isTest = false): string
    {
        $brandColor   = '#1d2327';
        $accentColor  = '#2271b1';
        $background   = '#f6f7f7';
        $containerCss = implode(' ', [
            'margin:0 auto;',
            'max-width:680px;',
            'width:100%;',
            'font-family:-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;',
            'color:#1d2327;',
        ]);

        if ($risks === []) {
            $pluginsUrl = esc_url(admin_url('plugins.php'));

            return sprintf(
                '<div style="background:%1$s; padding:22px 24px; border-radius:10px; border:1px solid #dcdcde;">'
                . '<h1 style="margin:0 0 10px 0; font-size:22px; color:%2$s;">%3$s</h1>'
                . '<p style="font-size:14px; line-height:1.7; margin:0 0 10px 0;">%4$s</p>'
                . '<p style="font-size:14px; line-height:1.7; margin:0 0 16px 0;">%5$s</p>'
                . '<a href="%6$s" style="display:inline-block; padding:10px 16px; background:%7$s;'
                . ' color:#ffffff; text-decoration:none; border-radius:6px; font-weight:600;">%8$s</a>'
                . '</div>'
                . '<p style="font-size:12px; color:#4b5563; margin:12px 0 0 0;">%9$s</p>',
                esc_attr($background),
                esc_attr($brandColor),
                esc_html__('Site Add-on Watchdog', 'site-add-on-watchdog'),
                $isTest
                    ? esc_html__('Test notification', 'site-add-on-watchdog')
                    : esc_html__('Latest scan completed — no risks detected.', 'site-add-on-watchdog'),
                $isTest
                    ? esc_html__('This is a test notification. No scan was performed.', 'site-add-on-watchdog')
                    : esc_html__('No plugin risks detected on your site at this time.', 'site-add-on-watchdog'),
                $pluginsUrl,
                esc_attr($accentColor),
                esc_html__('Review plugins', 'site-add-on-watchdog'),
                esc_html__('You are receiving this update from Site Add-on Watchdog.', 'site-add-on-watchdog')
            );
        }

        $cards = '';
        foreach ($risks as $risk) {
            $reasons = '';
            foreach ($risk->reasons as $reason) {
                $reasons .= sprintf('<li style="margin-bottom:6px; line-height:1.5;">%s</li>', esc_html($reason));
            }

            foreach ($this->vulnerabilities($risk) as $vulnerability) {
                $title = isset($vulnerability['title']) ? (string) $vulnerability['title'] : '';
                $cve   = isset($vulnerability['cve']) ? (string) $vulnerability['cve'] : '';
                $fixed = isset($vulnerability['fixed_in']) ? (string) $vulnerability['fixed_in'] : '';
                $label = trim($title . ($cve !== '' ? ' - ' . $cve : ''));
                if ($fixed !== '') {
                    /* translators: %s: plugin version number. */
                    $label .= ' ' . sprintf(__('(Fixed in %s)', 'site-add-on-watchdog'), $fixed);
                }

                if ($label !== '') {
                    $badge   = $this->severityBadge($vulnerability);
                    $content = ($badge !== '' ? $badge . ' ' : '') . esc_html($label);
                    $reasons .= sprintf('<li style="margin-bottom:6px; line-height:1.5;">%s</li>', $content);
                }
            }

            $cards .= sprintf(
                '<tr><td style="padding:10px 12px;">'
                . '<table role="presentation" width="100%%" cellspacing="0" cellpadding="0"'
                . ' style="border:1px solid #e6e6e6; border-radius:10px; overflow:hidden;">'
                . '<tr><td style="background:%1$s; color:#ffffff; padding:14px 16px;'
                . ' font-weight:700; font-size:16px;">%2$s</td></tr>'
                . '<tr><td style="padding:14px 16px; background:#ffffff;">'
                . '<p style="margin:0 0 6px 0; font-size:13px; color:#4b5563;">'
                . '%3$s: <strong style="color:#1d2327;">%4$s</strong>'
                . '<span style="color:#4b5563;"> | </span>'
                . '%5$s: <strong style="color:#1d2327;">%6$s</strong></p>'
                . '<ul style="margin:10px 0 0 18px; padding:0; color:#1d2327;">%7$s</ul>'
                . '</td></tr></table></td></tr>',
                esc_attr($accentColor),
                esc_html($risk->pluginName),
                esc_html__('Current Version', 'site-add-on-watchdog'),
                esc_html($risk->localVersion ?? __('Unknown', 'site-add-on-watchdog')),
                esc_html__('Directory Version', 'site-add-on-watchdog'),
                esc_html($risk->remoteVersion ?? __('N/A', 'site-add-on-watchdog')),
                $reasons
            );
        }

        $updateUrl = esc_url(admin_url('update-core.php'));

        return sprintf(
            '<table role="presentation" width="100%%" cellspacing="0" cellpadding="0"'
            . ' style="background:%1$s; padding:24px 0;"><tr><td align="center">'
            . '<table role="presentation" width="100%%" cellspacing="0" cellpadding="0" style="%2$s">'
            . '<tr><td style="background:%3$s; color:#ffffff; padding:22px 26px;'
            . ' border-radius:10px 10px 0 0;"><h1 style="margin:0; font-size:22px;">%4$s</h1>'
            . '<p style="margin:6px 0 0; font-size:14px;">%5$s</p></td></tr>'
            . '<tr><td style="background:#ffffff; border-left:1px solid #dcdcde;'
            . ' border-right:1px solid #dcdcde;"><table role="presentation" width="100%%"'
            . ' cellspacing="0" cellpadding="0">%6$s</table></td></tr>'
            . '<tr><td style="background:#ffffff; border:1px solid #dcdcde; border-top:0;'
            . ' padding:16px 26px 22px 26px;"><p style="margin:0 0 14px 0; font-size:14px;'
            . ' line-height:1.6;">%7$s</p><a href="%8$s" style="display:inline-block; padding:10px 16px;'
            . ' background:%9$s; color:#ffffff; text-decoration:none; border-radius:6px;'
            . ' font-weight:600;">%10$s</a></td></tr>'
            . '<tr><td style="text-align:center; font-size:12px; color:#4b5563; padding:14px 10px;">'
            . '%11$s</td></tr></table></td></tr></table>',
            esc_attr($background),
            esc_attr($containerCss),
            esc_attr($brandColor),
            esc_html__('Site Add-on Watchdog', 'site-add-on-watchdog'),
            esc_html__('Potential plugin risks detected on your site', 'site-add-on-watchdog'),
            $cards,
            esc_html__(
                'Update these plugins as soon as possible, and replace any that WordPress.org has closed.',
                'site-add-on-watchdog'
            ),
            $updateUrl,
            esc_attr($accentColor),
            esc_html__('Review updates', 'site-add-on-watchdog'),
            esc_html__('You are receiving this update from Site Add-on Watchdog.', 'site-add-on-watchdog')
        );
    }

    private function slackRiskSection(Risk $risk): string
    {
        $lines = [
            sprintf('*%s*', $this->escapeSlack($risk->pluginName)),
            sprintf(
                '• %s %s',
                __('Current version', 'site-add-on-watchdog'),
                $this->escapeSlack($risk->localVersion)
            ),
            sprintf(
                '• %s %s',
                __('Directory version', 'site-add-on-watchdog'),
                $this->escapeSlack($risk->remoteVersion ?? __('N/A', 'site-add-on-watchdog'))
            ),
        ];

        foreach ($risk->reasons as $reason) {
            $lines[] = '• ' . $this->escapeSlack($reason);
        }

        foreach ($this->vulnerabilities($risk) as $vulnerability) {
            $severity = empty($vulnerability['severity_label']) ? '' : $this->slackSeverity(
                (string) ($vulnerability['severity'] ?? ''),
                (string) $vulnerability['severity_label']
            );
            $line = $this->vulnerabilityLine($vulnerability, $severity);
            if ($line !== '') {
                $lines[] = '• ' . $this->escapeSlack($line);
            }
        }

        return $this->truncateSlack(implode("\n", $lines));
    }

    /**
     * Slack reads these characters as markup. Vulnerability titles often hold
     * one, for example "Example Plugin < 2.1 - Stored XSS".
     */
    private function escapeSlack(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Shortens escaped text without leaving half of an escape sequence at the end.
     */
    private function truncateSlack(string $text): string
    {
        return preg_replace('/&[a-z]{0,3}…$/u', '…', $this->truncate($text, self::SLACK_SECTION_LIMIT)) ?? '';
    }

    private function slackSeverity(string $severity, string $label): string
    {
        $emoji = [
            'severe' => '🚨',
            'high' => '🔴',
            'medium' => '🟠',
            'low' => '🟢',
        ][strtolower($severity)] ?? '⚪';

        return $emoji . ' ' . $label;
    }

    /**
     * @return string[]
     */
    private function vulnerabilityLines(Risk $risk): array
    {
        return array_values(array_filter(array_map(
            fn (array $vulnerability): string => $this->vulnerabilityLine(
                $vulnerability,
                empty($vulnerability['severity_label']) ? '' : '[' . $vulnerability['severity_label'] . ']'
            ),
            $this->vulnerabilities($risk)
        )));
    }

    /**
     * @param array<string, mixed> $vulnerability
     */
    private function vulnerabilityLine(array $vulnerability, string $severity): string
    {
        $parts = [$severity];
        foreach (['title', 'cve'] as $field) {
            $parts[] = (string) ($vulnerability[$field] ?? '');
        }
        if (! empty($vulnerability['fixed_in'])) {
            /* translators: %s: plugin version number. */
            $parts[] = sprintf(__('Fixed in %s', 'site-add-on-watchdog'), $vulnerability['fixed_in']);
        }

        return implode(' - ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private function omittedText(int $count): string
    {
        if ($count < 1) {
            return '';
        }

        return sprintf(
            /* translators: %s: number of plugins. */
            _n(
                '%s more plugin is listed on the Watchdog dashboard.',
                '%s more plugins are listed on the Watchdog dashboard.',
                $count,
                'site-add-on-watchdog'
            ),
            number_format_i18n($count)
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function vulnerabilities(Risk $risk): array
    {
        $vulnerabilities = $risk->details['vulnerabilities'] ?? [];

        return is_array($vulnerabilities)
            ? array_values(array_filter($vulnerabilities, 'is_array'))
            : [];
    }

    private function severityBadge(array $vulnerability): string
    {
        if (empty($vulnerability['severity']) || empty($vulnerability['severity_label'])) {
            return '';
        }

        return sprintf(
            '<span style="%s">%s</span>',
            esc_attr($this->emailSeverityStyle((string) $vulnerability['severity'])),
            esc_html((string) $vulnerability['severity_label'])
        );
    }

    private function emailSeverityStyle(string $severity): string
    {
        $baseStyle = 'display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; '
            . 'font-weight:600; text-transform:uppercase; letter-spacing:0.04em;';
        $palette = [
            'low' => ['background' => '#e7f7ed', 'color' => '#1c5f3a'],
            'medium' => ['background' => '#fff4d6', 'color' => '#7a5a00'],
            'high' => ['background' => '#fde4df', 'color' => '#922424'],
            'severe' => ['background' => '#fbe0e6', 'color' => '#80102a'],
        ];
        $colors = $palette[$severity] ?? $palette['low'];

        return sprintf(
            '%s background:%s; color:%s;',
            $baseStyle,
            $colors['background'],
            $colors['color']
        );
    }

    private function truncate(string $text, int $limit): string
    {
        if ($limit < 2) {
            return '';
        }

        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($length <= $limit) {
            return $text;
        }

        $truncated = function_exists('mb_substr')
            ? mb_substr($text, 0, $limit - 1)
            : substr($text, 0, $limit - 1);

        return rtrim($truncated) . '…';
    }
}

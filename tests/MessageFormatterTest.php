<?php

use Brain\Monkey\Functions;
use Watchdog\Models\Risk;
use Watchdog\Notifications\MessageFormatter;
use Watchdog\Version;

class MessageFormatterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('esc_html__')->alias(static fn ($text) => $text);
        Functions\when('esc_html')->alias(static fn ($text) => $text);
        Functions\when('esc_attr')->alias(static fn ($text) => $text);
        Functions\when('esc_url')->alias(static fn ($url) => $url);
        Functions\when('_n')->alias(static fn ($one, $many, $count) => $count === 1 ? $one : $many);
        Functions\when('number_format_i18n')->alias(static fn ($number) => (string) $number);
        Functions\when('admin_url')->alias(static fn ($path = '') => 'https://example.com/wp-admin/' . ltrim($path, '/'));
    }

    public function testDiscordPayloadTruncatesContentAndDisablesMentions(): void
    {
        $formatter = new MessageFormatter();
        $payload = $formatter->discord(str_repeat('x', 2100));

        self::assertSame(['parse' => []], $payload['allowed_mentions']);
        self::assertStringEndsWith('…', $payload['content']);
        self::assertLessThanOrEqual(2002, strlen($payload['content']));
    }

    public function testMalformedVulnerabilityDetailsDoNotBreakEmailFormatting(): void
    {
        $formatter = new MessageFormatter();
        $risk = new Risk(
            'example',
            'Example Plugin',
            '1.0.0',
            '2.0.0',
            ['Update available'],
            ['vulnerabilities' => ['unexpected-string', null, ['title' => 'Valid item']]]
        );

        $message = $formatter->email([$risk]);

        self::assertStringContainsString('Example Plugin', $message);
        self::assertStringContainsString('Valid item', $message);
    }

    public function testCustomWebhookIncludesVersionedMetadata(): void
    {
        $formatter = new MessageFormatter();
        $payload = $formatter->customWebhook([], $formatter->plainText([]));

        self::assertSame(Version::NUMBER, $payload['meta']['version']);
        self::assertSame(1, $payload['meta']['schema_version']);
        self::assertSame('risk_report', $payload['meta']['event']);
        self::assertSame('12345678-1234-4123-8123-123456789abc', $payload['meta']['event_id']);
        self::assertSame(0, $payload['meta']['count']);
        self::assertSame([], $payload['risks']);
    }

    public function testTestNotificationsDoNotClaimAScanWasPerformed(): void
    {
        $formatter = new MessageFormatter();
        $text = $formatter->plainText([], true);
        $payload = $formatter->customWebhook([], $text, true);

        self::assertSame('test', $payload['meta']['event']);
        self::assertStringContainsString('No scan was performed', $payload['message']);
        self::assertStringContainsString('No scan was performed', $formatter->email([], true));
        self::assertStringContainsString('No scan was performed', $formatter->slack([], $text, true)['blocks'][1]['text']['text']);
        self::assertStringContainsString('No scan was performed', $formatter->teams([], true)['attachments'][0]['content']['body'][1]['text']);
        self::assertStringContainsString('No scan was performed', $formatter->discord($text)['content']);
    }

    public function testPlainTextListsVulnerabilities(): void
    {
        $text = (new MessageFormatter())->plainText([$this->vulnerableRisk()]);

        self::assertStringContainsString(
            '- [High] - Example < 2.1 - Stored XSS & more - CVE-2026-1234 - Fixed in 2.1',
            $text
        );
    }

    public function testSlackEscapesMarkupAndKeepsItsLimits(): void
    {
        $formatter = new MessageFormatter();
        $payload   = $formatter->slack([$this->vulnerableRisk()], $formatter->plainText([$this->vulnerableRisk()]));

        self::assertStringContainsString('Example &lt; 2.1 - Stored XSS &amp; more', $payload['blocks'][3]['text']['text']);
        self::assertStringContainsString('Example &lt; 2.1', $payload['text']);

        $long = new Risk('long', 'Long', '1.0', '2.0', [str_repeat('<', 2000)]);
        $text = $formatter->slack([$long], 'report')['blocks'][3]['text']['text'];
        self::assertLessThanOrEqual(3000, mb_strlen($text));
        self::assertMatchesRegularExpression('/&lt;…$/u', $text);

        $payload = $formatter->slack(array_fill(0, 40, $this->vulnerableRisk()), 'report');
        self::assertLessThanOrEqual(50, count($payload['blocks']));
        self::assertStringContainsString('5 more plugins', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function testTeamsPayloadIsAnAdaptiveCardBelowTheSizeLimit(): void
    {
        $vulnerabilities = array_fill(0, 30, ['title' => str_repeat('Long title ', 20)]);
        $risk    = new Risk('big', 'Big Plugin', '1.0', null, ['Reason'], ['vulnerabilities' => $vulnerabilities]);
        $payload = (new MessageFormatter())->teams(array_fill(0, 25, $risk));
        $card    = $payload['attachments'][0]['content'];

        self::assertSame('message', $payload['type']);
        self::assertSame('application/vnd.microsoft.card.adaptive', $payload['attachments'][0]['contentType']);
        self::assertSame('AdaptiveCard', $card['type']);
        self::assertSame('Action.OpenUrl', $card['actions'][0]['type']);
        self::assertStringContainsString('5 more plugins', $card['body'][count($card['body']) - 1]['text']);
        self::assertLessThan(28 * 1024, strlen(json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    private function vulnerableRisk(): Risk
    {
        return new Risk('example', 'Example', '2.0', '2.1', ['Update'], ['vulnerabilities' => [[
            'title'          => 'Example < 2.1 - Stored XSS & more',
            'cve'            => 'CVE-2026-1234',
            'fixed_in'       => '2.1',
            'severity'       => 'high',
            'severity_label' => 'High',
        ]]]);
    }
}

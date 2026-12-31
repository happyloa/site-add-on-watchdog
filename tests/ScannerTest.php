<?php

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Watchdog\Models\Risk;
use Watchdog\Repository\RiskRepository;
use Watchdog\Scanner;
use Watchdog\Services\VersionComparator;
use Watchdog\Services\WPScanClient;

class ScannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('sanitize_key')->alias(static fn ($value) => strtolower((string) $value));
    }

    public function testFailedLookupKeepsOnlyMatchingFindingsAndRefreshesDirectoryData(): void
    {
        Functions\when('get_plugins')->justReturn([
            'sample/sample.php' => ['Name' => 'Sample', 'Version' => '1.0'],
            'other/other.php' => ['Name' => 'Other', 'Version' => '2.0'],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('sanitize_text_field')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($value) => $value);
        $details = ['vulnerabilities' => [['title' => 'Known issue']]];
        Functions\when('get_option')->alias(static fn ($option) => $option === 'siteadwa_risks' ? [
            (new Risk('sample', 'Sample', '1.0', null, ['Old'], $details))->toArray(),
            (new Risk('other', 'Other', '1.0', null, ['Old'], $details))->toArray(),
        ] : []);
        Functions\when('plugins_api')->justReturn((object) ['version' => '2.0']);
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('wp_remote_get')->justReturn([]);
        Functions\when('wp_remote_retrieve_response_code')->justReturn(503);

        $scanner = new Scanner(new RiskRepository(), new VersionComparator(), new WPScanClient('key'));
        $risks = $scanner->scan();
        self::assertCount(1, $risks);
        self::assertSame('sample', $risks[0]->pluginSlug);
        self::assertSame('2.0', $risks[0]->remoteVersion);
        self::assertSame($details, $risks[0]->details);
    }

    public function testDetectsVersionAndChangelogRisks(): void
    {
        Functions\when('get_plugins')->justReturn([
            'sample/sample.php' => [
                'Name'    => 'Sample Plugin',
                'Version' => '1.0.0',
            ],
        ]);

        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static fn () => []);

        Functions\when('plugins_api')->alias(static function () {
            return (object) [
                'version'  => '1.4.0',
                'sections' => [
                    'changelog' => '<h4>Version 1.4.0</h4><p>Security update released</p><h4>Version 1.3.0</h4><p>Bug fixes</p>',
                ],
            ];
        });

        $repository = new RiskRepository();
        $wpscanClient = new class extends WPScanClient {
            /** @var array<int, array{0:string, 1:string}> */
            public array $requests = [];

            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                $this->requests[] = [$pluginSlug, $pluginVersion];

                return [];
            }
        };

        $scanner = new Scanner($repository, new VersionComparator(), $wpscanClient);
        $risks   = $scanner->scan();

        $this->assertCount(1, $risks);
        $this->assertSame('sample', $risks[0]->pluginSlug);
        $this->assertContains('An update is available in the plugin directory.', $risks[0]->reasons);
        $this->assertContains('An update is available in the plugin directory.', $risks[0]->toArray()['reasons']);
        $this->assertContains('Changelog for version 1.4.0 mentions security-related updates.', $risks[0]->reasons);
        $this->assertSame([['sample', '1.0.0']], $wpscanClient->requests);
    }

    public function testReportsASecurityFixTheSiteSkipped(): void
    {
        Functions\when('get_plugins')->justReturn([
            'sample/sample.php' => [
                'Name'    => 'Sample Plugin',
                'Version' => '1.2.0',
            ],
        ]);

        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static fn () => []);

        Functions\when('plugins_api')->alias(static function () {
            return (object) [
                'version'  => '1.4.0',
                'sections' => [
                    'changelog' => '<h4>Version 1.4.0</h4><p>Performance improvements</p>'
                        . '<h4>Version 1.3.0</h4><p>Fixed two vulnerabilities</p>'
                        . '<h4>Version 1.2.0</h4><p>Security fix applied</p>',
                ],
            ];
        });

        $repository = new RiskRepository();
        $wpscanClient = new class extends WPScanClient {
            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                return [];
            }
        };

        $scanner = new Scanner($repository, new VersionComparator(), $wpscanClient);
        $risks   = $scanner->scan();

        $this->assertCount(1, $risks);
        $this->assertSame('sample', $risks[0]->pluginSlug);
        $this->assertContains('An update is available in the plugin directory.', $risks[0]->reasons);
        $this->assertContains('Changelog for version 1.3.0 mentions security-related updates.', $risks[0]->reasons);
        $this->assertSame('1.3.0', $risks[0]->details['security_release']);
    }

    /**
     * @dataProvider changelogHeadingProvider
     */
    public function testMatchesOnlyReleasesNewerThanTheInstalledOne(string $changelog, ?string $release): void
    {
        Functions\when('get_plugins')->justReturn([
            'sample/sample.php' => ['Name' => 'Sample Plugin', 'Version' => '1.0.0'],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->justReturn([]);
        Functions\when('plugins_api')->justReturn((object) [
            'version' => '1.4.0',
            'sections' => ['changelog' => $changelog],
        ]);

        $scanner = new Scanner(new RiskRepository(), new VersionComparator(), new WPScanClient(null));
        $risks = $scanner->scan();

        self::assertCount(1, $risks);
        self::assertSame($release, $risks[0]->details['security_release'] ?? null);
    }

    public static function changelogHeadingProvider(): array
    {
        return [
            'version prefix' => ['<h4>1.5.01</h4><p>Security fix</p><h4>1.4.0</h4><p>Maintenance</p>', null],
            'version suffix' => ['<h4>11.4.0</h4><p>Security fix</p><h4>1.4.0</h4><p>Maintenance</p>', null],
            'prerelease' => ['<h4>1.4.0-beta</h4><p>Security fix</p><h4>1.4.0</h4><p>Maintenance</p>', null],
            'installed release' => ['<h4>1.4.0</h4><p>Maintenance</p><h4>1.0.0</h4><p>Security fix</p>', null],
            'older release' => ['<h4>1.4.0</h4><p>Maintenance</p><h4>0.9.0</h4><p>Security fix</p>', null],
            'date is not a version' => ['<h4>0.9.0 (1 March 2026)</h4><p>Security fix</p>', null],
            'latest release not listed' => ['<h4>1.3.0</h4><p>Security fix</p>', '1.3.0'],
            'h3 skipped entry' => ['<h3>1.4.0</h3><p>Maintenance</p><h3>1.3.0</h3><p>Security fix</p>', '1.3.0'],
            'formatted heading' => ['<h3><strong>v1.4.0</strong> (2026-09-11)</h3><p>Security fix</p>', '1.4.0'],
            'h2 heading' => ['<h2>1.4.0</h2><p>Security fix</p>', '1.4.0'],
            'security product name' => ['<h4>1.4.0</h4><p>Fixes false positives in security plugins.</p>', null],
            'security improvement' => ['<h4>1.4.0</h4><p>Improved security and privacy</p>', '1.4.0'],
            'common abbreviation' => ['<h4>1.4.0</h4><p>Fixed a stored XSS</p>', '1.4.0'],
            'plain changelog' => ['Security update for the latest release.', ''],
        ];
    }

    public function testIgnoresSecurityMentionsWhenLocalVersionIsLatest(): void
    {
        Functions\when('get_plugins')->justReturn([
            'sample/sample.php' => [
                'Name'    => 'Sample Plugin',
                'Version' => '1.4.0',
            ],
        ]);

        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static fn () => []);

        Functions\when('plugins_api')->alias(static function () {
            return (object) [
                'version'  => '1.4.0',
                'sections' => [
                    'changelog' => '<h4>Version 1.4.0</h4><p>Security update released</p>',
                ],
            ];
        });

        $repository = new RiskRepository();
        $wpscanClient = new class extends WPScanClient {
            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                return [];
            }
        };

        $scanner = new Scanner($repository, new VersionComparator(), $wpscanClient);
        $risks   = $scanner->scan();

        $this->assertCount(0, $risks);
    }

    public function testAddsSeverityToVulnerabilityDetails(): void
    {
        Functions\when('get_plugins')->justReturn([
            'sample/sample.php' => [
                'Name'    => 'Sample Plugin',
                'Version' => '1.0.0',
            ],
        ]);

        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static fn () => []);

        Functions\when('plugins_api')->alias(static function () {
            return (object) [
                'version'  => '1.2.0',
                'sections' => [
                    'changelog' => '<h4>Version 1.2.0</h4><p>Security fixes</p>',
                ],
            ];
        });

        $repository = new RiskRepository();
        $wpscanClient = new class extends WPScanClient {
            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                return [
                    [
                        'title'      => 'Critical SQL Injection',
                        'cvss_score' => '9.1',
                    ],
                    [
                        'title'      => 'Stored XSS',
                        'cvss_score' => '5.6',
                    ],
                ];
            }
        };

        $scanner = new Scanner($repository, new VersionComparator(), $wpscanClient);
        $risks   = $scanner->scan();

        $this->assertCount(1, $risks);
        $this->assertArrayHasKey('vulnerabilities', $risks[0]->details);
        $this->assertSame('severe', $risks[0]->details['vulnerabilities'][0]['severity']);
        $this->assertSame('Severe', $risks[0]->details['vulnerabilities'][0]['severity_label']);
        $this->assertSame('medium', $risks[0]->details['vulnerabilities'][1]['severity']);
        $this->assertSame('Medium', $risks[0]->details['vulnerabilities'][1]['severity_label']);
    }

    public function testOnePluginFailureDoesNotAbortRemainingScan(): void
    {
        Functions\when('get_plugins')->justReturn([
            'broken/broken.php' => ['Name' => 'Broken Plugin', 'Version' => '1.0.0'],
            'healthy/healthy.php' => ['Name' => 'Healthy Plugin', 'Version' => '1.0.0'],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static fn () => []);
        Functions\when('plugins_api')->justReturn((object) [
            'version' => '1.1.0',
            'sections' => ['changelog' => '<h4>1.1.0</h4><p>Maintenance</p>'],
        ]);

        $repository = new RiskRepository();
        $wpscanClient = new class extends WPScanClient {
            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                if ($pluginSlug === 'broken') {
                    throw new RuntimeException('Malformed provider response');
                }

                return [];
            }
        };

        $scanner = new Scanner($repository, new VersionComparator(), $wpscanClient);
        $risks = $scanner->scan();

        self::assertCount(1, $risks);
        self::assertSame('healthy', $risks[0]->pluginSlug);
    }

    public function testDirectoryFailureKeepsPriorRiskAndRetriesOnNextScan(): void
    {
        Functions\when('get_plugins')->justReturn([
            'broken/broken.php' => ['Name' => 'Broken Plugin', 'Version' => '1.0.0'],
            'healthy/healthy.php' => ['Name' => 'Healthy Plugin', 'Version' => '1.0.0'],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('sanitize_text_field')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static function (string $option) {
            if ($option === 'siteadwa_risks') {
                return [(new Risk('broken', 'Broken Plugin', '1.0.0', '1.2.0', ['Prior risk']))->toArray()];
            }

            return [];
        });

        $failure = new \stdClass();
        Functions\when('is_wp_error')->alias(static fn ($value): bool => $value === $failure);
        $requests = [];
        Functions\when('plugins_api')->alias(static function ($action, $args) use ($failure, &$requests) {
            $requests[] = $args['slug'];
            if ($args['slug'] === 'broken' && count($requests) < 3) {
                return $failure;
            }

            return (object) ['version' => '1.2.0', 'sections' => []];
        });

        $wpscanClient = new class extends WPScanClient {
            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                return [];
            }
        };
        $scanner = new Scanner(new RiskRepository(), new VersionComparator(), $wpscanClient);

        $first = $scanner->scan();
        self::assertSame(['broken', 'healthy'], array_map(static fn (Risk $risk) => $risk->pluginSlug, $first));
        self::assertSame(['Prior risk'], $first[0]->reasons);

        $second = $scanner->scan();
        self::assertSame(['broken', 'healthy', 'broken', 'healthy'], $requests);
        self::assertContains('An update is available in the plugin directory.', $second[0]->reasons);
    }

    /**
     * @dataProvider closureProvider
     */
    public function testReportsPluginsThatWordPressOrgClosed(string $body, string $reason, array $closure): void
    {
        Functions\when('get_plugins')->justReturn([
            'closed/closed.php' => ['Name' => 'Closed Plugin', 'Version' => '2.7'],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('sanitize_text_field')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->justReturn([]);
        $closedError = new class {
            public function get_error_message(): string
            {
                return 'closed';
            }
        };
        Functions\when('is_wp_error')->alias(static fn ($value): bool => $value === $closedError);
        Functions\when('plugins_api')->justReturn($closedError);
        Functions\when('wp_remote_retrieve_body')->justReturn($body);
        Functions\expect('wp_remote_get')->once()->andReturnUsing(static function (string $url): array {
            self::assertStringStartsWith('https://api.wordpress.org/plugins/info/1.2/?', $url);
            self::assertStringContainsString('request%5Bslug%5D=closed', $url);

            return [];
        });
        Actions\expectDone('site_add_on_watchdog_diagnostic')->never();

        $scanner = new Scanner(new RiskRepository(), new VersionComparator(), new WPScanClient(null));
        $risks   = $scanner->scan();

        self::assertCount(1, $risks);
        self::assertNull($risks[0]->remoteVersion);
        self::assertSame([$reason], $risks[0]->reasons);
        self::assertSame($closure, $risks[0]->details['closed']);
    }

    public static function closureProvider(): array
    {
        return [
            'security issue' => [
                '{"error":"closed","closed_date":"2021-01-30","reason":"security-issue","reason_text":"Security Issue"}',
                'WordPress.org closed this plugin on 2021-01-30. It no longer gets updates. Reason: Security Issue.',
                ['date' => '2021-01-30', 'reason' => 'security-issue', 'reason_text' => 'Security Issue'],
            ],
            'details unavailable' => [
                'not json',
                'WordPress.org closed this plugin. It no longer gets updates.',
                ['date' => '', 'reason' => '', 'reason_text' => ''],
            ],
        ];
    }

    /**
     * @dataProvider updateUriProvider
     */
    public function testSkipsTheDirectoryForPluginsUpdatedElsewhere(string $updateUri, int $expectedRisks): void
    {
        Functions\when('get_plugins')->justReturn([
            'private-tool/private-tool.php' => ['Name' => 'Tool', 'Version' => '0.1', 'UpdateURI' => $updateUri],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->justReturn([]);
        Functions\when('plugins_api')->justReturn((object) ['version' => '1.7.2', 'sections' => []]);

        $scanner = new Scanner(new RiskRepository(), new VersionComparator(), new WPScanClient(null));

        self::assertCount($expectedRisks, $scanner->scan());
    }

    public static function updateUriProvider(): array
    {
        return [
            'no header'        => ['', 1],
            'directory'        => ['https://wordpress.org/plugins/private-tool/', 1],
            'directory short'  => ['w.org/plugin/private-tool', 1],
            'vendor'           => ['https://example.com/private-tool', 0],
            'updates off'      => ['false', 0],
            'look-alike host'  => ['https://wordpress.org.example.com/private-tool', 0],
        ];
    }

    public function testCachesOnlyTheDirectoryDataItUses(): void
    {
        Functions\when('get_plugins')->justReturn(['a/a.php' => ['Name' => 'A', 'Version' => '1.0']]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->justReturn([]);
        Functions\when('plugins_api')->justReturn((object) [
            'version'  => '1.1',
            'sections' => ['changelog' => '<h4>1.1</h4>', 'description' => 'Long text'],
            'banners'  => ['low' => 'https://example.test/banner.png'],
        ]);
        $cached = null;
        Functions\when('set_transient')->alias(static function (string $key, $value) use (&$cached): bool {
            $cached = $value;

            return true;
        });

        (new Scanner(new RiskRepository(), new VersionComparator(), new WPScanClient(null)))->scan();

        self::assertEquals((object) ['version' => '1.1', 'sections' => ['changelog' => '<h4>1.1</h4>']], $cached);
    }

    public function testPluginsMissingFromTheDirectoryStillGetVulnerabilityLookups(): void
    {
        Functions\when('get_plugins')->justReturn([
            'premium/premium.php' => ['Name' => 'Premium Plugin', 'Version' => '2.0.0'],
        ]);
        Functions\when('sanitize_title')->alias(static fn ($value) => $value);
        Functions\when('__')->alias(static fn ($text) => $text);
        Functions\when('get_option')->alias(static fn () => []);

        $transients = [];
        Functions\when('get_transient')->alias(
            static function (string $key) use (&$transients) {
                return $transients[$key] ?? false;
            }
        );
        Functions\when('set_transient')->alias(
            static function (string $key, $value) use (&$transients): bool {
                $transients[$key] = $value;

                return true;
            }
        );

        $notFound = new class {
            public function get_error_message(): string
            {
                return 'Plugin not found.';
            }
        };
        Functions\when('is_wp_error')->alias(static fn ($value): bool => $value === $notFound);
        $directoryRequests = 0;
        Functions\when('plugins_api')->alias(static function () use ($notFound, &$directoryRequests) {
            $directoryRequests++;

            return $notFound;
        });
        Actions\expectDone('site_add_on_watchdog_diagnostic')->never();

        $wpscanClient = new class extends WPScanClient {
            public function __construct()
            {
            }

            public function fetchVulnerabilities(string $pluginSlug, string $pluginVersion = ''): array
            {
                return [['title' => 'SQL injection', 'cvss_score' => 9.8, 'fixed_in' => '2.1.0']];
            }
        };
        $scanner = new Scanner(new RiskRepository(), new VersionComparator(), $wpscanClient);

        $risks = $scanner->scan();

        self::assertCount(1, $risks);
        self::assertSame('premium', $risks[0]->pluginSlug);
        self::assertNull($risks[0]->remoteVersion);
        self::assertSame(['Active vulnerabilities reported by WPScan.'], $risks[0]->reasons);
        self::assertSame('severe', $risks[0]->details['vulnerabilities'][0]['severity']);

        $scanner->scan();
        self::assertSame(1, $directoryRequests, 'The missing directory entry should be cached.');
    }
}

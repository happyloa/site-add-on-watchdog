<?php

use Watchdog\AdminPage;
use Watchdog\Notifier;
use Watchdog\Plugin;
use Watchdog\Repository\RiskRepository;
use Watchdog\Repository\SettingsRepository;

class HistoryCsvTest extends TestCase
{
    /**
     * @dataProvider cellProvider
     */
    public function testCellsCannotRunAsFormulas(string $value, string $expected): void
    {
        $page = new AdminPage(
            $this->createMock(RiskRepository::class),
            $this->createMock(SettingsRepository::class),
            $this->createMock(Plugin::class),
            $this->createMock(Notifier::class)
        );
        $format = new ReflectionMethod($page, 'formatCsvRow');

        self::assertSame($expected, $format->invoke($page, [$value]));
    }

    public static function cellProvider(): array
    {
        return [
            'formula'          => ['=HYPERLINK("https://example.test")', '"\'=HYPERLINK(""https://example.test"")"'],
            'plus'             => ['+1', "'+1"],
            'at sign'          => ['@SUM(A1)', "'@SUM(A1)"],
            'plain name'       => ['Contact Form 7', 'Contact Form 7'],
            'version'          => ['1.2.3-beta', '1.2.3-beta'],
            'comma is quoted'  => ['One, Two', '"One, Two"'],
        ];
    }
}

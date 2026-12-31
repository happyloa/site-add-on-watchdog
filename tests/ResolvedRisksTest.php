<?php

use Brain\Monkey\Functions;
use Watchdog\Models\Risk;
use Watchdog\Repository\RiskRepository;

class ResolvedRisksTest extends TestCase
{
    public function testDropsRisksOfUpdatedAndDeletedPlugins(): void
    {
        $saved = null;
        $this->stubStoredRisks(['current', 'updated', 'deleted']);
        Functions\when('update_option')->alias(static function (string $option, array $value) use (&$saved): bool {
            self::assertSame('siteadwa_risks', $option);
            $saved = array_column($value, 'plugin_slug');

            return true;
        });

        (new RiskRepository())->keepInstalled(['current' => ['2.0', '1.0'], 'updated' => ['1.1']]);

        self::assertSame(['current'], $saved);
    }

    public function testDoesNotWriteWhenNothingChanged(): void
    {
        $writes = 0;
        $this->stubStoredRisks(['current']);
        Functions\when('update_option')->alias(static function () use (&$writes): bool {
            $writes++;

            return true;
        });

        (new RiskRepository())->keepInstalled(['current' => ['1.0']]);

        self::assertSame(0, $writes);
    }

    /**
     * @param string[] $slugs
     */
    private function stubStoredRisks(array $slugs): void
    {
        $risks = array_map(
            static fn (string $slug): array => (new Risk($slug, $slug, '1.0', '1.1', ['Update']))->toArray(),
            $slugs
        );
        Functions\when('get_option')->alias(
            static fn (string $option, $default = false) => $option === 'siteadwa_risks' ? $risks : $default
        );
    }
}

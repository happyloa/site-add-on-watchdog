<?php

use Watchdog\Services\OptionLock;

class OptionLockTest extends TestCase
{
    private const OPTION = 'siteadwa_test_lock';

    private FakeOptionsTable $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = new FakeOptionsTable();
        $GLOBALS['wpdb'] = $this->database;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    public function testOnlyOneHolderAtATime(): void
    {
        $lock  = new OptionLock(self::OPTION, 0.0);
        $token = $lock->acquire();

        self::assertIsString($token);
        self::assertNull($lock->acquire());

        $lock->release($token);
        self::assertIsString($lock->acquire());
    }

    public function testTakesOverALockLeftByACrashedProcess(): void
    {
        $this->database->rows[self::OPTION] = (time() - 1) . ':crashed';

        self::assertIsString((new OptionLock(self::OPTION, 0.0))->acquire());
    }

    public function testReleaseLeavesALockAnotherProcessTookOver(): void
    {
        $lock  = new OptionLock(self::OPTION, 0.0);
        $token = (string) $lock->acquire();
        $this->database->rows[self::OPTION] = 'taken over';

        $lock->release($token);

        self::assertSame('taken over', $this->database->rows[self::OPTION]);
    }

    public function testGivesUpAtOnceWhenTheDatabaseFails(): void
    {
        $this->database->failing = true;
        $startedAt = microtime(true);

        self::assertNull((new OptionLock(self::OPTION))->acquire());
        self::assertLessThan(1.0, microtime(true) - $startedAt);
    }
}

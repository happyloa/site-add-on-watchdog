<?php

use Brain\Monkey\Functions;
use Watchdog\Services\NotificationQueue;
use Watchdog\Services\OptionLock;
use Watchdog\Version;

class NotificationQueueTest extends TestCase
{
    private const QUEUE_OPTION  = Version::PREFIX . '_notification_queue';
    private const FAILED_OPTION = Version::PREFIX . '_failed_notification';

    private FakeOptionsTable $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database  = new FakeOptionsTable();
        $GLOBALS['wpdb'] = $this->database;

        Functions\when('maybe_serialize')->alias(static fn ($value): string => serialize($value));
        Functions\when('maybe_unserialize')->alias(static fn (string $value) => unserialize($value));
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('get_option')->alias(
            fn (string $name, $default = false) => $this->storedOption($name) ?? $default
        );
        Functions\when('update_option')->alias(function (string $name, $value): bool {
            $this->database->rows[$name] = serialize($value);

            return true;
        });
        Functions\when('delete_option')->alias(function (string $name): bool {
            $existed = isset($this->database->rows[$name]);
            unset($this->database->rows[$name]);

            return $existed;
        });
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    public function testPermanentFailureRemovesJobAndRecordsMetadata(): void
    {
        $now = time();
        update_option(self::QUEUE_OPTION, [[
            'channel'         => 'email',
            'description'     => 'Example notification',
            'payload'         => ['foo' => 'bar'],
            'attempts'        => 4,
            'next_attempt_at' => $now - 10,
        ]]);

        $result = $this->createQueue()->process(static fn () => 'delivery failed');

        self::assertSame(['processed' => 1, 'succeeded' => 0], $result);
        self::assertSame([], $this->storedOption(self::QUEUE_OPTION));
        $failed = $this->storedOption(self::FAILED_OPTION);
        self::assertSame('email', $failed['channel']);
        self::assertSame('Example notification', $failed['description']);
        self::assertSame(['foo' => 'bar'], $failed['payload']);
        self::assertSame('delivery failed', $failed['last_error']);
        self::assertSame(5, $failed['attempts']);
        self::assertGreaterThanOrEqual($now, $failed['failed_at']);
        self::assertLessThanOrEqual($now + 2, $failed['failed_at']);
    }

    public function testFailedJobWaitsForItsNextAttempt(): void
    {
        $now   = time();
        $queue = $this->createQueue();
        $queue->enqueue([$this->job('report')]);

        $result = $queue->process(static fn () => 'delivery failed');

        self::assertSame(['processed' => 1, 'succeeded' => 0], $result);
        self::assertCount(1, $this->storedOption(self::QUEUE_OPTION));
        self::assertSame(1, $this->storedOption(self::QUEUE_OPTION)[0]['attempts']);
        self::assertGreaterThanOrEqual($now + 300, $this->storedOption(self::QUEUE_OPTION)[0]['next_attempt_at']);
        self::assertLessThanOrEqual($now + 302, $this->storedOption(self::QUEUE_OPTION)[0]['next_attempt_at']);
    }

    public function testAJobBeingSentIsHiddenFromOtherProcesses(): void
    {
        $queue = $this->createQueue();
        $queue->enqueue([$this->job('report')]);
        $other = null;

        $queue->process(function () use (&$other): bool {
            $other = $this->createQueue()->process(static fn (): bool => true);

            return true;
        });

        self::assertSame(['processed' => 0, 'succeeded' => 0], $other);
        self::assertSame([], $this->storedOption(self::QUEUE_OPTION));
    }

    public function testKeepsAJobAddedWhileAnotherIsBeingSent(): void
    {
        $queue = $this->createQueue();
        $queue->enqueue([$this->job('first')]);

        $queue->process(function (array $job): bool {
            if ($job['description'] === 'first') {
                $this->createQueue()->enqueue([['next_attempt_at' => time() + 100] + $this->job('second')]);
            }

            return true;
        });

        self::assertSame(['second'], array_column($this->storedOption(self::QUEUE_OPTION), 'description'));
    }

    public function testIgnoresAnOldQueueInTheObjectCache(): void
    {
        $this->createQueue()->enqueue([$this->job('first')]);
        Functions\when('get_option')->justReturn([]);

        $this->createQueue()->enqueue([$this->job('second')]);

        self::assertSame(
            ['first', 'second'],
            array_column($this->storedOption(self::QUEUE_OPTION), 'description')
        );
    }

    public function testMovesTheQueueFromBeforeTheRenameOnlyOnce(): void
    {
        update_option('wp_watchdog_notification_queue', [$this->job('old alert')]);
        $sent   = 0;
        $sender = static function () use (&$sent): bool {
            // Fail instead of looping forever if the old queue comes back.
            self::assertSame(1, ++$sent);

            return true;
        };

        $this->createQueue()->process($sender);
        $this->createQueue()->process($sender);

        self::assertSame(1, $sent);
        self::assertSame([], $this->storedOption(self::QUEUE_OPTION));
        self::assertNull($this->storedOption('wp_watchdog_notification_queue'));
    }

    public function testWithoutTheLockJobsAreStoredButNotSent(): void
    {
        $lock = $this->createMock(OptionLock::class);
        $lock->method('acquire')->willReturn(null);
        $lock->expects(self::never())->method('release');
        $queue = new NotificationQueue($lock);

        $queue->enqueue([$this->job('report')]);
        $result = $queue->process(static fn () => self::fail('A job was sent without the lock.'));

        self::assertSame(['processed' => 0, 'succeeded' => 0], $result);
        self::assertCount(1, $this->storedOption(self::QUEUE_OPTION));
    }

    public function testRequeuesAFailedJobOnlyOnce(): void
    {
        update_option(self::FAILED_OPTION, $this->job('report') + ['last_error' => 'x', 'failed_at' => 1]);
        $queue = $this->createQueue();

        self::assertTrue($queue->requeueLastFailed());
        self::assertFalse($queue->requeueLastFailed());
        self::assertCount(1, $this->storedOption(self::QUEUE_OPTION));
    }

    private function storedOption(string $name): mixed
    {
        return isset($this->database->rows[$name]) ? unserialize($this->database->rows[$name]) : null;
    }

    private function createQueue(): NotificationQueue
    {
        $lock = $this->createMock(OptionLock::class);
        $lock->method('acquire')->willReturn('token');
        $lock->expects(self::atLeastOnce())->method('release')->with('token');

        return new NotificationQueue($lock);
    }

    /**
     * @return array<string, mixed>
     */
    private function job(string $description): array
    {
        return [
            'channel'     => 'webhook',
            'description' => $description,
            'payload'     => ['foo' => 'bar'],
        ];
    }
}

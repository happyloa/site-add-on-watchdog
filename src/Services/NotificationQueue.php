<?php

namespace Watchdog\Services;

use Watchdog\Repository\MigratesLegacyOptions;
use Watchdog\Version;

class NotificationQueue
{
    use MigratesLegacyOptions;

    private const PREFIX = Version::PREFIX;
    private const QUEUE_OPTION  = self::PREFIX . '_notification_queue';
    private const FAILED_OPTION = self::PREFIX . '_failed_notification';

    private const LOCK_OPTION = self::PREFIX . '_notification_queue_lock';

    private const LEGACY_QUEUE_OPTION  = 'wp_watchdog_notification_queue';
    private const LEGACY_FAILED_OPTION = 'wp_watchdog_failed_notification';

    private const BASE_DELAY = 300;
    private const MAX_DELAY  = 21600;
    private const MAX_ATTEMPTS = 5;

    /**
     * How long a job stays hidden from other processes while it is being sent.
     * Longer than the slowest transport (PHPMailer can wait five minutes). A job
     * whose process died is sent again after this time.
     */
    private const SENDING_TIME = 900;

    private readonly OptionLock $lock;

    public function __construct(?OptionLock $lock = null)
    {
        $this->lock = $lock ?? new OptionLock(self::LOCK_OPTION);
    }

    /**
     * @param array<int, array<string, mixed>> $jobs
     */
    public function enqueue(array $jobs): void
    {
        $now        = time();
        $normalized = array_filter(array_map(
            fn (array $job): ?array => $this->normalizeJob($job, $now),
            $jobs
        ));

        $this->updateQueue(static fn (array $queue): array => array_merge($queue, $normalized));
    }

    /**
     * Sends the due jobs one at a time. The lock is held only while a job is
     * claimed or settled, never while it is being sent, so a slow destination
     * does not block other requests.
     *
     * @param callable(array): (bool|string) $sender
     *
     * @return array{processed:int,succeeded:int}
     */
    public function process(callable $sender): array
    {
        $now       = time();
        $processed = 0;
        $succeeded = 0;

        while (($job = $this->claimDueJob($now)) !== null) {
            $processed++;
            $result = $sender($job);

            if ($result === true) {
                $this->settleJob($job['id']);
                $succeeded++;
                continue;
            }

            $failedJob = $this->markFailedJob($job, $result, $now);
            if (! $failedJob['should_retry']) {
                $this->settleJob($job['id']);
                $this->recordFailure($failedJob, $now);
                continue;
            }

            $this->settleJob($job['id'], $failedJob);
        }

        return [
            'processed' => $processed,
            'succeeded' => $succeeded,
        ];
    }

    public function getLastFailed(): ?array
    {
        $stored = $this->getOptionWithLegacy(self::FAILED_OPTION, self::LEGACY_FAILED_OPTION, []);
        if (! is_array($stored)) {
            return null;
        }

        $failed = [
            'channel'      => isset($stored['channel']) ? (string) $stored['channel'] : '',
            'description'  => isset($stored['description']) ? (string) $stored['description'] : '',
            'payload'      => isset($stored['payload']) && is_array($stored['payload']) ? $stored['payload'] : [],
            'last_error'   => isset($stored['last_error']) ? (string) $stored['last_error'] : '',
            'failed_at'    => isset($stored['failed_at']) ? (int) $stored['failed_at'] : time(),
            'attempts'     => isset($stored['attempts']) ? (int) $stored['attempts'] : 0,
        ];

        if ($failed['channel'] === '') {
            return null;
        }

        return $failed;
    }

    public function requeueLastFailed(): bool
    {
        $requeued = false;

        $this->updateQueue(function (array $queue) use (&$requeued): array {
            $failed = $this->getLastFailed();
            if ($failed === null) {
                return $queue;
            }

            $now = time();
            $job = $this->normalizeJob([
                'channel'         => $failed['channel'],
                'description'     => $failed['description'],
                'payload'         => $failed['payload'],
                'attempts'        => 0,
                'next_attempt_at' => $now,
            ], $now);
            // Only one request can delete the row, so a double click queues the job once.
            if ($job === null || ! delete_option(self::FAILED_OPTION)) {
                return $queue;
            }

            $requeued = true;
            $queue[]  = $job;

            return $queue;
        });

        return $requeued;
    }

    /**
     * @return array{length:int,next_attempt_at:?int}
     */
    public function getQueueStatus(): array
    {
        $queue = $this->loadQueue();
        $nextAttemptAt = null;

        foreach ($queue as $job) {
            $jobNextAttemptAt = isset($job['next_attempt_at']) ? (int) $job['next_attempt_at'] : null;
            if ($jobNextAttemptAt === null) {
                continue;
            }

            if ($nextAttemptAt === null || $jobNextAttemptAt < $nextAttemptAt) {
                $nextAttemptAt = $jobNextAttemptAt;
            }
        }

        return [
            'length' => count($queue),
            'next_attempt_at' => $nextAttemptAt,
        ];
    }

    /**
     * Takes the next due job and hides it from other processes while it is sent.
     *
     * @return array<string, mixed>|null
     */
    private function claimDueJob(int $now): ?array
    {
        $claimed = null;

        $this->updateQueue(static function (array $queue) use ($now, &$claimed): array {
            foreach ($queue as $index => $job) {
                if ($job['next_attempt_at'] > $now) {
                    continue;
                }

                $claimed = $job;
                $queue[$index]['next_attempt_at'] = time() + self::SENDING_TIME;
                break;
            }

            return $queue;
        }, true);

        return $claimed;
    }

    /**
     * Removes a finished job, or stores its next attempt.
     *
     * @param array<string, mixed>|null $retry
     */
    private function settleJob(string $id, ?array $retry = null): void
    {
        $this->updateQueue(static function (array $queue) use ($id, $retry): array {
            foreach ($queue as $index => $job) {
                if ($job['id'] !== $id) {
                    continue;
                }

                if ($retry === null) {
                    unset($queue[$index]);
                } else {
                    $queue[$index] = $retry;
                }
                break;
            }

            return $queue;
        });
    }

    /**
     * Applies one change to the current queue. Without the lock, claiming a job
     * is skipped until the next run because it could send twice. Other changes
     * still go ahead: a possible clash is better than a lost alert.
     *
     * Reads and writes the row directly. With a shared object cache, a request
     * that only reads the queue can put an old value back in the cache, and
     * get_option() would return it here even though this process has the lock.
     *
     * @param callable(array<int, array<string, mixed>>): array<int, array<string, mixed>> $change
     */
    private function updateQueue(callable $change, bool $requireLock = false): void
    {
        $token = $this->lock->acquire();
        if ($token === null && $requireLock) {
            return;
        }

        try {
            $stored = $this->readQueueRow();
            $queue  = $change($stored === null
                ? $this->loadQueue()
                : $this->normalizeQueue(maybe_unserialize($stored)));
            $value  = maybe_serialize(array_values($queue));
            if ($value !== $stored) {
                $this->writeQueueRow($value);
            }

            wp_cache_delete(self::QUEUE_OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
        } finally {
            if ($token !== null) {
                $this->lock->release($token);
            }
        }
    }

    private function readQueueRow(): ?string
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The option cache can hold an old queue.
        return $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::QUEUE_OPTION
        ));
    }

    private function writeQueueRow(string $value): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The option cache can hold an old queue.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
            ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            self::QUEUE_OPTION,
            $value
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadQueue(): array
    {
        return $this->normalizeQueue(
            $this->getOptionWithLegacy(self::QUEUE_OPTION, self::LEGACY_QUEUE_OPTION, [])
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeQueue(mixed $stored): array
    {
        if (! is_array($stored)) {
            return [];
        }

        $queue = [];

        foreach ($stored as $job) {
            if (! is_array($job)) {
                continue;
            }

            $normalized = $this->normalizeJob($job, time(), true);
            if ($normalized !== null) {
                $queue[] = $normalized;
            }
        }

        return array_values($queue);
    }

    /**
     * @param array<string, mixed> $job
     */
    private function normalizeJob(array $job, int $now, bool $trusted = false): ?array
    {
        $channel = isset($job['channel']) ? (string) $job['channel'] : '';
        $payload = isset($job['payload']) && is_array($job['payload']) ? $job['payload'] : [];
        $description = isset($job['description']) ? (string) $job['description'] : '';

        if ($channel === '' || $payload === []) {
            return null;
        }

        $attempts = isset($job['attempts']) ? (int) $job['attempts'] : 0;
        $attempts = max(0, $attempts);
        if ($attempts > self::MAX_ATTEMPTS) {
            $attempts = self::MAX_ATTEMPTS;
        }

        $nextAttempt = isset($job['next_attempt_at']) ? (int) $job['next_attempt_at'] : $now;
        if ($nextAttempt <= 0) {
            $nextAttempt = $now;
        }

        $id = isset($job['id']) && $trusted ? (string) $job['id'] : $this->generateId();

        return [
            'id'              => $id,
            'channel'         => $channel,
            'description'     => $description,
            'payload'         => $payload,
            'attempts'        => $attempts,
            'next_attempt_at' => $nextAttempt,
            'last_error'      => isset($job['last_error']) ? (string) $job['last_error'] : '',
        ];
    }

    private function markFailedJob(array $job, string $reason, int $now): array
    {
        $job['attempts'] = min(self::MAX_ATTEMPTS, (int) ($job['attempts'] ?? 0) + 1);
        $job['last_error'] = $reason;
        // Flag to avoid rescheduling when the job has permanently failed.
        $job['should_retry'] = $job['attempts'] < self::MAX_ATTEMPTS;

        $delay = $this->calculateDelay($job['attempts']);
        $job['next_attempt_at'] = $now + $delay;

        return $job;
    }

    public function recordFailure(array $job, int $failedAt): void
    {
        $payload = [
            'channel'     => (string) ($job['channel'] ?? ''),
            'description' => (string) ($job['description'] ?? ''),
            'payload'     => isset($job['payload']) && is_array($job['payload']) ? $job['payload'] : [],
            'last_error'  => (string) ($job['last_error'] ?? ''),
            'failed_at'   => $failedAt,
            'attempts'    => (int) ($job['attempts'] ?? 0),
        ];

        if ($payload['channel'] === '') {
            return;
        }

        update_option(self::FAILED_OPTION, $payload, false);
    }

    private function calculateDelay(int $attempts): int
    {
        if ($attempts <= 0) {
            return self::BASE_DELAY;
        }

        $delay = self::BASE_DELAY * (2 ** ($attempts - 1));

        return (int) min(self::MAX_DELAY, $delay);
    }

    private function generateId(): string
    {
        return uniqid(self::PREFIX . '-', true);
    }
}

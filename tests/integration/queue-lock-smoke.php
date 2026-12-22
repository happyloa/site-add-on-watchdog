<?php

/**
 * Run with WP-CLI in the isolated wp-env installation. Some WP-CLI processes
 * send a waiting queue while others add to it or read its status at the same
 * moment. Every notification must be sent exactly once. Nothing leaves the machine.
 */

use Watchdog\Services\NotificationQueue;
use Watchdog\Version;

if (! defined('WP_CLI') || ! WP_CLI || wp_get_environment_type() !== 'local') {
    throw new RuntimeException('Run this check only in the local wp-env installation.');
}

$log   = sys_get_temp_dir() . '/watchdog-queue-smoke.log';
$queue = new NotificationQueue();
$job   = static fn (string $name): array => [
    'channel'     => 'webhook',
    'description' => $name,
    'payload'     => ['test' => true],
];

if (($args[0] ?? '') === 'worker') {
    [, $role, $name, $startAt] = $args;
    $queue->getQueueStatus(); // Fill this process's option cache, as a page load would.
    while (microtime(true) < (float) $startAt) {
        usleep(1000);
    }

    if ($role === 'add') {
        for ($number = 1; $number <= 5; $number++) {
            $queue->enqueue([$job("$name $number")]);
            usleep(30_000);
        }

        return;
    }

    if ($role === 'read') {
        // Readers take no lock and can put an old value back in a shared object cache.
        while (microtime(true) < (float) $startAt + 1.5) {
            wp_cache_flush_runtime();
            $queue->getQueueStatus();
        }

        return;
    }

    $queue->process(static function (array $job) use ($log): bool {
        file_put_contents($log, $job['description'] . "\n", FILE_APPEND | LOCK_EX);
        usleep(50_000);

        return true;
    });

    return;
}

$runWorkers = static function (array $workers, float $startAt): void {
    $processes = [];
    foreach ($workers as [$role, $name]) {
        $process = proc_open(
            ['wp', 'eval-file', __FILE__, 'worker', $role, $name, (string) $startAt],
            [1 => ['file', '/dev/null', 'w'], 2 => STDERR],
            $pipes
        );
        if (! is_resource($process)) {
            throw new RuntimeException('A worker process did not start.');
        }
        $processes[] = $process;
    }

    // Close every process before reporting, so none outlives the check.
    $exitCodes = array_map('proc_close', $processes);
    if (array_filter($exitCodes) !== []) {
        throw new RuntimeException('A worker process failed.');
    }
};

$option        = Version::PREFIX . '_notification_queue';
$originalQueue = get_option($option);
delete_option($option);
file_put_contents($log, '');

try {
    $queue->enqueue(array_map(static fn (int $number): array => $job("waiting $number"), range(1, 10)));
    $runWorkers([
        ['send', 'sender 1'],
        ['send', 'sender 2'],
        ['send', 'sender 3'],
        ['add', 'added A'],
        ['add', 'added B'],
        ['add', 'added C'],
        ['read', 'reader 1'],
        ['read', 'reader 2'],
    ], microtime(true) + 4);
    sleep(1); // Jobs added in the current second become due.
    $runWorkers([['send', 'last sender']], 0.0);

    wp_cache_flush();
    $expected   = 25;
    $sent       = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $lost       = $expected - count(array_unique($sent));
    $duplicates = count($sent) - count(array_unique($sent));
    $remaining  = count((array) get_option($option, []));
    WP_CLI::log("Queued $expected, lost $lost, repeated $duplicates, left in the queue $remaining.");
    if ($lost !== 0 || $duplicates !== 0 || $remaining !== 0) {
        throw new RuntimeException('Concurrent queue runs lost or repeated notifications.');
    }
} finally {
    unlink($log);
    if ($originalQueue === false) {
        delete_option($option);
    } else {
        update_option($option, $originalQueue, false);
    }
}

WP_CLI::success('Every notification was sent exactly once.');

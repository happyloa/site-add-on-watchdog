<?php

namespace Watchdog\Services;

/**
 * A short lock shared by every PHP process on the site, stored as one row in
 * the options table. It queries the database directly because the options API
 * caches values per process and cannot see that another process took the lock.
 */
class OptionLock
{
    private const TTL = 10;
    private const RETRY_DELAY = 20_000;

    /**
     * @param float $waitSeconds How long acquire() waits. The default is longer than the lock
     *                           lives, so a lock left behind by a crashed process is taken over.
     */
    public function __construct(
        private readonly string $option,
        private readonly float $waitSeconds = 12.0
    ) {
    }

    /**
     * @return string|null The token release() needs, or null when the lock is not available.
     */
    public function acquire(): ?string
    {
        $deadline = microtime(true) + $this->waitSeconds;

        do {
            $token    = (time() + self::TTL) . ':' . bin2hex(random_bytes(8));
            $inserted = $this->insert($token);
            if ($inserted === null) {
                return null;
            }

            if ($inserted || $this->replaceExpired($token)) {
                return $token;
            }

            usleep(self::RETRY_DELAY);
        } while (microtime(true) < $deadline);

        return null;
    }

    /**
     * Deletes the lock only while it still holds this token, so a process that
     * ran past the lifetime cannot release a lock another process now holds.
     */
    public function release(string $token): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the option cache.
        $wpdb->delete($wpdb->options, ['option_name' => $this->option, 'option_value' => $token]);
    }

    /**
     * @return bool|null Whether the row was added, or null when the query failed.
     */
    private function insert(string $token): ?bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the option cache.
        $rows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $this->option,
            $token
        ));

        return $rows === false ? null : $rows === 1;
    }

    /**
     * Compares the old value again in the update, so only one of the processes
     * that see the same expired lock can take it over.
     */
    private function replaceExpired(string $token): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the option cache.
        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $this->option
        ));

        // The token starts with its expiry time.
        if (! is_string($current) || (int) $current > time()) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the option cache.
        return $wpdb->update(
            $wpdb->options,
            ['option_value' => $token],
            ['option_name' => $this->option, 'option_value' => $current]
        ) === 1;
    }
}

<?php

namespace Watchdog\Repository;

/**
 * Reads an option and, when it is still unset, moves over the value saved
 * under the option name used before the plugin was renamed. An empty value
 * counts as set. Otherwise the old value would return after every clean-up.
 */
trait MigratesLegacyOptions
{
    private function getOptionWithLegacy(string $option, string $legacyOption, mixed $default): mixed
    {
        $value = get_option($option, null);
        if ($value !== null) {
            return $value;
        }

        $legacyValue = get_option($legacyOption, $default);
        if ($legacyValue !== $default) {
            if (update_option($option, $legacyValue, false)) {
                delete_option($legacyOption);
            }

            return $legacyValue;
        }

        return $default;
    }
}

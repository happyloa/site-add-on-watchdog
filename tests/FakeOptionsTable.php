<?php

/**
 * Stands in for $wpdb with only the options table queries the plugin runs.
 */
final class FakeOptionsTable
{
    public string $options = 'wp_options';
    public bool $failing = false;

    /** @var array<string, string> */
    public array $rows = [];

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    public function prepare(string $query, string ...$values): array
    {
        return [$query, $values];
    }

    /**
     * @param array{0: string, 1: array<int, string>} $prepared
     */
    public function query(array $prepared): int|false
    {
        [$query, [$name, $value]] = $prepared;
        if ($this->failing) {
            return false;
        }
        if (str_starts_with($query, 'INSERT IGNORE') && isset($this->rows[$name])) {
            return 0;
        }
        $this->rows[$name] = $value;

        return 1;
    }

    /**
     * @param array{0: string, 1: array<int, string>} $prepared
     */
    public function get_var(array $prepared): ?string
    {
        return $this->rows[$prepared[1][0]] ?? null;
    }

    /**
     * @param array<string, string> $data
     * @param array<string, string> $where
     */
    public function update(string $table, array $data, array $where): int
    {
        if (($this->rows[$where['option_name']] ?? null) !== $where['option_value']) {
            return 0;
        }
        $this->rows[$where['option_name']] = $data['option_value'];

        return 1;
    }

    /**
     * @param array<string, string> $where
     */
    public function delete(string $table, array $where): int
    {
        if (($this->rows[$where['option_name']] ?? null) !== $where['option_value']) {
            return 0;
        }
        unset($this->rows[$where['option_name']]);

        return 1;
    }
}

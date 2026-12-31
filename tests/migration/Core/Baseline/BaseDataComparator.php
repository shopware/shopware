<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\Baseline;

use Shopware\Core\Framework\Migration\Baseline\BaselineDumper;

/**
 * @internal
 *
 * Compares the content of two databases without caring which random ids were generated.
 *
 * An id is described by the rows it occurs in ("colour refinement"): in every round the colour of an id is
 * derived from the rows that contain it, with all ids in those rows replaced by their colour of the round before.
 * Two databases have the same content if their rows are equal after replacing every id by its colour.
 */
final class BaseDataComparator
{
    private const ROUNDS = 6;

    private const ID = '/^0x([0-9a-f]{32})$/D';

    private const EMBEDDED_ID = '/(?<![0-9a-f])([0-9a-f]{32})(?![0-9a-f])/';

    /**
     * Values that legitimately differ between two installations
     */
    private const IGNORED_COLUMNS = [
        '*' => ['created_at'],
        'sales_channel' => ['access_key'],
        'app_config' => ['value'],
        // Known deviation: sample data for the preview of a mail template. It is not seeded, the column is removed with 6.8.
        'mail_template_type' => ['template_data'],
    ];

    /**
     * @param array<string, list<array<string, mixed>>> $expected the rows of all tables, as returned by BaselineDumper::dumpData()
     * @param array<string, list<array<string, mixed>>> $actual
     *
     * @see BaselineDumper::dumpData()
     *
     * @return list<string> a description of every table whose content differs
     */
    public static function compare(array $expected, array $actual): array
    {
        $expected = self::prepare($expected);
        $actual = self::prepare($actual);

        $expectedIds = self::collectIds($expected);
        $actualIds = self::collectIds($actual);

        // an id that exists in both databases is not random, e.g. the id of the system language
        $fixedIds = array_intersect_key($expectedIds, $actualIds);
        // a hex value that is not the id of a row, but part of both databases, is a constant
        $constants = array_intersect_key(
            array_diff_key(self::collectEmbeddedIds($expected), $expectedIds),
            array_diff_key(self::collectEmbeddedIds($actual), $actualIds),
        );

        // A single different value changes the colour of every id that is connected to its row. So the values are
        // compared first, without looking at which row references which, to report the cause and not its effects.
        $differences = self::diff(
            'Different values in',
            self::fingerprint($expected, $expectedIds, $fixedIds, $constants, 0),
            self::fingerprint($actual, $actualIds, $fixedIds, $constants, 0),
        );

        return $differences !== [] ? $differences : self::diff(
            'Different references in',
            self::fingerprint($expected, $expectedIds, $fixedIds, $constants, self::ROUNDS),
            self::fingerprint($actual, $actualIds, $fixedIds, $constants, self::ROUNDS),
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $first the rows of all tables, as returned by BaselineDumper::dumpData()
     * @param array<string, list<array<string, mixed>>> $second
     *
     * @return list<string> the ids which are used in both databases
     */
    public static function sharedIds(array $first, array $second): array
    {
        return array_map(strval(...), array_keys(array_intersect_key(self::collectIds($first), self::collectIds($second))));
    }

    /**
     * @param array<string, list<string>> $expectedRows
     * @param array<string, list<string>> $actualRows
     *
     * @return list<string>
     */
    private static function diff(string $kind, array $expectedRows, array $actualRows): array
    {
        $differences = [];
        $tables = array_unique([...array_keys($expectedRows), ...array_keys($actualRows)]);
        sort($tables);

        foreach ($tables as $table) {
            $expectedTable = $expectedRows[$table] ?? [];
            $actualTable = $actualRows[$table] ?? [];
            if ($expectedTable === $actualTable) {
                continue;
            }

            $missing = self::subtract($expectedTable, $actualTable);
            $unexpected = self::subtract($actualTable, $expectedTable);

            $differences[] = \sprintf(
                "%s %s: %d rows expected, %d rows found, %d rows are missing and %d are unexpected.\n  missing: %s\n  unexpected: %s",
                $kind,
                $table,
                \count($expectedTable),
                \count($actualTable),
                \count($missing),
                \count($unexpected),
                mb_substr($missing[0] ?? '-', 0, 1000),
                mb_substr($unexpected[0] ?? '-', 0, 1000),
            );
        }

        return $differences;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $data
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function prepare(array $data): array
    {
        foreach ($data as $table => $rows) {
            $ignored = array_flip([...self::IGNORED_COLUMNS['*'], ...(self::IGNORED_COLUMNS[$table] ?? [])]);

            foreach ($rows as $index => $row) {
                // Migrations only change a row if nobody has changed it before and read that from this column,
                // so it has to be set for the same rows. When it was set differs between two installations.
                if (isset($row['updated_at'])) {
                    $row['updated_at'] = '#set';
                }

                $data[$table][$index] = array_diff_key($row, $ignored);
            }
        }

        foreach ($data['flow_sequence'] ?? [] as $row) {
            $config = $row['config'] ?? null;
            // Known deviation: the migrations store ids of mail template types that do not exist. The seeder references the existing type.
            if ($config instanceof \stdClass) {
                unset($config->mailTemplateTypeId);
            }
        }

        foreach ($data['flow_template'] ?? [] as $row) {
            $config = $row['config'] ?? null;
            $sequences = $config instanceof \stdClass && \is_array($config->sequences ?? null) ? $config->sequences : [];

            // Known deviation: the ids of the sequences of a template only have to be unique inside of the template, the migrations reuse two of them.
            foreach ($sequences as $sequence) {
                if ($sequence instanceof \stdClass) {
                    $sequence->id = '#local';
                    $sequence->parentId = ($sequence->parentId ?? null) === null ? null : '#local';
                }
            }
        }

        return $data;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $data
     *
     * @return array<string, true> the ids of all rows, indexed by the id
     */
    private static function collectIds(array $data): array
    {
        $ids = [];
        foreach ($data as $rows) {
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    if (\is_string($value) && preg_match(self::ID, $value, $match)) {
                        $ids[$match[1]] = true;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $data
     *
     * @return array<string, true> the hex values that look like an id and are part of a text or a JSON document
     */
    private static function collectEmbeddedIds(array $data): array
    {
        $ids = [];
        foreach ($data as $rows) {
            foreach ($rows as $row) {
                foreach (self::flatten($row) as $string) {
                    if (!preg_match(self::ID, $string) && preg_match_all(self::EMBEDDED_ID, $string, $matches)) {
                        $ids += array_fill_keys($matches[1], true);
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * @return list<string> all strings of a value, including the keys of a JSON document
     */
    private static function flatten(mixed $value): array
    {
        if (\is_string($value)) {
            return [$value];
        }

        if (!\is_array($value) && !$value instanceof \stdClass) {
            return [];
        }

        $strings = [];
        foreach ((array) $value as $key => $item) {
            $strings = [...$strings, (string) $key, ...self::flatten($item)];
        }

        return $strings;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $data
     * @param array<string, true> $ids
     * @param array<string, true> $fixedIds
     * @param array<string, true> $constants
     *
     * @return array<string, list<string>> the sorted rows of every table with all ids replaced by their colour
     */
    private static function fingerprint(array $data, array $ids, array $fixedIds, array $constants, int $rounds): array
    {
        $colours = [];
        foreach (array_keys($ids) as $id) {
            $colours[$id] = isset($fixedIds[$id]) ? 'fixed-' . $id : 'random';
        }

        $occurrences = [];
        foreach ($data as $table => $rows) {
            foreach ($rows as $index => $row) {
                foreach (self::flatten($row) as $string) {
                    if (preg_match(self::ID, $string, $match)) {
                        $occurrences[$match[1]][$table . '#' . $index] = [$table, $index];
                    } elseif (preg_match_all(self::EMBEDDED_ID, $string, $matches)) {
                        foreach ($matches[1] as $id) {
                            if (isset($ids[$id])) {
                                $occurrences[$id][$table . '#' . $index] = [$table, $index];
                            }
                        }
                    }
                }
            }
        }

        for ($round = 0; $round < $rounds; ++$round) {
            $rows = self::encode($data, $colours, $constants);

            foreach ($occurrences as $id => $rowsOfId) {
                if (isset($fixedIds[$id])) {
                    continue;
                }

                $neighbourhood = [];
                foreach ($rowsOfId as [$table, $index]) {
                    $neighbourhood[] = $table . $rows[$table][$index];
                }
                sort($neighbourhood);

                $colours[$id] = substr(hash('xxh128', implode("\n", $neighbourhood)), 0, 16);
            }
        }

        $rows = self::encode($data, $colours, $constants);
        foreach ($rows as &$tableRows) {
            sort($tableRows);
        }
        unset($tableRows);

        return $rows;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $data
     * @param array<string, string> $colours
     * @param array<string, true> $constants
     *
     * @return array<string, list<string>>
     */
    private static function encode(array $data, array $colours, array $constants): array
    {
        $encoded = [];
        foreach ($data as $table => $rows) {
            $encoded[$table] = [];
            foreach ($rows as $row) {
                $encoded[$table][] = json_encode(self::normalize((object) $row, $colours, $constants), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            }
        }

        return $encoded;
    }

    /**
     * @param array<string, string> $colours
     * @param array<string, true> $constants
     */
    private static function normalize(mixed $value, array $colours, array $constants): mixed
    {
        if (\is_string($value)) {
            if (preg_match(self::ID, $value, $match)) {
                return '#' . ($colours[$match[1]] ?? 'unknown');
            }

            return preg_replace_callback(self::EMBEDDED_ID, static fn (array $match): string => match (true) {
                isset($colours[$match[1]]) => '#' . $colours[$match[1]],
                isset($constants[$match[1]]) => $match[1],
                // a random id that does not belong to any row
                default => '#dangling',
            }, $value);
        }

        if ($value instanceof \stdClass) {
            $normalized = [];
            foreach (get_object_vars($value) as $key => $item) {
                $normalized[(string) self::normalize((string) $key, $colours, $constants)] = self::normalize($item, $colours, $constants);
            }
            ksort($normalized, \SORT_STRING);

            return (object) $normalized;
        }

        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalize($item, $colours, $constants), $value);
        }

        return $value;
    }

    /**
     * @param list<string> $rows
     * @param list<string> $subtrahend
     *
     * @return list<string> the rows that are not part of the subtrahend, taking duplicates into account
     */
    private static function subtract(array $rows, array $subtrahend): array
    {
        $counts = array_count_values($subtrahend);

        $difference = [];
        foreach ($rows as $row) {
            if (($counts[$row] ?? 0) > 0) {
                --$counts[$row];

                continue;
            }

            $difference[] = $row;
        }

        return $difference;
    }
}

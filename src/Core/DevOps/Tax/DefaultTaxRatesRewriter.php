<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\DevOps\Tax\Source\PublishedCountryRates;
use Shopware\Core\DevOps\Tax\Source\PublishedRate;
use Shopware\Core\Framework\Log\Package;

/**
 * Applies the published rates to the default tax rates dataset.
 * It maps the standard rate, current and upcoming, and never writes a reduced slot:
 * a country whose published reduced rates differ from the recorded ones is reported as unresolved instead.
 *
 * @internal
 */
#[Package('checkout')]
class DefaultTaxRatesRewriter
{
    private const UNRESOLVED = 'unresolved';
    private const STANDARD = 'standard_rate';
    private const GROUPS = [self::STANDARD, 'reduced_rate', 'reduced_rate_2'];

    /**
     * @param array<mixed> $dataset
     * @param array<string, PublishedCountryRates> $published countries without an entry stay as they are
     */
    public function rewrite(array $dataset, array $published, string $date): DefaultTaxRatesRewrite
    {
        $unresolved = $dataset[self::UNRESOLVED] ?? [];
        if (!\is_array($unresolved)) {
            throw TaxException::datasetInvalid('The "unresolved" entry is not an object.');
        }

        $rewritten = [];
        $changes = [];
        foreach ($dataset as $iso => $entry) {
            $iso = (string) $iso;
            if ($iso === self::UNRESOLVED) {
                continue;
            }

            if (!\is_array($entry)) {
                throw TaxException::datasetInvalid(\sprintf('The entry "%s" is not an object.', $iso));
            }

            $rewritten[$iso] = isset($published[$iso])
                ? $this->rewriteCountry($iso, $entry, $published[$iso], $date, $unresolved, $changes)
                : $entry;
        }

        ksort($rewritten);
        ksort($unresolved);
        $rewritten[self::UNRESOLVED] = $unresolved;

        return new DefaultTaxRatesRewrite($rewritten, $changes);
    }

    /**
     * @param array<mixed> $dataset
     */
    public function encode(array $dataset): string
    {
        if ($dataset[self::UNRESOLVED] === []) {
            $dataset[self::UNRESOLVED] = new \stdClass();
        }

        return json_encode($dataset, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param array<mixed> $entry
     * @param array<mixed> $unresolved
     * @param list<string> $changes
     *
     * @return array<mixed>
     */
    private function rewriteCountry(string $iso, array $entry, PublishedCountryRates $published, string $date, array &$unresolved, array &$changes): array
    {
        $upcoming = $this->readUpcoming($entry['upcoming'] ?? [], $iso);
        unset($entry['upcoming']);

        foreach ($upcoming as $activeFrom => $groups) {
            if ($activeFrom <= $date) {
                $entry = array_replace($entry, $groups);
                unset($upcoming[$activeFrom]);
                $changes[] = \sprintf('%s: upcoming rates of %s are current now', $iso, $activeFrom);
            }
        }

        $current = \is_int($entry[self::STANDARD] ?? null) || \is_float($entry[self::STANDARD] ?? null) ? PublishedRate::normalize($entry[self::STANDARD]) : null;
        if ($current !== $published->standard) {
            $changes[] = \sprintf('%s: standard rate %s -> %s', $iso, $current ?? 'none', $published->standard);
        }
        $entry[self::STANDARD] = $published->standard;

        if ($published->upcomingStandard !== null) {
            $upcoming = $this->replaceUpcomingStandard($iso, $upcoming, $published->upcomingStandard, $changes);
        }
        $this->classifyPublishedSets($iso, $entry, $published, $unresolved, $changes);

        return $this->orderEntry($entry, $upcoming);
    }

    /**
     * @param array<string, array<string, int|float>> $upcoming
     * @param array<string, int|float> $publishedStandard
     * @param list<string> $changes
     *
     * @return array<string, array<string, int|float>>
     */
    private function replaceUpcomingStandard(string $iso, array $upcoming, array $publishedStandard, array &$changes): array
    {
        $known = [];
        foreach ($upcoming as $activeFrom => $groups) {
            if (isset($groups[self::STANDARD])) {
                $known[$activeFrom] = $groups[self::STANDARD];
            }
            unset($upcoming[$activeFrom][self::STANDARD]);
            if ($upcoming[$activeFrom] === []) {
                unset($upcoming[$activeFrom]);
            }
        }

        foreach ($publishedStandard as $activeFrom => $rate) {
            $upcoming[$activeFrom][self::STANDARD] = $rate;
            if (($known[$activeFrom] ?? null) !== $rate) {
                $changes[] = \sprintf('%s: upcoming standard rate %s from %s added', $iso, $rate, $activeFrom);
            }
        }

        foreach ($known as $activeFrom => $rate) {
            if (($publishedStandard[$activeFrom] ?? null) !== $rate) {
                $changes[] = \sprintf('%s: upcoming standard rate %s from %s removed', $iso, $rate, $activeFrom);
            }
        }

        return $upcoming;
    }

    /**
     * @param array<mixed> $entry
     * @param array<mixed> $unresolved
     * @param list<string> $changes
     */
    private function classifyPublishedSets(string $iso, array $entry, PublishedCountryRates $published, array &$unresolved, array &$changes): void
    {
        if ($this->readRates($entry['publishedReducedRates'] ?? null, $iso . '.publishedReducedRates') === $published->reduced
            && ($this->readRates($entry['publishedParkingRates'] ?? [], $iso . '.publishedParkingRates') ?? []) === $published->parking) {
            if (isset($unresolved[$iso])) {
                unset($unresolved[$iso]);
                $changes[] = \sprintf('%s: published rates are classified again', $iso);
            }

            return;
        }

        $now = ['publishedReducedRates' => $published->reduced];
        if ($published->parking !== []) {
            $now['publishedParkingRates'] = $published->parking;
        }

        if (($unresolved[$iso] ?? null) !== $now) {
            $changes[] = \sprintf('%s: published reduced rates [%s] and parking rates [%s] need to be classified', $iso, implode(', ', $published->reduced), implode(', ', $published->parking));
        }
        $unresolved[$iso] = $now;
    }

    /**
     * @return list<int|float>|null null when the dataset holds no list
     */
    private function readRates(mixed $rates, string $path): ?array
    {
        if (!\is_array($rates)) {
            return null;
        }

        return PublishedRate::sort(array_values(array_map(
            fn (mixed $rate): int|float => $this->readRate($rate, $path),
            $rates
        )));
    }

    private function readRate(mixed $rate, string $path): int|float
    {
        if ((!\is_int($rate) && !\is_float($rate)) || $rate < 0 || is_nan($rate)) {
            throw TaxException::datasetInvalid(\sprintf('The rate "%s" is not a non-negative number.', $path));
        }

        return PublishedRate::normalize($rate);
    }

    /**
     * @return array<string, array<string, int|float>> 'Y-m-d' => tax group => rate, ascending
     */
    private function readUpcoming(mixed $entries, string $iso): array
    {
        if (!\is_array($entries)) {
            throw TaxException::datasetInvalid(\sprintf('The "upcoming" of "%s" is not a list.', $iso));
        }

        $upcoming = [];
        foreach ($entries as $index => $entry) {
            $path = \sprintf('%s.upcoming.%s', $iso, $index);
            $activeFrom = \is_array($entry) ? ($entry['activeFrom'] ?? null) : null;
            if (!\is_array($entry) || !\is_string($activeFrom) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $activeFrom) !== 1) {
                throw TaxException::datasetInvalid(\sprintf('The "activeFrom" of "%s" is not a date of the format Y-m-d.', $path));
            }

            $groups = [];
            foreach (self::GROUPS as $group) {
                if (isset($entry[$group])) {
                    $groups[$group] = $this->readRate($entry[$group], $path . '.' . $group);
                }
            }

            if ($groups === [] || array_diff(array_keys($entry), ['activeFrom', ...self::GROUPS]) !== []) {
                throw TaxException::datasetInvalid(\sprintf('The entry "%s" has to hold a known tax group and nothing else but "activeFrom".', $path));
            }

            $duplicates = array_intersect_key($upcoming[$activeFrom] ?? [], $groups);
            if ($duplicates !== []) {
                throw TaxException::datasetInvalid(\sprintf('The "upcoming" of "%s" holds "%s" more than once for %s.', $iso, implode('", "', array_keys($duplicates)), $activeFrom));
            }

            $upcoming[$activeFrom] = ($upcoming[$activeFrom] ?? []) + $groups;
        }

        ksort($upcoming);

        return $upcoming;
    }

    /**
     * @param array<mixed> $entry
     * @param array<string, array<string, int|float>> $upcoming
     *
     * @return array<mixed>
     */
    private function orderEntry(array $entry, array $upcoming): array
    {
        $ordered = [];
        foreach ([...self::GROUPS, 'publishedReducedRates', 'publishedParkingRates'] as $key) {
            if (\array_key_exists($key, $entry)) {
                $ordered[$key] = $entry[$key];
            }
        }

        ksort($upcoming);
        foreach ($upcoming as $activeFrom => $groups) {
            $ordered['upcoming'][] = $this->orderGroups($activeFrom, $groups);
        }

        return $ordered + $entry;
    }

    /**
     * @param array<string, int|float> $groups
     *
     * @return array<string, int|float|string>
     */
    private function orderGroups(string $activeFrom, array $groups): array
    {
        $ordered = ['activeFrom' => $activeFrom];
        foreach (self::GROUPS as $group) {
            if (isset($groups[$group])) {
                $ordered[$group] = $groups[$group];
            }
        }

        return $ordered;
    }
}

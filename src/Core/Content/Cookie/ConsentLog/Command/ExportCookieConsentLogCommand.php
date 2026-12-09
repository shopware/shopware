<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cookie\ConsentLog\Command;

use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentLogStorageInterface;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentRecord;
use Shopware\Core\Content\Cookie\CookieException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\JsonStreamer\StreamWriterInterface;
use Symfony\Component\JsonStreamer\ValueTransformer\DateTimeToStringValueTransformer;
use Symfony\Component\TypeInfo\Type;

/**
 * Streams the consent log to stdout for compliance exports, e.g.
 * `bin/console cookie:consent:export --from=2026-01-01 --to=2026-07-01 --format=csv > consents.csv`
 * With `--snapshots`, it exports the banner snapshots that these decisions refer to instead.
 *
 * @internal
 *
 * @phpstan-type SnapshotEntry array{cookie?: string|null, name?: string|null, description?: string|null, expiration?: int|null, hidden?: bool}
 * @phpstan-type SnapshotGroup array{technicalName?: string, name?: string, description?: string|null, isRequired?: bool, cookie?: string|null, expiration?: int|null, entries?: list<SnapshotEntry>|null}
 */
#[Package('framework')]
#[AsCommand(
    name: 'cookie:consent:export',
    description: 'Export the recorded cookie consent decisions, or their banner snapshots, as JSON or CSV',
)]
class ExportCookieConsentLogCommand extends Command
{
    private const FORMAT_JSON = 'json';
    private const FORMAT_CSV = 'csv';

    private const CSV_COLUMNS = ['consentId', 'createdAt', 'consentAction', 'salesChannelId', 'languageId', 'configHash', 'groupDecisions', 'acceptedCookies'];

    private const SNAPSHOT_CSV_COLUMNS = ['configHash', 'createdAt', 'groupTechnicalName', 'groupName', 'groupDescription', 'groupIsRequired', 'cookie', 'cookieName', 'cookieDescription', 'cookieExpiration', 'cookieHidden'];

    private const CSV_FLUSH_SIZE = 1000;

    private const JSON_BLOCK_SIZE = 65536;

    /**
     * @param StreamWriterInterface<array{include_null_properties?: bool, ...<string, mixed>}> $jsonWriter
     */
    public function __construct(
        private readonly CookieConsentLogStorageInterface $storage,
        private readonly StreamWriterInterface $jsonWriter,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Only decisions recorded at or after this date/time (inclusive)')]
        string $from = '1970-01-01',
        #[Option(description: 'Only decisions recorded before this date/time (exclusive), defaults to now')]
        ?string $to = null,
        #[Option(description: 'Only decisions of this sales channel id')]
        ?string $salesChannelId = null,
        #[Option(description: 'Output format: json or csv')]
        string $format = self::FORMAT_JSON,
        #[Option(description: 'Export the banner snapshots of the decisions instead of the decisions')]
        bool $snapshots = false,
    ): int {
        $errorIo = $io->getErrorStyle();

        if (!\in_array($format, [self::FORMAT_JSON, self::FORMAT_CSV], true)) {
            $errorIo->error(\sprintf('Unknown format "%s", expected "json" or "csv"', $format));

            return self::INVALID;
        }

        if ($salesChannelId !== null && !Uuid::isValid($salesChannelId)) {
            $errorIo->error(\sprintf('"%s" is not a valid sales channel id', $salesChannelId));

            return self::INVALID;
        }

        try {
            $fromDate = new \DateTimeImmutable($from);
            $toDate = new \DateTimeImmutable($to ?? 'now');
        } catch (\Exception $e) {
            $errorIo->error(\sprintf('Invalid --from or --to date: %s', $e->getMessage()));

            return self::INVALID;
        }

        $records = $this->storage->iterate($fromDate, $toDate, $salesChannelId);

        if ($snapshots && $format === self::FORMAT_CSV) {
            $this->writeCsv($io, self::SNAPSHOT_CSV_COLUMNS, $this->snapshotRows($this->snapshots($records)));
        } elseif ($snapshots) {
            $this->writeSnapshotJson($io, $this->snapshots($records));
        } elseif ($format === self::FORMAT_CSV) {
            $this->writeCsv($io, self::CSV_COLUMNS, $this->decisionRows($records));
        } else {
            $this->writeJson($io, $records);
        }

        return self::SUCCESS;
    }

    /**
     * @param iterable<CookieConsentRecord> $records
     */
    private function writeJson(OutputInterface $output, iterable $records): void
    {
        $chunks = $this->jsonWriter->write(
            $records,
            Type::iterable(Type::object(CookieConsentRecord::class), Type::int()),
            [DateTimeToStringValueTransformer::FORMAT_KEY => \DateTimeInterface::RFC3339_EXTENDED],
        );

        $block = '';
        foreach ($chunks as $chunk) {
            $block .= $chunk;
            if (\strlen($block) >= self::JSON_BLOCK_SIZE) {
                $output->write($block, false, OutputInterface::OUTPUT_RAW);
                $block = '';
            }
        }

        $output->writeln($block, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Writes `{"<configHash>": {...}}` with the stored snapshot JSON unchanged
     *
     * @param iterable<string, string|null> $snapshots
     */
    private function writeSnapshotJson(OutputInterface $output, iterable $snapshots): void
    {
        $members = [];
        foreach ($snapshots as $configHash => $snapshot) {
            $members[] = json_encode($configHash, \JSON_THROW_ON_ERROR) . ':' . ($snapshot ?? 'null');
        }

        $output->writeln('{' . implode(',', $members) . '}', OutputInterface::OUTPUT_RAW);
    }

    /**
     * @param list<string> $columns
     * @param iterable<list<bool|float|int|string|null>> $rows
     */
    private function writeCsv(OutputInterface $output, array $columns, iterable $rows): void
    {
        $buffer = fopen('php://temp', 'r+');
        \assert($buffer !== false);

        fputcsv($buffer, $columns, escape: '');

        $count = 0;
        foreach ($rows as $row) {
            fputcsv($buffer, $row, escape: '');

            if (++$count % self::CSV_FLUSH_SIZE === 0) {
                $this->flushCsv($output, $buffer);
            }
        }

        $this->flushCsv($output, $buffer);
        fclose($buffer);
    }

    /**
     * @param iterable<CookieConsentRecord> $records
     *
     * @return \Generator<list<bool|float|int|string|null>>
     */
    private function decisionRows(iterable $records): \Generator
    {
        foreach ($records as $record) {
            $data = $record->jsonSerialize();
            $data['groupDecisions'] = json_encode($data['groupDecisions'], \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT);
            $data['acceptedCookies'] = json_encode($data['acceptedCookies'], \JSON_THROW_ON_ERROR);

            yield array_map(static fn (string $column) => $data[$column], self::CSV_COLUMNS);
        }
    }

    /**
     * Loads the snapshot of every configuration hash that the records refer to, once per hash
     *
     * @param iterable<CookieConsentRecord> $records
     *
     * @return \Generator<string, string|null> the snapshot JSON by configuration hash, null if the storage has none
     */
    private function snapshots(iterable $records): \Generator
    {
        $configHashes = [];
        foreach ($records as $record) {
            $configHashes[$record->configHash] = $record->configHash;
        }

        foreach ($configHashes as $configHash) {
            $snapshot = $this->storage->getSnapshotJson($configHash);
            if ($snapshot !== null && (!json_validate($snapshot) || !str_starts_with(ltrim($snapshot), '{'))) {
                throw CookieException::invalidConsentSnapshotJson($configHash);
            }

            yield $configHash => $snapshot;
        }
    }

    /**
     * One row per cookie. A group without entries is one row with its own cookie,
     * a hash without a stored snapshot is one row with only the hash.
     *
     * @param iterable<string, string|null> $snapshots
     *
     * @return \Generator<list<bool|float|int|string|null>>
     */
    private function snapshotRows(iterable $snapshots): \Generator
    {
        foreach ($snapshots as $configHash => $json) {
            if ($json === null) {
                yield array_pad([$configHash], \count(self::SNAPSHOT_CSV_COLUMNS), null);

                continue;
            }

            /** @var array{createdAt?: string, cookieGroups?: list<SnapshotGroup>} $snapshot */
            $snapshot = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

            foreach ($snapshot['cookieGroups'] ?? [] as $group) {
                $entries = $group['entries'] ?? [];
                if ($entries === []) {
                    $entries = [['cookie' => $group['cookie'] ?? null, 'expiration' => $group['expiration'] ?? null]];
                }

                foreach ($entries as $entry) {
                    yield [
                        $configHash,
                        $snapshot['createdAt'] ?? null,
                        $group['technicalName'] ?? null,
                        $group['name'] ?? null,
                        $group['description'] ?? null,
                        (int) ($group['isRequired'] ?? false),
                        $entry['cookie'] ?? null,
                        $entry['name'] ?? null,
                        $entry['description'] ?? null,
                        $entry['expiration'] ?? null,
                        (int) ($entry['hidden'] ?? false),
                    ];
                }
            }
        }
    }

    /**
     * Written raw, so the console formatter does not change values like "<info>"
     *
     * @param resource $buffer
     */
    private function flushCsv(OutputInterface $output, $buffer): void
    {
        rewind($buffer);
        $output->write((string) stream_get_contents($buffer), false, OutputInterface::OUTPUT_RAW);
        ftruncate($buffer, 0);
        rewind($buffer);
    }
}

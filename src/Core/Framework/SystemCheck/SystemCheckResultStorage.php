<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\Check\RecordedResult;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;

/**
 * @internal
 */
#[Package('framework')]
class SystemCheckResultStorage implements CacheClearerInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<Result> $results
     */
    public function save(array $results): void
    {
        $checkedAt = $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $queue = new MultiInsertQueryQueue($this->connection, useReplace: true);

        try {
            foreach ($results as $result) {
                $queue->addInsert('system_check_result', [
                    'name' => $result->name,
                    'status' => $result->status->value,
                    'healthy' => $result->healthy === null ? null : (int) $result->healthy,
                    'message' => $result->message,
                    'extra' => json_encode($result->extra, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
                    'checked_at' => $checkedAt,
                ]);
            }

            $queue->execute();
        } catch (\Throwable) {
            // storing is a side effect, the checks have to keep answering without it (e.g. the db is down)
        }
    }

    /**
     * @return array<string, RecordedResult> keyed by check name
     */
    public function all(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative('SELECT name, status, healthy, message, extra, checked_at FROM system_check_result');
        } catch (\Throwable) {
            return [];
        }

        $results = [];
        foreach ($rows as $row) {
            $stored = RecordedResult::fromRow($row);
            if ($stored !== null) {
                $results[$stored->result->name] = $stored;
            }
        }

        return $results;
    }

    /**
     * Results are only kept until the next cache clear.
     */
    public function clear(string $cacheDir): void
    {
        try {
            $this->connection->executeStatement('DELETE FROM system_check_result');
        } catch (\Throwable) {
        }
    }
}

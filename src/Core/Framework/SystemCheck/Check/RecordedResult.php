<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck\Check;

use Shopware\Core\Framework\Log\Package;

/**
 * The result of a check and when it ran.
 *
 * @internal
 */
#[Package('framework')]
final readonly class RecordedResult implements \JsonSerializable
{
    public function __construct(
        public Result $result,
        public \DateTimeImmutable $checkedAt,
    ) {
    }

    /**
     * @return array{name: string, status: string, healthy: ?bool, message: string, extra: mixed[], checkedAt: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->result->name,
            'status' => $this->result->status->value,
            'healthy' => $this->result->healthy,
            'message' => $this->result->message,
            'extra' => $this->result->extra,
            'checkedAt' => $this->checkedAt->format(\DATE_ATOM),
        ];
    }

    /**
     * A row of the system_check_result table. Null for a status this version does not know.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $status = Status::tryFrom((string) $row['status']);
        if ($status === null) {
            return null;
        }

        return new self(
            new Result(
                name: (string) $row['name'],
                status: $status,
                message: (string) $row['message'],
                healthy: $row['healthy'] === null ? null : (bool) $row['healthy'],
                extra: (array) json_decode((string) $row['extra'], true, flags: \JSON_THROW_ON_ERROR),
            ),
            new \DateTimeImmutable((string) $row['checked_at'], new \DateTimeZone('UTC')),
        );
    }
}

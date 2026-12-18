<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Label;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The labels of the Layout overview of the Experience Studio: a name and a colour that merchants add to layouts. All
 * users share them, and they are not the `tag` entity that products, customers and orders have: they live in
 * `content_layout_label` and `content_layout_label_mapping`, which no entity definition exposes, so only the routes of
 * `ContentLayoutLabelController` read and write them.
 *
 * A name is stored without the spaces around it and is unique in the binary collation of its column: names that differ
 * only in case or accents, such as "Sale" and "Säle", are two labels. The labels are sorted by name regardless of case
 * and accents. The assignment of a label to more than one layout is not all or nothing: a layout that does not exist is counted,
 * and every other layout still gets the label.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManagerTest
 *
 * @phpstan-type Label array{id: string, name: string, color: string}
 * @phpstan-type LabelWithItems array{id: string, name: string, color: string, itemCount: int}
 * @phpstan-type AssignResult array{label: Label, created: bool, assigned: int, notAssigned: int, notAssignedLayoutIds: list<string>}
 * @phpstan-type UnassignResult array{unassigned: int, notUnassigned: int, notUnassignedLayoutIds: list<string>}
 */
#[Package('framework')]
readonly class LayoutLabelManager
{
    /**
     * The colours a label can have, in the order of the colour picker.
     */
    public const COLORS = ['grey', 'orange', 'amber', 'yellow', 'green', 'teal', 'purple', 'pink', 'red'];

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The labels with the number of layouts that have each, not the layouts themselves: the Overview names the labels
     * of each item it lists, see {@see \Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader}.
     *
     * @return list<LabelWithItems> every label by name
     */
    public function loadLabels(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`label`.`id`)) AS `id`, `label`.`name`, `label`.`color`,
                (SELECT COUNT(*) FROM `content_layout_label_mapping` `mapping` WHERE `mapping`.`content_layout_label_id` = `label`.`id`) AS `item_count`
             FROM `content_layout_label` `label`
             ORDER BY `label`.`name` COLLATE utf8mb4_unicode_ci ASC, `label`.`name` ASC, `label`.`id` ASC'
        );

        return array_map(
            fn (array $row): array => [...$this->hydrateLabel($row), 'itemCount' => (int) $row['item_count']],
            $rows,
        );
    }

    /**
     * @return Label
     */
    public function createLabel(string $name, string $color): array
    {
        return $this->insertLabel($name, $color) ?? throw ContentSystemException::layoutLabelNameNotUnique(trim($name));
    }

    /**
     * The label is locked from the check until the update commits, so a label that a different user deletes in
     * between is reported as not found instead of answered as renamed.
     *
     * @return Label
     */
    public function updateLabel(string $labelId, string $name, string $color): array
    {
        return RetryableWriteTransaction::retryable($this->connection, function () use ($labelId, $name, $color): array {
            $this->getLabel($labelId, forUpdate: true);
            $label = ['id' => $labelId, 'name' => trim($name), 'color' => $color];

            try {
                $this->connection->update(
                    'content_layout_label',
                    ['name' => $label['name'], 'color' => $label['color'], 'updated_at' => $this->now()],
                    ['id' => Uuid::fromHexToBytes($labelId)]
                );
            } catch (UniqueConstraintViolationException) {
                throw ContentSystemException::layoutLabelNameNotUnique($label['name']);
            }

            return $label;
        });
    }

    /**
     * Deletes the label, and with it its row for every layout that has it.
     */
    public function deleteLabel(string $labelId): void
    {
        if ($this->connection->delete('content_layout_label', ['id' => Uuid::fromHexToBytes($labelId)]) === 0) {
            throw ContentSystemException::layoutLabelNotFound($labelId);
        }
    }

    /**
     * @param list<string> $layoutIds
     *
     * @return AssignResult
     */
    public function assignLabel(string $labelId, array $layoutIds): array
    {
        return RetryableWriteTransaction::retryable(
            $this->connection,
            fn (): array => $this->addLabelToLayouts($this->getLabel($labelId), created: false, layoutIds: $layoutIds)
        );
    }

    /**
     * Adds the label with this name to the layouts and creates it first when no label has the name. A label that has the
     * name already keeps its colour, also when a different request creates it between the check and the insert here.
     *
     * @param list<string> $layoutIds
     *
     * @return AssignResult
     */
    public function createAndAssignLabel(string $name, string $color, array $layoutIds): array
    {
        return RetryableWriteTransaction::retryable($this->connection, function () use ($name, $color, $layoutIds): array {
            $label = $this->findLabelByName($name, forUpdate: false);

            if ($label === null) {
                $created = $this->insertLabel($name, $color);

                if ($created !== null) {
                    return $this->addLabelToLayouts($created, created: true, layoutIds: $layoutIds);
                }

                // A different request created the label after the check. Only a locking read sees its row: a plain
                // read answers from the snapshot of this transaction, which does not have it.
                $label = $this->findLabelByName($name, forUpdate: true)
                    ?? throw ContentSystemException::layoutLabelNameNotUnique(trim($name));
            }

            return $this->addLabelToLayouts($label, created: false, layoutIds: $layoutIds);
        });
    }

    /**
     * @param list<string> $layoutIds
     *
     * @return UnassignResult
     */
    public function unassignLabel(string $labelId, array $layoutIds): array
    {
        return RetryableWriteTransaction::retryable($this->connection, function () use ($labelId, $layoutIds): array {
            $this->getLabel($labelId);
            $ids = ['labelId' => Uuid::fromHexToBytes($labelId), 'layoutIds' => Uuid::fromHexToBytesList($layoutIds)];
            $types = ['layoutIds' => ArrayParameterType::BINARY];

            /** @var list<string> $existing */
            $existing = $this->connection->fetchFirstColumn('SELECT LOWER(HEX(`id`)) FROM `content_layout` WHERE `id` IN (:layoutIds)', $ids, $types);

            $this->connection->executeStatement(
                'DELETE FROM `content_layout_label_mapping` WHERE `content_layout_label_id` = :labelId AND `content_layout_id` IN (:layoutIds)',
                $ids,
                $types
            );

            $missing = array_values(array_diff($layoutIds, $existing));

            return ['unassigned' => \count($layoutIds) - \count($missing), 'notUnassigned' => \count($missing), 'notUnassignedLayoutIds' => $missing];
        });
    }

    /**
     * One statement selects the layouts that exist and gives them the label, so a layout that a different user deletes
     * at the same time fails no foreign key. A layout that has the label already counts as a layout that got it.
     *
     * @param Label $label
     * @param list<string> $layoutIds
     *
     * @return AssignResult
     */
    private function addLabelToLayouts(array $label, bool $created, array $layoutIds): array
    {
        $parameters = ['labelId' => Uuid::fromHexToBytes($label['id']), 'layoutIds' => Uuid::fromHexToBytesList($layoutIds), 'now' => $this->now()];
        $types = ['layoutIds' => ArrayParameterType::BINARY];

        $this->connection->executeStatement(
            'INSERT IGNORE INTO `content_layout_label_mapping` (`content_layout_id`, `content_layout_label_id`, `created_at`)
             SELECT `id`, :labelId, :now FROM `content_layout` WHERE `id` IN (:layoutIds)',
            $parameters,
            $types
        );

        /** @var list<string> $assigned */
        $assigned = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`content_layout_id`)) FROM `content_layout_label_mapping`
             WHERE `content_layout_label_id` = :labelId AND `content_layout_id` IN (:layoutIds)',
            $parameters,
            $types
        );
        $notAssigned = array_values(array_diff($layoutIds, $assigned));

        return [
            'label' => $label,
            'created' => $created,
            'assigned' => \count($layoutIds) - \count($notAssigned),
            'notAssigned' => \count($notAssigned),
            'notAssignedLayoutIds' => $notAssigned,
        ];
    }

    /**
     * @return Label|null the new label, or `null` when a label has the name already
     */
    private function insertLabel(string $name, string $color): ?array
    {
        $label = ['id' => Uuid::randomHex(), 'name' => trim($name), 'color' => $color];

        try {
            $this->connection->insert('content_layout_label', [
                'id' => Uuid::fromHexToBytes($label['id']),
                'name' => $label['name'],
                'color' => $label['color'],
                'created_at' => $this->now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $label;
    }

    /**
     * @return Label
     */
    private function getLabel(string $labelId, bool $forUpdate = false): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `name`, `color` FROM `content_layout_label` WHERE `id` = :id' . ($forUpdate ? ' FOR UPDATE' : ''),
            ['id' => Uuid::fromHexToBytes($labelId)]
        );

        return $row === false ? throw ContentSystemException::layoutLabelNotFound($labelId) : $this->hydrateLabel($row);
    }

    /**
     * @return Label|null
     */
    private function findLabelByName(string $name, bool $forUpdate): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `name`, `color` FROM `content_layout_label` WHERE `name` = :name' . ($forUpdate ? ' FOR UPDATE' : ''),
            ['name' => trim($name)]
        );

        return $row === false ? null : $this->hydrateLabel($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Label
     */
    private function hydrateLabel(array $row): array
    {
        return ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'color' => (string) $row['color']];
    }

    private function now(): string
    {
        return $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}

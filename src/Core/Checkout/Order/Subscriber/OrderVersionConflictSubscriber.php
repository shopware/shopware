<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Version\Aggregate\VersionCommit\VersionCommitDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\VersionManager;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A recalculation writes the whole order back from the copy in its version.
 * Merging it would silently undo what changed on the order after the copy was made, so such a merge is refused.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Checkout\Order\Subscriber\OrderVersionConflictSubscriberTest
 */
#[Package('checkout')]
class OrderVersionConflictSubscriber implements EventSubscriberInterface
{
    /**
     * The recalculation writes the state back as well, but a status change must not block the merge.
     */
    private const COMPARED_FIELDS = [
        OrderDefinition::ENTITY_NAME => ['price', 'shippingCosts', 'affiliateCode', 'campaignCode', 'customerComment'],
        OrderLineItemDefinition::ENTITY_NAME => ['quantity', 'price', 'label'],
        OrderDeliveryDefinition::ENTITY_NAME => ['shippingCosts', 'shippingMethodId', 'shippingOrderAddressId', 'shippingDateEarliest', 'shippingDateLatest'],
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly DefinitionInstanceRegistry $definitionRegistry,
        private readonly HtmlSanitizer $htmlSanitizer,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PreWriteValidationEvent::class => 'refuseOutdatedVersion',
        ];
    }

    public function refuseOutdatedVersion(PreWriteValidationEvent $event): void
    {
        if (!$event->getWriteContext()->hasState(VersionManager::MERGE_SCOPE)) {
            return;
        }

        $orderId = $this->findRecalculatedOrderId($event);
        if ($orderId === null) {
            return;
        }

        $copies = $this->fetchCopies(array_column($event->getDeletedPrimaryKeys(VersionCommitDefinition::ENTITY_NAME), 'id'));

        // The order comes first, so its lock makes a parallel merge of the same order wait here
        foreach (self::COMPARED_FIELDS as $entity => $properties) {
            $rows = $this->lockRows($entity, array_keys($copies[$entity] ?? []), $event->getContext()->getVersionId());

            foreach ($copies[$entity] ?? [] as $id => $copy) {
                if (!isset($rows[$id]) || $this->hasChanged($entity, $properties, $copy, $rows[$id])) {
                    throw OrderException::versionOutdated($orderId);
                }
            }
        }
    }

    private function findRecalculatedOrderId(PreWriteValidationEvent $event): ?string
    {
        foreach ($event->getCommandsForEntity(OrderDefinition::ENTITY_NAME) as $command) {
            if ($command->hasField('price')) {
                return $command->getDecodedPrimaryKey()['id'];
            }
        }

        return null;
    }

    /**
     * @param list<string> $commitIds
     *
     * @return array<string, array<string, array<string, mixed>>> what was copied into the version, by entity and id
     */
    private function fetchCopies(array $commitIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT entity_name, payload
             FROM version_commit_data
             WHERE version_commit_id IN (:commitIds) AND action = \'clone\' AND entity_name IN (:entities)',
            ['commitIds' => $commitIds, 'entities' => array_keys(self::COMPARED_FIELDS)],
            ['commitIds' => ArrayParameterType::BINARY, 'entities' => ArrayParameterType::STRING]
        );

        $copies = [];
        foreach ($rows as $row) {
            $payload = Json::decodeToArray($row['payload']);
            $copies[$row['entity_name']][$payload['id']] = $payload;
        }

        return $copies;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array<string, mixed>>
     */
    private function lockRows(string $entity, array $ids, string $versionId): array
    {
        return $this->connection->fetchAllAssociativeIndexed(
            \sprintf('SELECT LOWER(HEX(id)), `%1$s`.* FROM `%1$s` WHERE id IN (:ids) AND version_id = :versionId FOR UPDATE', $entity),
            ['ids' => Uuid::fromHexToBytesList($ids), 'versionId' => Uuid::fromHexToBytes($versionId)],
            ['ids' => ArrayParameterType::BINARY]
        );
    }

    /**
     * @param list<string> $properties
     * @param array<string, mixed> $copy
     * @param array<string, mixed> $row
     */
    private function hasChanged(string $entity, array $properties, array $copy, array $row): bool
    {
        $fields = $this->definitionRegistry->getByEntityName($entity)->getFields();

        foreach ($properties as $property) {
            $field = $fields->get($property);
            \assert($field instanceof Field && $field instanceof StorageAware);

            $value = $field->getSerializer()->decode($field, $row[$field->getStorageName()]);
            // The copy went through the sanitizer, the row may be older than its current rules
            $value = \is_string($value) ? $this->htmlSanitizer->stripTags($value) : json_decode(Json::encode($value), true, 512, \JSON_THROW_ON_ERROR);

            if (!$this->isEqual($copy[$property] ?? null, $value)) {
                return true;
            }
        }

        return false;
    }

    private function isEqual(mixed $copied, mixed $current): bool
    {
        if (\is_array($copied) && \is_array($current)) {
            return \count($copied) === \count($current)
                && array_all($copied, fn (mixed $value, int|string $key): bool => $this->isEqual($value, $current[$key] ?? null));
        }

        if (\is_float($copied) || \is_float($current)) {
            return FloatComparator::equals((float) $copied, (float) $current);
        }

        return ($copied ?? '') === ($current ?? '');
    }
}

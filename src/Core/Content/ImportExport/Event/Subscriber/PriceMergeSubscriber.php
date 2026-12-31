<?php declare(strict_types=1);

namespace Shopware\Core\Content\ImportExport\Event\Subscriber;

use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeImportRecordEvent;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The DAL writes a price field as a whole, so an import row would drop every stored currency, list price
 * and regulation price it does not contain. This merges the row onto the stored price instead.
 *
 * @internal
 */
#[Package('fundamentals@after-sales')]
class PriceMergeSubscriber implements EventSubscriberInterface
{
    private const NESTED_PRICES = ['listPrice', 'regulationPrice'];

    public function __construct(private readonly DefinitionInstanceRegistry $definitionRegistry)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ImportExportBeforeImportRecordEvent::class => 'onBeforeImportRecord',
        ];
    }

    public function onBeforeImportRecord(ImportExportBeforeImportRecordEvent $event): void
    {
        $record = $event->getRecord();
        $entityName = $event->getConfig()->get('sourceEntity');

        if (!\is_string($entityName)
            || !\is_string($record['id'] ?? null)
            || !$this->definitionRegistry->has($entityName)
            // a failed write exports the merged record in the invalid-records file, which would leak stored prices
            || !$event->getContext()->isAllowed($entityName . ':read')
        ) {
            return;
        }

        $priceFields = $this->definitionRegistry->getByEntityName($entityName)->getFields()
            ->filter(fn ($field): bool => $field instanceof PriceField && \is_array($record[$field->getPropertyName()] ?? null));

        if ($priceFields->count() === 0) {
            return;
        }

        $criteria = (new Criteria([$record['id']]))
            ->addFields(array_values($priceFields->map(fn ($field) => $field->getPropertyName())));

        $stored = $this->definitionRegistry->getRepository($entityName)
            ->search($criteria, $event->getContext())
            ->getEntities()
            ->first();

        if ($stored === null) {
            return;
        }

        foreach ($priceFields as $field) {
            $property = $field->getPropertyName();
            $record[$property] = $this->merge($this->toArray($stored->get($property)), $record[$property]);
        }

        $event->setRecord($record);
    }

    /**
     * @param array<string, array<string, mixed>> $stored
     * @param array<string, array<string, mixed>> $imported
     *
     * @return array<string, array<string, mixed>>
     */
    private function merge(array $stored, array $imported): array
    {
        foreach ($imported as $currencyId => $price) {
            foreach (self::NESTED_PRICES as $nested) {
                // an empty or unmapped list/regulation price keeps the stored one
                if (($price[$nested] ?? null) === null && isset($stored[$currencyId][$nested])) {
                    $price[$nested] = $stored[$currencyId][$nested];
                }
            }

            $stored[$currencyId] = $price;
        }

        return $stored;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function toArray(mixed $prices): array
    {
        if (!is_iterable($prices)) {
            return [];
        }

        $result = [];
        foreach ($prices as $price) {
            $price = json_decode(json_encode($price, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
            $result[$price['currencyId']] = $price;
        }

        return $result;
    }
}

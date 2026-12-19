<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Product;

use OpenSearch\Client;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexAliasSwitchedEvent;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexCreatedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 *
 * @deprecated tag:v6.8.0 - All product indexes must contain displayGroupKey after a full rebuild.
 */
#[Package('inventory')]
class DisplayGroupKeySwitch implements EventSubscriberInterface
{
    private readonly string $alias;

    public function __construct(
        private readonly AbstractKeyValueStorage $storage,
        private readonly Client $client,
        string $prefix,
    ) {
        $this->alias = $prefix . '_' . ProductDefinition::ENTITY_NAME;
    }

    public static function getSubscribedEvents(): array
    {
        if (Feature::isActive('v6.8.0.0')) {
            return [];
        }

        return [
            ElasticsearchIndexCreatedEvent::class => 'onIndexCreated',
            ElasticsearchIndexAliasSwitchedEvent::class => 'onAliasSwitched',
        ];
    }

    public function isActive(): bool
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        return $this->storage->has('displayGroupKey.active.' . $this->alias);
    }

    public function prepareWrite(string $index): void
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        if ($index !== $this->alias || $this->isActive() || $this->storage->has('displayGroupKey.mapped.' . $this->alias)) {
            return;
        }

        // An incremental write can precede es:mapping:update. The legacy long_to_double
        // template would make the field incompatible with the next mapping update.
        $this->client->indices()->putMapping([
            'index' => $index,
            'body' => ['properties' => ['displayGroupKey' => ElasticsearchProductDefinition::DISPLAY_GROUP_KEY_MAPPING]],
        ]);
        $this->storage->set('displayGroupKey.mapped.' . $this->alias, true);
    }

    public function onIndexCreated(ElasticsearchIndexCreatedEvent $event): void
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        if (!$event->getDefinition()->getEntityDefinition() instanceof ProductDefinition) {
            return;
        }

        // A mapping update can add the field to an old index without populating existing documents.
        // Only a new index can use it. The first index already has its alias at creation time.
        $index = $event->getIndexName();
        $this->storage->set('displayGroupKey.created.' . $this->alias, $index);
        if ($this->client->indices()->existsAlias(['index' => $index, 'name' => $this->alias])) {
            $this->storage->set('displayGroupKey.active.' . $this->alias, $index);
        }
    }

    public function onAliasSwitched(ElasticsearchIndexAliasSwitchedEvent $event): void
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        $index = array_search($this->alias, $event->getChanges(), true);
        if ($index === false) {
            return;
        }

        if ($index === $this->storage->get('displayGroupKey.created.' . $this->alias)) {
            $this->storage->set('displayGroupKey.active.' . $this->alias, $index);
        } else {
            $this->storage->remove('displayGroupKey.active.' . $this->alias);
            $this->storage->remove('displayGroupKey.mapped.' . $this->alias);
        }
    }
}

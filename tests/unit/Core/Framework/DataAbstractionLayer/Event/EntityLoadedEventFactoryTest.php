<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Event;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEventFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleCollection;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleDefinition;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleEntity;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\System\Tax\TaxEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityLoadedEventFactory::class)]
class EntityLoadedEventFactoryTest extends TestCase
{
    public function testAnEntityReferencedFromSeveralEntitiesIsInItsLoadedEventOnce(): void
    {
        // The DAL loads a to-one association once per id and assigns the same object to every entity that references it
        $taxRule = (new TaxRuleEntity())->assign(['id' => 'tax-rule-1', '_uniqueIdentifier' => 'tax-rule-1', '_entityName' => 'tax_rule']);
        $sharedTax = (new TaxEntity())->assign([
            'id' => 'tax-1',
            '_uniqueIdentifier' => 'tax-1',
            '_entityName' => 'tax',
            'rules' => new TaxRuleCollection([$taxRule]),
        ]);
        $products = new ProductCollection([
            (new ProductEntity())->assign(['id' => 'product-1', '_uniqueIdentifier' => 'product-1', '_entityName' => 'product', 'tax' => $sharedTax]),
            (new ProductEntity())->assign(['id' => 'product-2', '_uniqueIdentifier' => 'product-2', '_entityName' => 'product', 'tax' => $sharedTax]),
        ]);

        $containerEvent = $this->createFactory()->create([$products], Context::createDefaultContext());

        static::assertSame(
            ['product.loaded' => 2, 'tax.loaded' => 1, 'tax_rule.loaded' => 1],
            self::countEntitiesByEventName($containerEvent),
        );
    }

    public function testDistinctObjectsWithTheSameIdAreBothCollected(): void
    {
        $products = new ProductCollection([
            (new ProductEntity())->assign([
                'id' => 'product-1',
                '_uniqueIdentifier' => 'product-1',
                '_entityName' => 'product',
                'tax' => (new TaxEntity())->assign(['id' => 'tax-1', '_uniqueIdentifier' => 'tax-1', '_entityName' => 'tax']),
            ]),
            (new ProductEntity())->assign([
                'id' => 'product-2',
                '_uniqueIdentifier' => 'product-2',
                '_entityName' => 'product',
                'tax' => (new TaxEntity())->assign(['id' => 'tax-1', '_uniqueIdentifier' => 'tax-1', '_entityName' => 'tax']),
            ]),
        ]);

        $containerEvent = $this->createFactory()->create([$products], Context::createDefaultContext());

        static::assertSame(
            ['product.loaded' => 2, 'tax.loaded' => 2],
            self::countEntitiesByEventName($containerEvent),
        );
    }

    /**
     * @return array<string, int>
     */
    private static function countEntitiesByEventName(EntityLoadedContainerEvent $containerEvent): array
    {
        $events = $containerEvent->getEvents();
        static::assertNotNull($events);

        $entityCountsByEventName = [];
        foreach ($events as $event) {
            static::assertInstanceOf(EntityLoadedEvent::class, $event);
            $entityCountsByEventName[$event->getName()] = \count($event->getEntities());
        }
        ksort($entityCountsByEventName);

        return $entityCountsByEventName;
    }

    private function createFactory(): EntityLoadedEventFactory
    {
        return new EntityLoadedEventFactory(new StaticDefinitionInstanceRegistry(
            [new ProductDefinition(), new TaxDefinition(), new TaxRuleDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        ));
    }
}

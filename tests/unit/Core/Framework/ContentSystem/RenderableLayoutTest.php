<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\RenderableLayout;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RenderableLayout::class)]
class RenderableLayoutTest extends TestCase
{
    #[TestDox('carries the root associations of the layout entity it is built from')]
    public function testFromEntityCarriesTheRootAssociations(): void
    {
        $root = new StoredElement('root', 'Sw:Block');
        $entity = new ContentLayoutEntity();
        $entity->setId('layout-id');
        $entity->setName('Layout');
        $entity->setVersion('1.0.0');
        $entity->setLayout([$root]);
        $entity->setRootAssociations(['manufacturer', 'manufacturer.media']);

        $layout = RenderableLayout::fromEntity($entity);

        static::assertSame(['manufacturer', 'manufacturer.media'], $layout->rootAssociations);
        static::assertSame([$root], $layout->elements);
        static::assertSame('layout-id', $layout->reference->id);
    }
}

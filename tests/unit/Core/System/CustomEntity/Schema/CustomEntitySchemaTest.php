<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\CustomEntity\Schema;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomEntity\Schema\CustomEntitySchema;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CustomEntitySchema::class)]
class CustomEntitySchemaTest extends TestCase
{
    public function testAssociationEditsAccumulateOnTheSameTable(): void
    {
        $original = new Schema([new Table('product', [new Column('id', Types::BINARY)])]);
        $changes = new CustomEntitySchema($original);

        static::assertSame($original, $changes->create());
        static::assertTrue($changes->getTable('product')->hasColumn('id'));
        static::assertFalse($changes->hasTable('ce_blog'));
        $changes->editTable('ce_blog')->addColumn(new Column('id', Types::BINARY));
        $changes->editTable('product')->addColumn(new Column('ce_blog_id', Types::BINARY));
        $changes->editTable('product')->addColumn(new Column('ce_blog_version_id', Types::BINARY));

        static::assertTrue($changes->hasTable('ce_blog'));
        static::assertTrue($changes->getTable('product')->hasColumn('ce_blog_id'));
        $schema = $changes->create();
        static::assertTrue($schema->hasTable('ce_blog'));
        $product = $schema->getTable('product');
        static::assertTrue($product->hasColumn('id'));
        static::assertTrue($product->hasColumn('ce_blog_id'));
        static::assertTrue($product->hasColumn('ce_blog_version_id'));
        static::assertFalse($original->hasTable('ce_blog'));
        static::assertFalse($original->getTable('product')->hasColumn('ce_blog_id'));
    }
}

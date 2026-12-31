<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Migration\MigrationRuntime;
use Shopware\Core\Framework\Migration\MigrationSource;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MigrationCollection::class)]
class MigrationCollectionTest extends TestCase
{
    public function testGetSourceDirectoriesIncludesNestedSources(): void
    {
        $source = new MigrationSource('all', [
            new MigrationSource('core.V6_7', ['/core/Migration/V6_7' => 'Shopware\Core\Migration\V6_7']),
            '/storefront/Migration/V6_7' => 'Shopware\Storefront\Migration\V6_7',
        ]);

        $collection = new MigrationCollection(
            $source,
            static::createStub(MigrationRuntime::class),
            static::createStub(Connection::class),
            new NullLogger(),
        );

        static::assertSame([
            '/core/Migration/V6_7' => 'Shopware\Core\Migration\V6_7',
            '/storefront/Migration/V6_7' => 'Shopware\Storefront\Migration\V6_7',
        ], $collection->getSourceDirectories());
    }
}

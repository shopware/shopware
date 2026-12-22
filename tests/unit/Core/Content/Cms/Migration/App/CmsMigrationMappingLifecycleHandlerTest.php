<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingLifecycleHandler;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingPersister;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingLifecycleHandler::class)]
class CmsMigrationMappingLifecycleHandlerTest extends TestCase
{
    public function testPersistsTheMappingsOfAnAppOnInstallAndUpdate(): void
    {
        $context = new AppPersistContext(static::createStub(Manifest::class), new AppEntity(), Context::createDefaultContext(), new Filesystem(__DIR__), 'en-GB');
        $persister = $this->createMock(CmsMigrationMappingPersister::class);
        $persister->expects($this->exactly(2))->method('persist')->with($context);
        $handler = new CmsMigrationMappingLifecycleHandler($persister);

        $handler->install($context);
        $handler->update($context);
    }
}

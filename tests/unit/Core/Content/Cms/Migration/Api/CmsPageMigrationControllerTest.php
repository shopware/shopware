<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\Api\CmsPageMigrationController;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrationResult;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsPageMigrationController::class)]
class CmsPageMigrationControllerTest extends TestCase
{
    public function testAnswersTheMigratedLayout(): void
    {
        $context = Context::createDefaultContext();
        $layout = [['id' => 'a', 'component' => 'Sw:Grid:Container']];
        $migrator = $this->createMock(CmsPageMigrator::class);
        $migrator->expects($this->once())
            ->method('migrate')
            ->with('page-id', $context)
            ->willReturn(new CmsPageMigrationResult('Home', 'category', $layout));

        $response = (new CmsPageMigrationController($migrator))->migrate('page-id', $context);

        static::assertSame(
            ['name' => 'Home', 'rootSource' => 'category', 'layout' => $layout],
            json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }
}

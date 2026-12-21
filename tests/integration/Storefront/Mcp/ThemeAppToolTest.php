<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;

/**
 * @internal
 */
#[Package('discovery')]
class ThemeAppToolTest extends TestCase
{
    use KernelTestBehaviour;

    public function testExportLeavesTheAppForTheExtensionAdministratorToInstall(): void
    {
        $result = static::getContainer()->get(ThemeAppTool::class)('Winter', '.hero {}');

        static::assertFalse($result->isError());
        $name = substr($result->data['filename'], 0, -\strlen('-1.0.0.zip'));
        static::assertFalse(static::getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM app WHERE name = ?', [$name]));
    }
}

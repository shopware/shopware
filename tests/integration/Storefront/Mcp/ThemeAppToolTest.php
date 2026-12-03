<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('discovery')]
class ThemeAppToolTest extends TestCase
{
    use KernelTestBehaviour;

    public function testNonAdminCanExportWithOnlyThemeRead(): void
    {
        $source = new AdminApiSource(null);
        $source->setPermissions(['theme:read']);
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, new Context($source));
        $stack = static::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            $tool = static::getContainer()->get(ThemeAppTool::class);
            $response = $tool('Winter', '.hero {}');
            static::assertFalse($response->isError());
            $name = substr($response->data['filename'], 0, -\strlen('-1.0.0.zip'));
            static::assertFalse(static::getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM app WHERE name = ?', [$name]));

            $source->setPermissions([]);
            static::assertTrue($tool('Winter', '.hero {}')->isError());
        } finally {
            $stack->pop();
        }
    }
}

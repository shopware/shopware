<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Shopware\Storefront\Mcp\Tool\ThemeTemplateTool;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('discovery')]
class ThemeAppToolTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    public function testChangedDesignRequiresAnotherReview(): void
    {
        $channelId = $this->createSalesChannel(['domains' => [['url' => 'http://theme-draft.test']]])['id'];
        $tool = static::getContainer()->get(ThemeAppTool::class);
        $draft = $tool($channelId, 'Winter store', '.hero { display: grid; }');
        static::assertFalse($draft->isError(), $draft->error->message ?? '');
        static::assertTrue($draft->meta['dryRun']);

        $response = $tool($channelId, 'Winter store', '.hero { display: grid; }', [['path' => 'storefront/base.html.twig', 'source' => 'Seasonal offers']], dryRun: false, revision: $draft->data['revision']);
        static::assertTrue($response->isError());
        static::assertStringContainsString('revision', $response->error->message);
        static::assertFalse(static::getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM app WHERE name = ?', [$draft->data['appName']]));
    }

    public function testTemplateLookupReturnsTheInstalledStorefrontSource(): void
    {
        $tool = static::getContainer()->get(ThemeTemplateTool::class);
        $path = 'storefront/layout/header/header.html.twig';
        static::assertContains($path, $tool('layout/header/header')->data['paths']);
        static::assertStringContainsString('block layout_header_navigation', $tool($path)->data['source']);
        static::assertSame([], $tool('../composer.json')->data['paths']);
    }

    public function testThemeEditorCannotInstallAnApp(): void
    {
        $source = new AdminApiSource(null);
        $source->setPermissions(['sales_channel:read', 'theme_sales_channel:create', 'theme_sales_channel:delete', 'theme:read', 'theme:create', 'theme:update']);
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, new Context($source));
        $stack = static::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            $response = static::getContainer()->get(ThemeAppTool::class)(TestDefaults::SALES_CHANNEL, 'Winter', '.hero {}', dryRun: false);
            static::assertTrue($response->isError());
            static::assertStringContainsString('system.plugin_upload', $response->error->message);
        } finally {
            $stack->pop();
        }
    }
}

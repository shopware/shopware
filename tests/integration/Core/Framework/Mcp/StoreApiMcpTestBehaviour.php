<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The Store API MCP endpoint is switched off by default, so a test that talks to it switches it on for its sales channel.
 * The value is written for the new sales channel of the browser, not for all sales channels:
 * the cached system config survives the rollback of a test, and a value for a random sales channel cannot reach another test.
 *
 * Use it together with {@see SalesChannelApiTestBehaviour}.
 *
 * @internal
 */
#[Package('framework')]
trait StoreApiMcpTestBehaviour
{
    protected function createStoreApiMcpBrowser(?KernelInterface $kernel = null): KernelBrowser
    {
        $browser = $this->createSalesChannelBrowser($kernel);
        $this->switchStoreApiMcp($browser, true);

        return $browser;
    }

    /**
     * Writes through the kernel that serves the browser, so the cached config of that kernel is invalidated.
     */
    protected function switchStoreApiMcp(KernelBrowser $browser, bool $enabled, ?string $salesChannelId = null): void
    {
        $systemConfigService = $browser->getContainer()->get(SystemConfigService::class);
        \assert($systemConfigService instanceof SystemConfigService);

        $systemConfigService->set(
            StoreApiMcpServerController::CONFIG_KEY_ENABLED,
            $enabled,
            $salesChannelId ?? $this->getSalesChannelApiSalesChannelId(),
        );
    }
}

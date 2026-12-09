<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Test\TestCaseBase;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\StaticKernelPluginLoader;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;

/**
 * @internal
 */
#[Package('framework')]
class KernelLifecycleManagerTest extends TestCase
{
    public function testCreateKernelWithoutPluginsDoesNotLoadThePluginsFromTheDatabase(): void
    {
        $kernel = KernelLifecycleManager::createKernel(loadPlugins: false);

        static::assertInstanceOf(StaticKernelPluginLoader::class, $kernel->getPluginLoader());
    }
}

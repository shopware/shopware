<?php declare(strict_types=1);

namespace Shopware\Core;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class TestBootstrapperException extends \RuntimeException
{
    public static function pluginNotFound(string $pluginName, ?\Throwable $kernelPluginLookupError = null): self
    {
        return new self(\sprintf('Could not find plugin: %s', $pluginName), 0, $kernelPluginLookupError);
    }

    public static function installationCheckFailed(\Throwable $previous): self
    {
        return new self(\sprintf('Could not check whether the test database is installed: %s', $previous->getMessage()), 0, $previous);
    }
}

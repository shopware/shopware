<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Test\DependencyInjection\CompilerPass;

use Defuse\Crypto\Key;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
class FixedOAuthEncryptionKeyCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        // a password as encryption key costs one PBKDF2 derivation per refresh token
        $key = (new Definition(Key::class))
            ->setFactory([Key::class, 'loadFromAsciiSafeString'])
            ->setArguments(['def00000bb5acb32b54ff8ee130270586eec0e878f7337dc7a837acc31d3ff00f93a56b595448b4b29664847dd51991b3314ff65aeeeb761a133b0ec0e070433bff08e48']);

        $container->getDefinition('shopware.api.authorization_server')->replaceArgument(4, $key);
    }
}

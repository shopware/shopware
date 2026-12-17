<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\SecretStore;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\InstallationSecrets;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(InstallationSecrets::class)]
class InstallationSecretsTest extends TestCase
{
    public function testFreshSetupProducesIndependentKeys(): void
    {
        $path = 'php://memory';
        $first = InstallationSecrets::configuration($path, 'existing');
        static::assertStringStartsWith('APP_SECRET=existing' . \PHP_EOL . 'SHOPWARE_ENCRYPTION_KEY=', $first);
        static::assertNotSame($first, InstallationSecrets::configuration($path, 'existing'));
    }
}

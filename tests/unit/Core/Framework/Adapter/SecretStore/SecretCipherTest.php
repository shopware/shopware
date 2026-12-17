<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\SecretStore;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SecretCipher::class)]
class SecretCipherTest extends TestCase
{
    public function testRejectsWrongContextKeyAndTampering(): void
    {
        $cipher = new SecretCipher(random_bytes(32));
        $value = $cipher->encrypt('test', 'alice', 'value');
        $id = $cipher->currentId;
        foreach ([
            ['other', 'alice', $id, $value],
            ['test', 'bob', $id, $value],
            ['test', 'alice', random_bytes(32), $value],
            ['test', 'alice', $id, "\x02" . substr($value, 1)],
            ['test', 'alice', $id, substr($value, 0, -1)],
            ['test', 'alice', $id, ''],
        ] as $arguments) {
            try {
                $cipher->decrypt(...$arguments);
                static::fail('Unauthenticated secret accepted');
            } catch (AdapterException $exception) {
                static::assertStringNotContainsString('value', $exception->getMessage());
            }
        }
    }

    public function testDedicatedKeyWorksWithoutThePreviousApplicationSecret(): void
    {
        $key = base64_encode(random_bytes(32));
        $cipher = new SecretCipher('', $key);
        $value = $cipher->encrypt('test', 'alice', 'seed');
        $rotating = new SecretCipher(random_bytes(32), base64_encode(random_bytes(32)), $key);
        static::assertSame('seed', $rotating->decrypt('test', 'alice', $cipher->currentId, $value));
        $this->expectException(AdapterException::class);
        new SecretCipher('too-short');
    }

    public function testInvalidKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        new SecretCipher(random_bytes(32), 'invalid');
    }
}

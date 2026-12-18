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
        $rotating = SecretCipher::forRotation('', base64_encode(random_bytes(32)), $key);
        static::assertSame('seed', $rotating->decrypt('test', 'alice', $cipher->currentId, $value));
        $this->expectException(AdapterException::class);
        new SecretCipher('too-short');
    }

    public function testOnlyRotationCanDecryptFallbackValuesAfterSwitchingToADedicatedKey(): void
    {
        $appSecret = random_bytes(40);
        $key = base64_encode(random_bytes(32));
        $old = new SecretCipher($appSecret);
        $value = $old->encrypt('test', 'alice', 'seed');
        $rotating = SecretCipher::forRotation($appSecret, $key);
        static::assertSame('seed', $rotating->decrypt('test', 'alice', $old->currentId, $value));

        $this->expectException(AdapterException::class);
        (new SecretCipher($appSecret, $key))->decrypt('test', 'alice', $old->currentId, $value);
    }

    public function testExplicitPreviousKeyDisablesAutomaticFallback(): void
    {
        $appSecret = random_bytes(40);
        $old = new SecretCipher($appSecret);
        $value = $old->encrypt('test', 'alice', 'seed');
        $rotating = SecretCipher::forRotation($appSecret, base64_encode(random_bytes(32)), base64_encode(random_bytes(32)));

        $this->expectException(AdapterException::class);
        $rotating->decrypt('test', 'alice', $old->currentId, $value);
    }

    public function testBase64LookingAppSecretAndDedicatedKeyUseDifferentBytes(): void
    {
        $text = base64_encode(random_bytes(32));
        $fallback = new SecretCipher($text);
        $dedicated = new SecretCipher('', $text);
        static::assertNotSame($fallback->currentId, $dedicated->currentId);

        $rotation = SecretCipher::forRotation('', base64_encode(random_bytes(32)), $text, $text);
        $first = $fallback->encrypt('test', 'alice', 'from-app-secret');
        $second = $dedicated->encrypt('test', 'bob', 'from-dedicated-key');
        static::assertSame('from-app-secret', $rotation->decrypt('test', 'alice', $fallback->currentId, $first));
        static::assertSame('from-dedicated-key', $rotation->decrypt('test', 'bob', $dedicated->currentId, $second));
    }

    public function testPreviousApplicationSecretCanCoexistWithTheAutomaticFallback(): void
    {
        $appSecret = random_bytes(40);
        $former = random_bytes(40);
        $rotating = SecretCipher::forRotation($appSecret, base64_encode(random_bytes(32)), previousAppSecret: $former);
        foreach ([$appSecret, $former] as $root) {
            $old = new SecretCipher($root);
            $value = $old->encrypt('test', 'alice', 'seed');
            static::assertSame('seed', $rotating->decrypt('test', 'alice', $old->currentId, $value));
        }
    }

    public function testEmptyPreviousKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        SecretCipher::forRotation(random_bytes(32), base64_encode(random_bytes(32)), '');
    }

    public function testEmptyCurrentKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        new SecretCipher(random_bytes(32), '');
    }

    public function testInvalidKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        new SecretCipher(random_bytes(32), 'invalid');
    }
}

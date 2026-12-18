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

    public function testDedicatedKeyWorksWithoutAUsableFallback(): void
    {
        $key = base64_encode(random_bytes(32));
        $rotating = SecretCipher::createForRotation($key, null, 'short');
        static::assertSame((new SecretCipher($key))->currentId, $rotating->currentId);
    }

    public function testOnlyRotationCanDecryptFallbackValuesAfterSwitchingToADedicatedKey(): void
    {
        $appSecret = random_bytes(40);
        $key = base64_encode(random_bytes(32));
        $old = new SecretCipher($appSecret);
        $value = $old->encrypt('test', 'alice', 'seed');
        $rotating = SecretCipher::createForRotation($key, null, $appSecret);
        static::assertSame('seed', $rotating->decrypt('test', 'alice', $old->currentId, $value));

        $this->expectException(AdapterException::class);
        (new SecretCipher($key))->decrypt('test', 'alice', $old->currentId, $value);
    }

    public function testExplicitPreviousKeyDisablesAutomaticFallback(): void
    {
        $appSecret = random_bytes(40);
        $old = new SecretCipher($appSecret);
        $value = $old->encrypt('test', 'alice', 'seed');
        $rotating = SecretCipher::createForRotation(random_bytes(32), random_bytes(32), $appSecret);

        $this->expectException(AdapterException::class);
        $rotating->decrypt('test', 'alice', $old->currentId, $value);
    }

    public function testKeyMaterialIsAlwaysUsedVerbatim(): void
    {
        $raw = random_bytes(32);
        $text = base64_encode($raw);
        $old = new SecretCipher($text);
        static::assertNotSame((new SecretCipher($raw))->currentId, $old->currentId);
        $value = $old->encrypt('test', 'alice', 'seed');
        $explicit = SecretCipher::createForRotation(random_bytes(32), $text, 'short');
        $fallback = SecretCipher::createForRotation(random_bytes(32), null, $text);
        static::assertSame('seed', $explicit->decrypt('test', 'alice', $old->currentId, $value));
        static::assertSame('seed', $fallback->decrypt('test', 'alice', $old->currentId, $value));
    }

    public function testEmptyPreviousKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        SecretCipher::createForRotation(random_bytes(32), '', random_bytes(32));
    }

    public function testEmptyCurrentKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        new SecretCipher('');
    }

    public function testShortKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        SecretCipher::createForRotation('too-short', null, random_bytes(32));
    }
}

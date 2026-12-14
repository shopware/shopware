<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Service\WebhookSigningSecretResolver;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WebhookSigningSecretResolver::class)]
class WebhookSigningSecretResolverTest extends TestCase
{
    public function testUsesTheCurrentSecretNotTheOneCapturedWhenQueued(): void
    {
        // Rotation regression: the message carries the OLD secret; the app has rotated to NEW.
        $resolver = $this->resolver(appSecret: 'new-secret', deletedSecret: false);

        static::assertSame(
            'new-secret',
            $resolver->resolve($this->message(Uuid::randomHex(), carried: 'old-secret', appName: 'TestApp'))
        );
    }

    public function testFallsBackToTheDeletedAppsSecretWhenTheAppIsGone(): void
    {
        $resolver = $this->resolver(appSecret: false, deletedSecret: 'retained-secret');

        static::assertSame(
            'retained-secret',
            $resolver->resolve($this->message(Uuid::randomHex(), carried: 'old-secret', appName: 'TestApp'))
        );
    }

    public function testFallsBackToTheCarriedSecretWhenNoLiveOrDeletedSecretExists(): void
    {
        $resolver = $this->resolver(appSecret: false, deletedSecret: false);

        static::assertSame(
            'carried-secret',
            $resolver->resolve($this->message(Uuid::randomHex(), carried: 'carried-secret', appName: 'TestApp'))
        );
    }

    public function testNonAppWebhookIsSignedWithItsOwnSecret(): void
    {
        $resolver = $this->resolver(appSecret: false, deletedSecret: false, webhookSecret: 'webhook-secret');

        static::assertSame(
            'webhook-secret',
            $resolver->resolve($this->message(appId: null, carried: null, appName: null))
        );
    }

    public function testNonAppWebhookWithoutASecretIsNotSigned(): void
    {
        $resolver = $this->resolver(appSecret: false, deletedSecret: false, webhookSecret: null);

        static::assertNull($resolver->resolve($this->message(appId: null, carried: null, appName: null)));
    }

    private function resolver(string|false $appSecret, string|false $deletedSecret, ?string $webhookSecret = null): WebhookSigningSecretResolver
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql): string|false|null => match (true) {
                str_contains($sql, '`webhook`') => $webhookSecret,
                default => $appSecret,
            }
        );

        $appSecretStore = static::createStub(AppSecretStore::class);
        $appSecretStore->method('find')->willReturn($deletedSecret === false ? [] : [new AppSecret('TestApp', $deletedSecret)]);

        return new WebhookSigningSecretResolver($connection, $appSecretStore);
    }

    private function message(?string $appId, ?string $carried, ?string $appName): WebhookEventMessage
    {
        return new WebhookEventMessage(
            'event-id',
            ['source' => ['eventId' => 'event-id']],
            $appId,
            Uuid::randomHex(),
            '6.7.0.0',
            'https://example.com/webhook',
            $carried,
            Defaults::LANGUAGE_SYSTEM,
            'en-GB',
            [],
            $appId,
            $appName,
        );
    }
}

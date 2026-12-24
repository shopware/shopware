<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App\Recovery;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
class AppSecretStoreTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Connection $connection;

    private AppSecretStore $appSecretStore;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->appSecretStore = new AppSecretStore($this->connection, new MockClock('2026-12-01 10:00:00'));
    }

    public function testFindReturnsTheSecretsOfOneTypeAndAppNewestFirst(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-2'));
        $this->appSecretStore->add('first-type', new AppSecret('other-app', 'other-secret'));
        $this->appSecretStore->add('second-type', new AppSecret('test-app', 'second-type-secret'));

        static::assertEquals(
            [new AppSecret('test-app', 'secret-2'), new AppSecret('test-app', 'secret-1')],
            $this->appSecretStore->find('first-type', 'test-app')
        );
    }

    public function testFindWithoutAnAppReturnsTheSecretsOfEveryApp(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));
        $this->appSecretStore->add('first-type', new AppSecret('other-app', 'other-secret'));

        static::assertEquals(
            [new AppSecret('other-app', 'other-secret'), new AppSecret('test-app', 'secret-1')],
            $this->appSecretStore->find('first-type')
        );
    }

    public function testHasIsTrueOnlyForAnAppWithAValidSecretOfThatType(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));
        $this->appSecretStore->add('first-type', new AppSecret('expired-app', 'expired-secret', new \DateTimeImmutable('2026-12-01 09:00:00')));

        static::assertTrue($this->appSecretStore->has('first-type', 'test-app'));
        static::assertFalse($this->appSecretStore->has('second-type', 'test-app'));
        static::assertFalse($this->appSecretStore->has('first-type', 'expired-app'));
    }

    public function testTheTimeASecretWasAddedIsStored(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));

        static::assertSame(
            '2026-12-01 10:00:00.000',
            $this->connection->fetchOne('SELECT created_at FROM app_recovery WHERE secret = :secret', ['secret' => 'secret-1'])
        );
    }

    public function testExpiryAndPayloadAreStoredWithTheSecret(): void
    {
        $secret = new AppSecret('test-app', 'secret-1', new \DateTimeImmutable('2026-12-04 10:00:00'), ['shopId' => 'shop-1']);

        $this->appSecretStore->add('first-type', $secret);

        static::assertEquals([$secret], $this->appSecretStore->find('first-type', 'test-app'));
    }

    public function testAnExpiredSecretIsNotFound(): void
    {
        $validSecret = new AppSecret('test-app', 'valid-secret', new \DateTimeImmutable('2026-12-01 11:00:00'));
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'expired-secret', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->appSecretStore->add('first-type', $validSecret);

        static::assertEquals([$validSecret], $this->appSecretStore->find('first-type', 'test-app'));
    }

    public function testDeleteExpiredRemovesOnlyExpiredSecrets(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'expired-secret', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'valid-secret', new \DateTimeImmutable('2026-12-01 11:00:00')));
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-without-expiry'));

        $this->appSecretStore->deleteExpired();

        static::assertSame(
            ['valid-secret', 'secret-without-expiry'],
            $this->connection->fetchFirstColumn('SELECT secret FROM app_recovery WHERE app_name = :app_name ORDER BY id', ['app_name' => 'test-app'])
        );
    }

    public function testForgetWithASecretRemovesOnlyThatSecret(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-2'));

        $this->appSecretStore->forget('first-type', 'test-app', 'secret-1');

        static::assertEquals([new AppSecret('test-app', 'secret-2')], $this->appSecretStore->find('first-type', 'test-app'));
    }

    public function testForgetWithoutASecretRemovesEverySecretOfTheAppAndType(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-2'));
        $this->appSecretStore->add('first-type', new AppSecret('other-app', 'other-secret'));
        $this->appSecretStore->add('second-type', new AppSecret('test-app', 'second-type-secret'));

        $this->appSecretStore->forget('first-type', 'test-app');

        static::assertEquals([new AppSecret('other-app', 'other-secret')], $this->appSecretStore->find('first-type'));
        static::assertEquals([new AppSecret('test-app', 'second-type-secret')], $this->appSecretStore->find('second-type'));
    }

    public function testForgetTypeKeepsOtherTypes(): void
    {
        $this->appSecretStore->add('first-type', new AppSecret('test-app', 'secret-1'));
        $this->appSecretStore->add('first-type', new AppSecret('other-app', 'other-secret'));
        $this->appSecretStore->add('second-type', new AppSecret('test-app', 'second-type-secret'));

        $this->appSecretStore->forgetType('first-type');

        static::assertSame([], $this->appSecretStore->find('first-type'));
        static::assertEquals([new AppSecret('test-app', 'second-type-secret')], $this->appSecretStore->find('second-type'));
    }
}

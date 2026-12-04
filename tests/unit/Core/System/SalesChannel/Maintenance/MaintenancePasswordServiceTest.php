<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Maintenance;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MaintenancePasswordService::class)]
class MaintenancePasswordServiceTest extends TestCase
{
    private Context $adminContext;

    protected function setUp(): void
    {
        $this->adminContext = Context::createDefaultContext(new AdminApiSource('admin-user-id'));
    }

    public function testIsPasswordSetReportsAStoredPassword(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [
            [$salesChannelId],
            static function (Criteria $criteria) use ($salesChannelId): array {
                static::assertEquals(
                    [new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('maintenancePassword', null)])],
                    $criteria->getFilters()
                );

                return [$salesChannelId];
            },
        ]);

        static::assertTrue($this->createService($repository)->isPasswordSet($salesChannelId, $this->adminContext));
    }

    public function testIsPasswordSetReportsAMissingPassword(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[$salesChannelId], []]);

        static::assertFalse($this->createService($repository)->isPasswordSet($salesChannelId, $this->adminContext));
    }

    public function testIsPasswordSetThrowsForAnUnknownSalesChannel(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[]]);

        $this->expectExceptionObject(SalesChannelException::salesChannelNotFound($salesChannelId));

        $this->createService($repository)->isPasswordSet($salesChannelId, $this->adminContext);
    }

    public function testIsPasswordSetThrowsForAnInvalidSalesChannelId(): void
    {
        $this->expectExceptionObject(SalesChannelException::salesChannelNotFound('not-a-uuid'));

        $this->createService(StaticEntityRepository::of(SalesChannelCollection::class))->isPasswordSet('not-a-uuid', $this->adminContext);
    }

    public function testSetPasswordWritesThePlainPasswordForThePasswordFieldToHash(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[$salesChannelId]]);

        $this->createService($repository)->setPassword($salesChannelId, 'a-valid-password', $this->adminContext);

        static::assertSame([[['id' => $salesChannelId, 'maintenancePassword' => 'a-valid-password']]], $repository->updates);
    }

    public function testSetPasswordRemovesThePasswordForAnEmptyValue(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[$salesChannelId]]);

        $this->createService($repository)->setPassword($salesChannelId, '', $this->adminContext);

        static::assertSame([[['id' => $salesChannelId, 'maintenancePassword' => null]]], $repository->updates);
    }

    #[DataProvider('invalidPasswordProvider')]
    public function testSetPasswordRejectsAnInvalidPassword(string $password): void
    {
        $repository = StaticEntityRepository::of(SalesChannelCollection::class);

        $this->expectExceptionObject(SalesChannelException::maintenancePasswordInvalidLength());

        $this->createService($repository)->setPassword(Uuid::randomHex(), $password, $this->adminContext);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPasswordProvider(): iterable
    {
        yield 'password is too short' => [str_repeat('a', 11)];
        yield 'password exceeds the 72 bytes bcrypt uses' => [str_repeat('a', 73)];
        yield 'multibyte password exceeds 72 bytes within 72 characters' => [str_repeat('ä', 37)];
    }

    public function testSetPasswordThrowsForAnUnknownSalesChannel(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[]]);

        $this->expectExceptionObject(SalesChannelException::salesChannelNotFound($salesChannelId));

        $this->createService($repository)->setPassword($salesChannelId, 'a-valid-password', $this->adminContext);
    }

    #[DataProvider('passwordLengthProvider')]
    public function testIsValidPasswordLength(string $password, bool $expected): void
    {
        static::assertSame($expected, MaintenancePasswordService::isValidPasswordLength($password));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function passwordLengthProvider(): iterable
    {
        yield 'shorter than 12 characters is rejected' => [str_repeat('a', 11), false];
        yield '12 characters are accepted' => [str_repeat('a', 12), true];
        yield '72 bytes are accepted' => [str_repeat('a', 72), true];
        yield 'more than the 72 bytes bcrypt uses are rejected' => [str_repeat('a', 73), false];
        yield 'multibyte characters count as bytes for the maximum' => [str_repeat('ä', 37), false];
        yield 'multibyte characters count as characters for the minimum' => [str_repeat('ä', 12), true];
    }

    public function testVerifiesTheCorrectPassword(): void
    {
        static::assertTrue($this->createService()->verifyPassword('correct-password', password_hash('correct-password', \PASSWORD_DEFAULT)));
    }

    public function testRejectsAnIncorrectPassword(): void
    {
        static::assertFalse($this->createService()->verifyPassword('incorrect-password', password_hash('correct-password', \PASSWORD_DEFAULT)));
    }

    public function testRejectsAnyPasswordWithoutStoredHash(): void
    {
        static::assertFalse($this->createService()->verifyPassword('correct-password', ''));
    }

    public function testRejectsPasswordsBcryptWouldTruncate(): void
    {
        $storedPassword = str_repeat('a', 72);

        static::assertFalse($this->createService()->verifyPassword($storedPassword . 'suffix', password_hash($storedPassword, \PASSWORD_DEFAULT)));
    }

    public function testSessionKeyIsScopedToTheSalesChannel(): void
    {
        static::assertNotSame(
            MaintenancePasswordService::getSessionKey('sales-channel-id'),
            MaintenancePasswordService::getSessionKey('other-sales-channel-id')
        );
    }

    public function testGrantContainsNeitherPasswordNorHash(): void
    {
        $service = $this->createService();
        $grant = $service->createGrant('sales-channel-id', 'generation');

        static::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $grant);
        static::assertTrue($service->isGrantValid($grant, 'sales-channel-id', 'generation'));
    }

    #[DataProvider('invalidGrantProvider')]
    public function testRejectsInvalidGrants(mixed $grant, string $salesChannelId, string $generation): void
    {
        static::assertFalse($this->createService()->isGrantValid($grant, $salesChannelId, $generation));
    }

    /**
     * @return iterable<string, array{mixed, string, string}>
     */
    public static function invalidGrantProvider(): iterable
    {
        $service = new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret');
        $grant = $service->createGrant('sales-channel-id', 'generation');

        yield 'grant of a previous password generation' => [$grant, 'sales-channel-id', 'next-generation'];
        yield 'grant of another sales channel' => [$grant, 'other-sales-channel-id', 'generation'];
        yield 'grant signed with another secret' => [
            (new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'other-secret'))->createGrant('sales-channel-id', 'generation'),
            'sales-channel-id',
            'generation',
        ];
        yield 'missing password generation' => [$service->createGrant('sales-channel-id', ''), 'sales-channel-id', ''];
        yield 'missing grant' => [null, 'sales-channel-id', 'generation'];
    }

    /**
     * @param StaticEntityRepository<SalesChannelCollection>|null $repository
     */
    private function createService(?StaticEntityRepository $repository = null): MaintenancePasswordService
    {
        return new MaintenancePasswordService(
            $repository ?? StaticEntityRepository::of(SalesChannelCollection::class),
            'app-secret'
        );
    }
}

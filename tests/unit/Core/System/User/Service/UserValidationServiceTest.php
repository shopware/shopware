<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\User\Service\UserValidationService;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserValidationService::class)]
class UserValidationServiceTest extends TestCase
{
    private const USER_ID = '0193a2b6c7d87e3f9a4b5c6d7e8f9a0e';

    /**
     * @param list<string> $foundIds
     */
    #[DataProvider('provideAdminLookups')]
    public function testLooksUpTheAdminFlagInTheSystemScope(array $foundIds, bool $expected): void
    {
        $scope = null;
        $repository = StaticEntityRepository::of(UserCollection::class, [
            static function (Criteria $criteria, Context $context) use (&$scope, $foundIds): array {
                $scope = $context->getScope();

                return $foundIds;
            },
        ]);
        // The caller may not read users
        $context = Context::createDefaultContext(new AdminApiSource('0193a2b6c7d87e3f9a4b5c6d7e8f9a0f'));

        static::assertSame($expected, (new UserValidationService($repository))->isAdminUser(self::USER_ID, $context));
        static::assertSame(Context::SYSTEM_SCOPE, $scope);
        static::assertSame([self::USER_ID], $repository->searchedCriteria[0]->getIds());
        static::assertEquals([new EqualsFilter('admin', true)], $repository->searchedCriteria[0]->getFilters());
    }

    /**
     * @return \Generator<string, array{foundIds: list<string>, expected: bool}>
     */
    public static function provideAdminLookups(): \Generator
    {
        yield 'the user is an administrator' => ['foundIds' => [self::USER_ID], 'expected' => true];
        yield 'the user is no administrator or does not exist' => ['foundIds' => [], 'expected' => false];
    }
}

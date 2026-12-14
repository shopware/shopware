<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\SalesChannel\Subscriber;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\WriteViolations;

/**
 * @internal
 */
#[Package('discovery')]
class SalesChannelTypeValidatorTest extends TestCase
{
    use SalesChannelFunctionalTestBehaviour;

    #[DataProvider('listAvailable')]
    public function testCannotBeDeleted(string $id): void
    {
        $repo = static::getContainer()->get('sales_channel_type.repository');

        WriteViolations::assertRejected(
            ['SYSTEM__SALES_CHANNEL_DEFAULT_TYPE_CANNOT_BE_DELETED'],
            static fn () => $repo->delete([
                [
                    'id' => $id,
                ],
            ], Context::createDefaultContext())
        );
    }

    public function testDeleteOtherItem(): void
    {
        $repo = static::getContainer()->get('sales_channel_type.repository');
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $repo->create([
            [
                'id' => $id,
                'name' => 'test',
            ],
        ], $context);

        $repo->delete([
            [
                'id' => $id,
            ],
        ], $context);

        static::assertNull($repo->searchIds(new Criteria([$id]), $context)->firstId());
    }

    public function testDeleteSalesChannel(): void
    {
        $id = $this->createSalesChannel()['id'];
        $context = Context::createDefaultContext();

        $repo = static::getContainer()->get('sales_channel.repository');
        $repo->delete([
            [
                'id' => $id,
            ],
        ], $context);
        static::assertNull($repo->searchIds(new Criteria([$id]), $context)->firstId());
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function listAvailable(): array
    {
        return [
            [Defaults::SALES_CHANNEL_TYPE_API],
            [Defaults::SALES_CHANNEL_TYPE_STOREFRONT],
            [Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON],
        ];
    }
}

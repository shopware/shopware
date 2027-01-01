<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\TestOrder;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\Builder\Order\OrderBuilder;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('checkout')]
class TestOrderWriteProtectionTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const WRITE_PROTECTED_ERROR = [
        'code' => 'FRAMEWORK__WRITE_CONSTRAINT_VIOLATION',
        'field' => '/0/isTest',
        'detail' => 'This field is write-protected. (Got: "crud" scope and "system" is required)',
    ];

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        // only the system scope writes the flag, like the order persister does
        Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, function (Context $context): void {
            static::getContainer()->get('order.repository')->create([
                (new OrderBuilder($this->ids, 'live-order'))->build(),
                (new OrderBuilder($this->ids, 'test-order'))->add('isTest', true)->build(),
            ], $context);
        });
    }

    #[DataProvider('orderProvider')]
    public function testTheAdminApiCannotFlipTheFlag(string $order, bool $isTest): void
    {
        $this->getBrowser()->jsonRequest('PATCH', '/api/order/' . $this->ids->get($order), ['isTest' => !$isTest]);

        $this->assertApiErrors([self::WRITE_PROTECTED_ERROR]);
        static::assertSame($isTest, $this->isTest($order));
    }

    #[DataProvider('orderProvider')]
    public function testTheSyncApiCannotFlipTheFlag(string $order, bool $isTest): void
    {
        $this->getBrowser()->jsonRequest('POST', '/api/_action/sync', [
            'flip-test-order-flag' => [
                'entity' => 'order',
                'action' => 'upsert',
                'payload' => [['id' => $this->ids->get($order), 'isTest' => !$isTest]],
            ],
        ]);

        $this->assertApiErrors([self::WRITE_PROTECTED_ERROR]);
        static::assertSame($isTest, $this->isTest($order));
    }

    /**
     * @return iterable<string, array{order: string, isTest: bool}>
     */
    public static function orderProvider(): iterable
    {
        yield 'a live order does not become a test order' => [
            'order' => 'live-order',
            'isTest' => false,
        ];

        yield 'a test order does not become a live order' => [
            'order' => 'test-order',
            'isTest' => true,
        ];
    }

    private function isTest(string $order): bool
    {
        return (bool) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT is_test FROM `order` WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($this->ids->get($order))],
        );
    }
}

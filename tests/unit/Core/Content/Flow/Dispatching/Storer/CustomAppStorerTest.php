<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Flow\Dispatching\Storer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\Action\FlowMailVariables;
use Shopware\Core\Content\Flow\Dispatching\Aware\MessageAware;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Dispatching\Storer\CustomAppStorer;
use Shopware\Core\Content\Flow\Dispatching\Storer\MailStorer;
use Shopware\Core\Content\Flow\Dispatching\Storer\ScalarValuesStorer;
use Shopware\Core\Content\Test\Flow\TestFlowBusinessEvent;
use Shopware\Core\Framework\App\Event\CustomAppEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\CustomerAware;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\Framework\Event\MailAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(CustomAppStorer::class)]
class CustomAppStorerTest extends TestCase
{
    private CustomAppStorer $customAppStorer;

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->customAppStorer = new CustomAppStorer();
    }

    public function testStoreWithAwareAndEmptyCustomData(): void
    {
        $event = new CustomAppEvent('custom_app_event', [], $this->context);

        $stored = [];
        $stored = $this->customAppStorer->store($event, $stored);
        static::assertCount(0, $stored);
    }

    public function testStoreWithAware(): void
    {
        $customerId = Uuid::randomHex();

        $data = [
            'eventName' => 'swag.before.open_the_doors',
            CustomerAware::CUSTOMER_ID => $customerId,
            ScalarValuesAware::STORE_VALUES => [
                CustomerAware::CUSTOMER_ID => $customerId,
            ],
        ];

        $event = new CustomAppEvent('custom_app_event', $data, $this->context);

        $stored = [];
        $stored = $this->customAppStorer->store($event, $stored);
        static::assertEquals($data, $stored);
    }

    public function testStoreWithScalarAware(): void
    {
        $customerId = Uuid::randomHex();

        $data = [
            FlowMailVariables::SHOP_NAME => 'shopware',
            FlowMailVariables::RESET_URL => 'http://shopware.test',
            CustomerAware::CUSTOMER_ID => $customerId,
        ];

        $expected = [
            CustomerAware::CUSTOMER_ID => $customerId,
            FlowMailVariables::SHOP_NAME => 'shopware',
            FlowMailVariables::RESET_URL => 'http://shopware.test',
            ScalarValuesAware::STORE_VALUES => [
                FlowMailVariables::SHOP_NAME => 'shopware',
                FlowMailVariables::RESET_URL => 'http://shopware.test',
                CustomerAware::CUSTOMER_ID => $customerId,
            ],
        ];

        $event = new CustomAppEvent('custom_app_event', $data, $this->context);

        $stored = [];
        $stored = $this->customAppStorer->store($event, $stored);

        static::assertEquals($expected, $stored);
    }

    public function testStoredMailStructIsRestoredAsMailRecipientStruct(): void
    {
        $salesChannelId = Uuid::randomHex();
        $event = new CustomAppEvent('custom_app_event', [
            MailAware::MAIL_STRUCT => [
                'recipients' => ['test@example.com' => 'Test'],
                'bcc' => 'bcc@example.com',
            ],
            MailAware::SALES_CHANNEL_ID => $salesChannelId,
            FlowMailVariables::SHOP_NAME => 'shopware',
        ], $this->context);

        $stored = $this->customAppStorer->store($event, []);

        static::assertArrayHasKey(MailAware::MAIL_STRUCT, $stored);
        static::assertArrayNotHasKey(MailAware::MAIL_STRUCT, $stored[ScalarValuesAware::STORE_VALUES]);

        $flow = new StorableFlow('custom_app_event', $this->context, $stored);
        (new MailStorer())->restore($flow);
        (new ScalarValuesStorer())->restore($flow);

        $mailStruct = $flow->getData(MailAware::MAIL_STRUCT);
        static::assertInstanceOf(MailRecipientStruct::class, $mailStruct);
        static::assertSame(['test@example.com' => 'Test'], $mailStruct->getRecipients());
        static::assertSame('bcc@example.com', $mailStruct->getBcc());
        static::assertSame($salesChannelId, $flow->getData(MailAware::SALES_CHANNEL_ID));
        static::assertSame('shopware', $flow->getData(FlowMailVariables::SHOP_NAME));
    }

    public function testStoreKeepsReservedKeysOutOfTopLevel(): void
    {
        $customerId = Uuid::randomHex();

        $data = [
            MessageAware::MESSAGE => 'hello',
            CustomerAware::CUSTOMER_ID => $customerId,
        ];

        $event = new CustomAppEvent('custom_app_event', $data, $this->context);

        $stored = $this->customAppStorer->store($event, []);

        static::assertSame([
            ScalarValuesAware::STORE_VALUES => $data,
            CustomerAware::CUSTOMER_ID => $customerId,
        ], $stored);
    }

    public function testStoreWithNotAware(): void
    {
        $event = new TestFlowBusinessEvent($this->context);

        $stored = [];
        $stored = $this->customAppStorer->store($event, $stored);
        static::assertCount(0, $stored);
    }
}

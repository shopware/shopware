<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Mail\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Mail\Subscriber\TestOrderMailSubscriber;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeValidateEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(TestOrderMailSubscriber::class)]
class TestOrderMailSubscriberTest extends TestCase
{
    public function testSubscribesToTheEventBeforeTheMailIsValidated(): void
    {
        static::assertSame(
            [MailBeforeValidateEvent::class => 'markSubject'],
            TestOrderMailSubscriber::getSubscribedEvents()
        );
    }

    /**
     * @param array<string, mixed> $templateData
     */
    #[DataProvider('subjectProvider')]
    public function testMarksTheSubjectOfMailsAboutATestOrder(array $templateData, string $subject, string $expectedSubject): void
    {
        $event = new MailBeforeValidateEvent(['subject' => $subject], Context::createDefaultContext(), $templateData);

        (new TestOrderMailSubscriber())->markSubject($event);

        static::assertSame($expectedSubject, $event->getData()['subject'] ?? null);
    }

    /**
     * @return iterable<string, array{templateData: array<string, mixed>, subject: string, expectedSubject: string}>
     */
    public static function subjectProvider(): iterable
    {
        yield 'a mail about a test order gets the prefix in front of the subject template' => [
            'templateData' => ['order' => self::order(isTest: true)],
            'subject' => 'Order confirmation {{ order.orderNumber }}',
            'expectedSubject' => '[TEST] Order confirmation {{ order.orderNumber }}',
        ];

        yield 'a test order sent to the Admin API as an array gets the prefix too' => [
            'templateData' => ['order' => ['orderNumber' => '10001', 'isTest' => true]],
            'subject' => 'Order confirmation',
            'expectedSubject' => '[TEST] Order confirmation',
        ];

        yield 'a subject that already has the prefix gets it only once' => [
            'templateData' => ['order' => self::order(isTest: true)],
            'subject' => '[TEST] Order confirmation',
            'expectedSubject' => '[TEST] Order confirmation',
        ];

        yield 'a mail about a live order keeps its subject' => [
            'templateData' => ['order' => self::order(isTest: false)],
            'subject' => 'Order confirmation',
            'expectedSubject' => 'Order confirmation',
        ];

        yield 'a live order sent to the Admin API as an array keeps its subject' => [
            'templateData' => ['order' => ['orderNumber' => '10001']],
            'subject' => 'Order confirmation',
            'expectedSubject' => 'Order confirmation',
        ];

        yield 'a mail about no order keeps its subject' => [
            'templateData' => ['customer' => ['firstName' => 'Max']],
            'subject' => 'Welcome',
            'expectedSubject' => 'Welcome',
        ];

        yield 'an empty subject stays empty for the validation to reject it' => [
            'templateData' => ['order' => self::order(isTest: true)],
            'subject' => '',
            'expectedSubject' => '',
        ];
    }

    public function testAMissingSubjectStaysMissingForTheValidationToRejectIt(): void
    {
        $event = new MailBeforeValidateEvent(['contentPlain' => 'Hello'], Context::createDefaultContext(), ['order' => self::order(isTest: true)]);

        (new TestOrderMailSubscriber())->markSubject($event);

        static::assertSame(['contentPlain' => 'Hello'], $event->getData());
    }

    private static function order(bool $isTest): OrderEntity
    {
        $order = new OrderEntity();
        $order->setIsTest($isTest);

        return $order;
    }
}

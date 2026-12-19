<?php declare(strict_types=1);

namespace Shopware\Core\Content\Mail\Subscriber;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeValidateEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Marks the subject of every mail about a test order, also of customized templates.
 * The mails still go out, so merchants can test them.
 *
 * @internal
 */
#[Package('after-sales')]
class TestOrderMailSubscriber implements EventSubscriberInterface
{
    private const SUBJECT_PREFIX = '[TEST] ';

    public static function getSubscribedEvents(): array
    {
        return [
            MailBeforeValidateEvent::class => 'markSubject',
        ];
    }

    public function markSubject(MailBeforeValidateEvent $event): void
    {
        $order = $event->getTemplateData()['order'] ?? null;

        // template data sent to the Admin API carries the order as an array
        $isTestOrder = $order instanceof OrderEntity ? $order->isTest() : \is_array($order) && ($order['isTest'] ?? false) === true;

        if (!$isTestOrder) {
            return;
        }

        $subject = $event->getData()['subject'] ?? null;

        // the subject is validated after this event, a prefix must not turn a missing one into a valid one
        if (!\is_string($subject) || $subject === '' || str_starts_with($subject, self::SUBJECT_PREFIX)) {
            return;
        }

        $event->addData('subject', self::SUBJECT_PREFIX . $subject);
    }
}

<?php declare(strict_types=1);

namespace Shopware\Core\Content\Mail\Subscriber;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeValidateEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Marks mails about test orders in the subject, so that customized templates are covered too.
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

        // the Admin API can pass the order as an array
        $isTestOrder = $order instanceof OrderEntity ? $order->isTest() : \is_array($order) && ($order['isTest'] ?? false) === true;

        if (!$isTestOrder) {
            return;
        }

        $subject = $event->getData()['subject'] ?? null;

        // with the prefix, a missing subject would pass the validation that follows
        if (!\is_string($subject) || $subject === '' || str_starts_with($subject, self::SUBJECT_PREFIX)) {
            return;
        }

        $event->addData('subject', self::SUBJECT_PREFIX . $subject);
    }
}

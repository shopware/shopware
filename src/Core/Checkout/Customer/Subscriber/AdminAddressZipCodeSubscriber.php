<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Subscriber;

use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressDefinition;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCode;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('checkout')]
final readonly class AdminAddressZipCodeSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private WriteOutcome $writeOutcome,
        private ValidatorInterface $validator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PreWriteValidationEvent::class => 'validate',
        ];
    }

    public function validate(PreWriteValidationEvent $event): void
    {
        if ($event->getContext()->getScope() !== Context::CRUD_API_SCOPE) {
            return;
        }

        $source = $event->getContext()->getSource();

        if (!$source instanceof AdminApiSource || !$source->isDirectUser()) {
            return;
        }

        $violations = new ConstraintViolationList();

        $this->addViolations($event, CustomerAddressDefinition::ENTITY_NAME, $violations);
        $this->addViolations($event, OrderAddressDefinition::ENTITY_NAME, $violations);

        if ($violations->count() === 0) {
            return;
        }

        $event->getExceptions()->add(new WriteConstraintViolationException($violations));
    }

    private function addViolations(
        PreWriteValidationEvent $event,
        string $entityName,
        ConstraintViolationList $violations,
    ): void {
        $commands = $event->getCommandsForEntity($entityName);

        $rows = $this->writeOutcome->resultingRows(
            $commands,
            ['country_id', 'zipcode']
        );

        foreach ($rows as $row) {
            $countryId = $row->getResultingValue('country_id');
            $countryId = \is_string($countryId) ? Uuid::fromBytesToHex($countryId) : null;

            $context = $this->validator->startContext()->atPath($row->path . '/zipcode');

            try {
                $context->validate($row->getResultingValue('zipcode'), new CustomerZipCode(countryId: $countryId));
            } catch (CustomerException $exception) {
                if ($exception->getErrorCode() !== CustomerException::COUNTRY_NOT_FOUND) {
                    throw $exception;
                }

                continue;
            }

            $violations->addAll($context->getViolations());
        }
    }
}

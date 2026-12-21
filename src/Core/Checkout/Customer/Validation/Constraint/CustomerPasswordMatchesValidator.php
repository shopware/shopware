<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Validation\Constraint;

use Shopware\Core\Checkout\Customer\Exception\BadCredentialsException;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

#[Package('checkout')]
class CustomerPasswordMatchesValidator extends ConstraintValidator
{
    /**
     * @internal
     */
    public function __construct(
        private readonly AccountService $accountService,
        private readonly RateLimiter $rateLimiter,
    ) {
    }

    public function validate(mixed $password, Constraint $constraint): void
    {
        if (!$constraint instanceof CustomerPasswordMatches) {
            return;
        }

        $context = $constraint->getSalesChannelContext();

        $customer = $context->getCustomer();

        if (!$customer) {
            $this->context->buildViolation($constraint->getMessage())
                ->setCode(CustomerPasswordMatches::CUSTOMER_PASSWORD_NOT_CORRECT)
                ->addViolation();

            return;
        }

        $this->rateLimiter->ensureAccepted(RateLimiter::CUSTOMER_PASSWORD, $customer->getId());

        try {
            $this->accountService->getCustomerByLogin(
                $customer->getEmail(),
                (string) $password,
                $context
            );

            $this->rateLimiter->reset(RateLimiter::CUSTOMER_PASSWORD, $customer->getId());
        } catch (BadCredentialsException) {
            $this->context->buildViolation($constraint->getMessage())
                ->setCode(CustomerPasswordMatches::CUSTOMER_PASSWORD_NOT_CORRECT)
                ->addViolation();
        }
    }
}

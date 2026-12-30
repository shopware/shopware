<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\SalesChannel;

use Shopware\Core\Checkout\Customer\Extension\ResetPasswordRouteExtension;
use Shopware\Core\Checkout\Customer\Service\CustomerRecoveryService;
use Shopware\Core\Checkout\Customer\Validation\FieldEqualityValidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Validation\BuildValidationEvent;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidationFactoryInterface;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SuccessResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class ResetPasswordRoute extends AbstractResetPasswordRoute
{
    /**
     * @internal
     */
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly DataValidator $validator,
        private readonly RequestStack $requestStack,
        private readonly RateLimiter $rateLimiter,
        private readonly DataValidationFactoryInterface $passwordValidationFactory,
        private readonly ExtensionDispatcher $extensions,
        private readonly CustomerRecoveryService $customerRecoveryService,
    ) {
    }

    public function getDecorated(): AbstractResetPasswordRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[Route(path: '/store-api/account/recovery-password-confirm', name: 'store-api.account.recovery.password', methods: ['POST'])]
    public function resetPassword(RequestDataBag $data, SalesChannelContext $context): SuccessResponse
    {
        return $this->extensions->publish(
            name: ResetPasswordRouteExtension::NAME,
            extension: new ResetPasswordRouteExtension($data, $context),
            function: $this->_resetPassword(...),
        );
    }

    private function _resetPassword(RequestDataBag $data, SalesChannelContext $context): SuccessResponse
    {
        $this->validateResetPassword($data, $context);

        $request = $this->requestStack->getMainRequest();
        $clientIp = RateLimitKey::getNetworkKey($request?->getClientIp());
        if ($request !== null) {
            $this->rateLimiter->ensureAccepted(RateLimiter::CUSTOMER_RECOVERY_TOKEN, $clientIp);
        }

        $customer = $this->customerRecoveryService->resetPassword($data->get('hash'), $data->get('newPassword'), $context->getContext());

        // reset login and pw-reset limit when password was changed
        if ($request !== null) {
            $accountKey = $customer->getId();
            $cacheKey = $accountKey . '-' . $clientIp;

            $this->rateLimiter->reset(RateLimiter::LOGIN_ROUTE, $cacheKey);
            $this->rateLimiter->resetIfConfigured(RateLimiter::LOGIN_USER, $accountKey);
            $this->rateLimiter->resetIfConfigured(RateLimiter::LOGIN_CLIENT, $clientIp);
            $this->rateLimiter->reset(RateLimiter::RESET_PASSWORD, $cacheKey);
            $this->rateLimiter->resetIfConfigured(RateLimiter::RESET_PASSWORD_USER, $accountKey);
        }

        return new SuccessResponse();
    }

    /**
     * @throws ConstraintViolationException
     */
    private function validateResetPassword(DataBag $data, SalesChannelContext $context): void
    {
        $definition = new DataValidationDefinition('customer.password.update');

        $definition->add('hash', new NotBlank(), new Type('string'));

        $passwordDefinition = $this->passwordValidationFactory->update($context);
        $definition->add('newPassword', new EqualTo(propertyPath: 'newPasswordConfirm'), ...$passwordDefinition->getProperty('password'));

        $this->dispatchValidationEvent($definition, $data, $context->getContext());

        $this->validator->validate($data->all(), $definition);

        FieldEqualityValidator::validate($data->all(), 'newPassword', $definition);
    }

    private function dispatchValidationEvent(DataValidationDefinition $definition, DataBag $data, Context $context): void
    {
        $validationEvent = new BuildValidationEvent($definition, $data, $context);
        $this->eventDispatcher->dispatch($validationEvent, $validationEvent->getName());
    }
}

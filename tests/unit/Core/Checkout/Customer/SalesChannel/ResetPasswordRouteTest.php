<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Extension\ResetPasswordRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\ResetPasswordRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidationFactoryInterface;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SuccessResponse;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraint;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ResetPasswordRoute::class)]
class ResetPasswordRouteTest extends TestCase
{
    /**
     * @param list<Constraint> $constraints
     * @param array<string, string> $confirmationData
     */
    #[DataProviderExternal(FieldEqualityValidationCases::class, 'provideCases')]
    public function testChecksConfirmationAgainstValidationDefinition(array $constraints, array $confirmationData, ?string $expectedMessage): void
    {
        $field = 'newPassword';
        $dispatcher = FieldEqualityValidationCases::createValidationDispatcher('framework.validation.customer.password.update', $field, $constraints);
        $customer = $this->createCustomer();
        $customer->setDoubleOptInRegistration(false);
        $recovery = new CustomerRecoveryEntity();
        $recovery->setId(Uuid::randomHex());
        $recovery->setCustomer($customer);
        $recovery->setCreatedAt(new \DateTimeImmutable());

        $customerRepository = StaticEntityRepository::of(CustomerCollection::class);
        $passwordValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $passwordValidationFactory->method('update')->willReturn(new DataValidationDefinition());

        $route = new ResetPasswordRoute(
            $customerRepository,
            StaticEntityRepository::of(CustomerRecoveryCollection::class, [
                new CustomerRecoveryCollection([$recovery]),
                new CustomerRecoveryCollection([$recovery]),
            ]),
            $dispatcher,
            static::createStub(DataValidator::class),
            new RequestStack(),
            static::createStub(RateLimiter::class),
            $passwordValidationFactory,
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $data = [
            $field => FieldEqualityValidationCases::VALUE,
            'hash' => 'valid-hash',
            ...$confirmationData,
        ];

        try {
            $route->resetPassword(new RequestDataBag($data), Generator::generateSalesChannelContext());
        } catch (ConstraintViolationException $exception) {
            $violations = $exception->getViolations();
            static::assertCount(1, $violations);
            $violation = $violations->get(0);
            static::assertSame($field, $violation->getPropertyPath());
            static::assertSame($expectedMessage, $violation->getMessage());

            return;
        }

        static::assertNull($expectedMessage);
        static::assertCount(1, $customerRepository->updates);
    }

    public function testResetsAllRateLimitersOnPasswordReset(): void
    {
        $email = " \u{00A0}Customer@Example.com\u{3000}  ";
        $ip = '10.0.0.1';
        $hash = 'valid-hash';
        $customerId = Uuid::randomHex();
        $recoveryId = Uuid::randomHex();
        $expectedEmailKey = 'customer@example.com';
        $expectedCombinedKey = $expectedEmailKey . '-' . $ip;

        $customer = new CustomerEntity();
        $customer->setId($customerId);
        $customer->setEmail($email);
        $customer->setDoubleOptInRegistration(false);

        $recovery = new CustomerRecoveryEntity();
        $recovery->setId($recoveryId);
        $recovery->setCustomer($customer);
        $recovery->setCreatedAt(new \DateTimeImmutable());

        $recoveryCollection = new CustomerRecoveryCollection([$recovery]);

        $customerRecoveryRepository = static::createStub(EntityRepository::class);
        $customerRecoveryRepository->method('search')
            ->willReturn(new EntitySearchResult(
                'customer_recovery',
                1,
                $recoveryCollection,
                null,
                new Criteria(),
                static::createStub(SalesChannelContext::class)->getContext()
            ));

        $customerRepository = static::createStub(EntityRepository::class);

        $resetCalls = [];
        $resetIfConfiguredCalls = [];

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->exactly(2))
            ->method('reset')
            ->willReturnCallback(function (string $route, string $key) use (&$resetCalls): void {
                $resetCalls[] = [$route, $key];
            });
        $rateLimiter->expects($this->exactly(3))
            ->method('resetIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$resetIfConfiguredCalls): void {
                $resetIfConfiguredCalls[] = [$route, $key];
            });

        $mainRequest = new Request(server: ['REMOTE_ADDR' => $ip]);
        $requestStack = new RequestStack();
        $requestStack->push($mainRequest);

        $passwordValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $passwordValidationFactory->method('update')->willReturn(new DataValidationDefinition());

        $route = new ResetPasswordRoute(
            $customerRepository,
            $customerRecoveryRepository,
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            $requestStack,
            $rateLimiter,
            $passwordValidationFactory,
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = $this->createMock(SalesChannelContext::class);
        $context->expects($this->exactly(5))->method('getContext')->willReturn(Context::createDefaultContext());

        $route->resetPassword(
            new RequestDataBag([
                'hash' => $hash,
                'newPassword' => 'newPass123!',
                'newPasswordConfirm' => 'newPass123!',
            ]),
            $context,
        );

        static::assertSame([
            [RateLimiter::LOGIN_ROUTE, $expectedCombinedKey],
            [RateLimiter::RESET_PASSWORD, $expectedCombinedKey],
        ], $resetCalls);

        static::assertSame([
            [RateLimiter::LOGIN_USER, $expectedEmailKey],
            [RateLimiter::LOGIN_CLIENT, $ip],
            [RateLimiter::RESET_PASSWORD_USER, $expectedEmailKey],
        ], $resetIfConfiguredCalls);
    }

    public function testConfirmsUnconfirmedDoubleOptInCustomerOnPasswordReset(): void
    {
        $now = new \DateTimeImmutable('2026-05-30 12:00:00');

        $customer = $this->createCustomer();
        $customer->setDoubleOptInRegistration(true);

        $customerUpdate = $this->resetPasswordAndReturnCustomerUpdate($customer, new MockClock($now));

        static::assertArrayHasKey('doubleOptInConfirmDate', $customerUpdate);
        static::assertEquals($now, $customerUpdate['doubleOptInConfirmDate']);
    }

    public function testDoesNotConfirmCustomerWithoutDoubleOptInRegistrationOnPasswordReset(): void
    {
        $customer = $this->createCustomer();
        $customer->setDoubleOptInRegistration(false);

        $customerUpdate = $this->resetPasswordAndReturnCustomerUpdate($customer);

        static::assertArrayNotHasKey('doubleOptInConfirmDate', $customerUpdate);
    }

    public function testDoesNotOverwriteExistingDoubleOptInConfirmationOnPasswordReset(): void
    {
        $customer = $this->createCustomer();
        $customer->setDoubleOptInRegistration(true);
        $customer->setDoubleOptInConfirmDate(new \DateTimeImmutable('2026-05-29 12:00:00'));

        $customerUpdate = $this->resetPasswordAndReturnCustomerUpdate($customer);

        static::assertArrayNotHasKey('doubleOptInConfirmDate', $customerUpdate);
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $response = new SuccessResponse();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('reset-password-route.reset-password.pre', static function (ResetPasswordRouteExtension $extension) use ($data, $context, $response): void {
            static::assertSame(['data' => $data, 'context' => $context], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new ResetPasswordRoute(
            static::createStub(EntityRepository::class),
            static::createStub(EntityRepository::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            static::createStub(RequestStack::class),
            static::createStub(RateLimiter::class),
            static::createStub(DataValidationFactoryInterface::class),
            static::createStub(ClockInterface::class),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->resetPassword($data, $context));
    }

    private function createCustomer(): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setEmail('customer@example.com');

        return $customer;
    }

    /**
     * @return array<string, mixed>
     */
    private function resetPasswordAndReturnCustomerUpdate(CustomerEntity $customer, ?MockClock $clock = null): array
    {
        $hash = 'valid-hash';
        $recovery = new CustomerRecoveryEntity();
        $recovery->setId(Uuid::randomHex());
        $recovery->setHash($hash);
        $recovery->setCustomer($customer);
        $recovery->setCreatedAt(new \DateTimeImmutable());

        $customerRecoveryRepository = static::createStub(EntityRepository::class);
        $customerRecoveryRepository->method('search')
            ->willReturn(new EntitySearchResult(
                'customer_recovery',
                1,
                new CustomerRecoveryCollection([$recovery]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            ));
        $customerRecoveryRepository->method('delete')
            ->willReturn(new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection(), []));

        $customerUpdate = null;
        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->expects($this->once())
            ->method('update')
            ->willReturnCallback(function (array $updates) use (&$customerUpdate): EntityWrittenContainerEvent {
                $customerUpdate = $updates[0];

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection(), []);
            });

        $passwordValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $passwordValidationFactory->method('update')->willReturn(new DataValidationDefinition());

        $route = new ResetPasswordRoute(
            $customerRepository,
            $customerRecoveryRepository,
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            new RequestStack(),
            static::createStub(RateLimiter::class),
            $passwordValidationFactory,
            $clock ?? new MockClock(),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        $route->resetPassword(
            new RequestDataBag([
                'hash' => $hash,
                'newPassword' => 'newPass123!',
                'newPasswordConfirm' => 'newPass123!',
            ]),
            $context,
        );

        static::assertIsArray($customerUpdate);

        return $customerUpdate;
    }
}

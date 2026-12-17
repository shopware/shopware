<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\Extension\SendPasswordRecoveryMailRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\SendPasswordRecoveryMailRoute;
use Shopware\Core\Checkout\Customer\Service\CustomerAccountLookup;
use Shopware\Core\Checkout\Customer\Service\CustomerRecoveryService;
use Shopware\Core\Framework\Api\Context\AdminSalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SuccessResponse;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SendPasswordRecoveryMailRoute::class)]
class SendPasswordRecoveryMailRouteTest extends TestCase
{
    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
    }

    /**
     * @param list<Constraint> $constraints
     * @param array<string, string> $confirmationData
     */
    #[DataProviderExternal(FieldEqualityValidationCases::class, 'provideCases')]
    public function testChecksConfirmationAgainstValidationDefinition(array $constraints, array $confirmationData, ?string $expectedMessage): void
    {
        $field = 'email';
        $dispatcher = FieldEqualityValidationCases::createValidationDispatcher('framework.validation.customer.email.recover', $field, $constraints);
        $route = new SendPasswordRecoveryMailRoute(
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class, [[]])),
            $dispatcher,
            static::createStub(DataValidator::class),
            static::createStub(RequestStack::class),
            static::createStub(RateLimiter::class),
            new ExtensionDispatcher(new EventDispatcher()),
            static::createStub(CustomerRecoveryService::class),
        );

        $data = [
            $field => FieldEqualityValidationCases::VALUE,
            ...$confirmationData,
        ];

        try {
            $response = $route->sendRecoveryMail(new RequestDataBag($data), $this->context, validateStorefrontUrl: false);
        } catch (ConstraintViolationException $exception) {
            $violations = $exception->getViolations();
            static::assertCount(1, $violations);
            $violation = $violations->get(0);
            static::assertSame($field, $violation->getPropertyPath());
            static::assertSame($expectedMessage, $violation->getMessage());

            return;
        }

        static::assertNull($expectedMessage);
        static::assertSame(200, $response->getStatusCode());
    }

    public function testInvalidRecoveryEmailUsesDefaultValidationMessage(): void
    {
        $route = new SendPasswordRecoveryMailRoute(
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class)),
            new EventDispatcher(),
            new DataValidator(Validation::createValidator()),
            new RequestStack(),
            static::createStub(RateLimiter::class),
            new ExtensionDispatcher(new EventDispatcher()),
            static::createStub(CustomerRecoveryService::class),
        );

        try {
            $route->sendRecoveryMail(new RequestDataBag(['email' => 'invalid']), $this->context, validateStorefrontUrl: false);
            static::fail('Expected invalid email to be rejected.');
        } catch (ConstraintViolationException $exception) {
            $violations = $exception->getViolations('/email');
            static::assertCount(1, $violations);
            static::assertSame((new Email())->message, $violations->get(0)->getMessageTemplate());
        }
    }

    public function testStartsTheRecoveryForTheCustomerFoundByEmail(): void
    {
        $customerRepository = StaticEntityRepository::of(CustomerCollection::class, [['customer-id']]);

        $recoveryService = $this->createMock(CustomerRecoveryService::class);
        $recoveryService->expects($this->once())
            ->method('generateRecovery')
            ->with('customer-id', $this->context, 'https://test.example.dev');

        $data = new RequestDataBag();
        $data->set('email', 'test@test.dev');
        $data->set('storefrontUrl', 'https://test.example.dev');

        $response = $this->createRoute($customerRepository, $recoveryService)->sendRecoveryMail($data, $this->context);

        static::assertTrue($response->getObject()->getVars()['success']);
    }

    public function testSucceedsSilentlyWhenNoCustomerMatchesTheEmail(): void
    {
        $customerRepository = StaticEntityRepository::of(CustomerCollection::class, [[]]);

        $recoveryService = $this->createMock(CustomerRecoveryService::class);
        $recoveryService->expects($this->never())->method('generateRecovery');

        $data = new RequestDataBag();
        $data->set('email', 'foo@foo');

        $response = $this->createRoute($customerRepository, $recoveryService)->sendRecoveryMail($data, $this->context);

        static::assertTrue($response->getObject()->getVars()['success']);
    }

    #[DataProvider('clientIpProvider')]
    public function testRateLimitersAreCalledWithCorrectKeys(string $ip, string $expectedClientKey): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => $ip]));

        $calls = [];
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->exactly(2))
            ->method('ensureAccepted')
            ->willReturnCallback(function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });
        $rateLimiter->expects($this->once())
            ->method('ensureAcceptedIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });

        $route = $this->createRoute(
            StaticEntityRepository::of(CustomerCollection::class, [[]]),
            static::createStub(CustomerRecoveryService::class),
            $rateLimiter,
            $requestStack,
        );

        $route->sendRecoveryMail(new RequestDataBag(['email' => " \u{00A0}Test@Test.DEV\u{3000}  "]), $this->context, false);

        static::assertSame([
            [RateLimiter::RESET_PASSWORD_CLIENT, $expectedClientKey],
            [RateLimiter::RESET_PASSWORD, 'email-' . RateLimitKey::getIdentifierKey('test@test.dev') . '-' . $expectedClientKey],
            [RateLimiter::RESET_PASSWORD_USER, 'email-' . RateLimitKey::getIdentifierKey('test@test.dev')],
        ], $calls);
    }

    public static function clientIpProvider(): \Generator
    {
        yield 'IPv4 is kept' => ['10.0.0.1', '10.0.0.1'];
        yield 'IPv6 is grouped by /64' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::'];
        yield 'IPv4 mapped in IPv6 is kept' => ['::ffff:192.0.2.10', '::ffff:192.0.2.10'];
    }

    public function testMailSentByAdminSkipsTheClientLimit(): void
    {
        $ip = '10.0.0.1';
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => $ip]));

        $calls = [];
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->willReturnCallback(function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });
        $rateLimiter->expects($this->once())
            ->method('ensureAcceptedIfConfigured')
            ->willReturnCallback(function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });

        $route = $this->createRoute(
            StaticEntityRepository::of(CustomerCollection::class, [[]]),
            static::createStub(CustomerRecoveryService::class),
            $rateLimiter,
            $requestStack,
        );

        $adminContext = Generator::generateSalesChannelContext(
            baseContext: new Context(new AdminSalesChannelApiSource(TestDefaults::SALES_CHANNEL, Context::createDefaultContext())),
        );

        $route->sendRecoveryMail(new RequestDataBag(['email' => 'guest@example.com']), $adminContext, false);

        static::assertSame([
            [RateLimiter::RESET_PASSWORD, 'email-' . RateLimitKey::getIdentifierKey('guest@example.com') . '-' . $ip],
            [RateLimiter::RESET_PASSWORD_USER, 'email-' . RateLimitKey::getIdentifierKey('guest@example.com')],
        ], $calls);
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag();
        $response = new SuccessResponse();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('send-password-recovery-mail-route.send-recovery-mail.pre', function (SendPasswordRecoveryMailRouteExtension $extension) use ($data, $response): void {
            static::assertSame(['data' => $data, 'context' => $this->context, 'validateStorefrontUrl' => true], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new SendPasswordRecoveryMailRoute(
            new CustomerAccountLookup(StaticEntityRepository::of(CustomerCollection::class)),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            static::createStub(RequestStack::class),
            static::createStub(RateLimiter::class),
            new ExtensionDispatcher($dispatcher),
            static::createStub(CustomerRecoveryService::class),
        );

        static::assertSame($response, $route->sendRecoveryMail($data, $this->context, true));
    }

    /**
     * @param StaticEntityRepository<CustomerCollection> $customerRepository
     */
    private function createRoute(
        StaticEntityRepository $customerRepository,
        CustomerRecoveryService $recoveryService,
        ?RateLimiter $rateLimiter = null,
        ?RequestStack $requestStack = null,
    ): SendPasswordRecoveryMailRoute {
        return new SendPasswordRecoveryMailRoute(
            new CustomerAccountLookup($customerRepository),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            $requestStack ?? static::createStub(RequestStack::class),
            $rateLimiter ?? static::createStub(RateLimiter::class),
            new ExtensionDispatcher(new EventDispatcher()),
            $recoveryService,
        );
    }
}

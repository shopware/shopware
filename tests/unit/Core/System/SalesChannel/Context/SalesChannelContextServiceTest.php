<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Context;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RuleAreas;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextCreatedEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelContextService::class)]
class SalesChannelContextServiceTest extends TestCase
{
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
    }

    public function testTokenExpired(): void
    {
        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn(['expired' => true]);

        $expiredToken = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();
        $context->setRuleIds(['rule-1', 'rule-2']);
        $context->setAreaRuleIds([RuleAreas::PRODUCT_AREA => ['rule-1'], RuleAreas::PROMOTION_AREA => ['rule-2']]);

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->with(
                static::logicalNot(static::equalTo($expiredToken)),
                TestDefaults::SALES_CHANNEL,
                [
                    SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                    'expired' => true,
                ]
            )
            ->willReturn($context);

        $cart = new Cart($expiredToken);
        $cart->setRuleIds(['rule-1', 'rule-2']);

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator
            ->expects($this->once())
            ->method('calculateNew')
            ->with(static::logicalNot(static::equalTo($expiredToken)), $context)
            ->willReturn($cart);

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('setCart')
            ->with($cart);

        $request = $this->setupSessionAndRequest();

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            $persister,
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $expiredToken, Defaults::LANGUAGE_SYSTEM));

        $session = $request->getSession();

        static::assertSame($context->getRuleIds(), $session->get(SalesChannelContextService::RULE_IDS));
        static::assertSame($context->getAreaRuleIds(), $session->get(SalesChannelContextService::AREA_RULE_IDS));
    }

    public function testTokenNotExpired(): void
    {
        $customerId = Uuid::randomHex();
        $noneExpiringToken = Uuid::randomHex();

        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn(['expired' => false, SalesChannelContextService::CUSTOMER_ID => $customerId]);

        $context = Generator::generateSalesChannelContext();

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->with(
                $noneExpiringToken,
                TestDefaults::SALES_CHANNEL,
                [
                    SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                    SalesChannelContextService::CUSTOMER_ID => $customerId,
                    'expired' => false,
                ]
            )
            ->willReturn($context);

        $cart = new Cart($noneExpiringToken);
        $cart->setRuleIds(['rule-3', 'rule-4']);

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator
            ->expects($this->once())
            ->method('calculateByToken')
            ->with($noneExpiringToken, $context)
            ->willReturn($cart);

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('setCart')
            ->with($cart);

        $this->setupSessionAndRequest();

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            $persister,
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $noneExpiringToken, Defaults::LANGUAGE_SYSTEM));
    }

    public function testNewTokenSkipsContextPersisterLoadAndCalculatesNewCart(): void
    {
        $newToken = Uuid::randomHex();

        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->never())->method('load');

        $context = Generator::generateSalesChannelContext();

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->with(
                $newToken,
                TestDefaults::SALES_CHANNEL,
                [
                    SalesChannelContextService::LANGUAGE_ID => Defaults::LANGUAGE_SYSTEM,
                ]
            )
            ->willReturn($context);

        $cart = new Cart($newToken);

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator->expects($this->never())->method('calculateByToken');
        $cartCalculator->expects($this->once())
            ->method('calculateNew')
            ->with($newToken, $context)
            ->willReturn($cart);

        $cartService = $this->createMock(CartService::class);
        $cartService->expects($this->once())->method('setCart')->with($cart);

        $this->setupSessionAndRequest();

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            $persister,
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $parameters = new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $newToken, Defaults::LANGUAGE_SYSTEM);
        $parameters->setIsNewToken(true);

        static::assertSame($context, $service->get($parameters));
    }

    #[DataProvider('stalePersistedOptionProvider')]
    public function testFallsBackWhenPersistedOptionIsNoLongerAvailable(string $option, SalesChannelException $exception, ?string $fallbackCurrencyId): void
    {
        $token = Uuid::randomHex();
        $staleId = Uuid::randomHex();
        $customerId = Uuid::randomHex();
        $context = Generator::generateSalesChannelContext();
        $session = [
            $option => $staleId,
            SalesChannelContextService::CUSTOMER_ID => $customerId,
        ];
        $call = 0;

        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->once())
            ->method('load')
            ->with($token, TestDefaults::SALES_CHANNEL)
            ->willReturn($session);
        $persister->expects($this->once())
            ->method('save')
            ->with($token, [$option => null], TestDefaults::SALES_CHANNEL, $customerId);

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(function (string $actualToken, string $salesChannelId, array $options) use ($token, $option, $staleId, $exception, $context, $fallbackCurrencyId, &$call): SalesChannelContext {
                static::assertSame($token, $actualToken);
                static::assertSame(TestDefaults::SALES_CHANNEL, $salesChannelId);

                if ($call++ === 0) {
                    static::assertSame($staleId, $options[$option]);

                    throw $exception;
                }

                if ($fallbackCurrencyId !== null) {
                    static::assertSame($fallbackCurrencyId, $options[SalesChannelContextService::CURRENCY_ID]);
                } else {
                    static::assertArrayNotHasKey($option, $options);
                }

                return $context;
            });

        $service = $this->createContextService($factory, $persister, $token);

        static::assertSame($context, $service->get(new SalesChannelContextServiceParameters(
            salesChannelId: TestDefaults::SALES_CHANNEL,
            token: $token,
            currencyId: $fallbackCurrencyId,
        )));
    }

    public static function stalePersistedOptionProvider(): \Generator
    {
        $unavailableLanguageId = Uuid::randomHex();
        yield 'language' => [
            SalesChannelContextService::LANGUAGE_ID,
            SalesChannelException::providedLanguageNotAvailable($unavailableLanguageId, [Defaults::LANGUAGE_SYSTEM]),
            null,
        ];

        yield 'currency' => [
            SalesChannelContextService::CURRENCY_ID,
            SalesChannelException::currencyNotFound(Uuid::randomHex()),
            null,
        ];

        yield 'currency uses domain fallback' => [
            SalesChannelContextService::CURRENCY_ID,
            SalesChannelException::currencyNotFound(Uuid::randomHex()),
            Uuid::randomHex(),
        ];
    }

    public function testFallsBackWhenBothPersistedOptionsAreNoLongerAvailable(): void
    {
        $token = Uuid::randomHex();
        $context = Generator::generateSalesChannelContext();
        $session = [
            SalesChannelContextService::LANGUAGE_ID => Uuid::randomHex(),
            SalesChannelContextService::CURRENCY_ID => Uuid::randomHex(),
        ];
        $persistedOptions = [];

        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn($session);
        $persister->expects($this->exactly(2))
            ->method('save')
            ->willReturnCallback(function (string $actualToken, array $options, string $salesChannelId) use (&$persistedOptions, $token): void {
                static::assertSame($token, $actualToken);
                static::assertSame(TestDefaults::SALES_CHANNEL, $salesChannelId);
                $persistedOptions[] = $options;
            });

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->exactly(3))
            ->method('create')
            ->willReturnCallback(function (string $actualToken, string $salesChannelId, array $options) use ($token, $session, $context): SalesChannelContext {
                static $call = 0;

                static::assertSame($token, $actualToken);
                static::assertSame(TestDefaults::SALES_CHANNEL, $salesChannelId);

                if ($call++ === 0) {
                    static::assertSame($session, $options);

                    throw SalesChannelException::providedLanguageNotAvailable($session[SalesChannelContextService::LANGUAGE_ID], [Defaults::LANGUAGE_SYSTEM]);
                }

                if ($call === 2) {
                    static::assertArrayNotHasKey(SalesChannelContextService::LANGUAGE_ID, $options);
                    static::assertSame($session[SalesChannelContextService::CURRENCY_ID], $options[SalesChannelContextService::CURRENCY_ID]);

                    throw SalesChannelException::currencyNotFound($session[SalesChannelContextService::CURRENCY_ID]);
                }

                static::assertArrayNotHasKey(SalesChannelContextService::LANGUAGE_ID, $options);
                static::assertArrayNotHasKey(SalesChannelContextService::CURRENCY_ID, $options);

                return $context;
            });

        $service = $this->createContextService($factory, $persister, $token);

        static::assertSame($context, $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $token)));
        static::assertSame([
            [SalesChannelContextService::LANGUAGE_ID => null],
            [SalesChannelContextService::CURRENCY_ID => null],
        ], $persistedOptions);
    }

    public function testDoesNotFallbackForExplicitLanguage(): void
    {
        $token = Uuid::randomHex();
        $languageId = Uuid::randomHex();
        $exception = SalesChannelException::providedLanguageNotAvailable($languageId, [Defaults::LANGUAGE_SYSTEM]);

        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn([SalesChannelContextService::LANGUAGE_ID => Uuid::randomHex()]);

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->with($token, TestDefaults::SALES_CHANNEL, [SalesChannelContextService::LANGUAGE_ID => $languageId])
            ->willThrowException($exception);

        $service = $this->createContextService($factory, $persister, $token);

        $this->expectExceptionObject($exception);
        $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $token, $languageId));
    }

    public function testDispatchesSalesChannelContextCreatedEvent(): void
    {
        $token = 'test-token';
        $context = Generator::generateSalesChannelContext();
        $session = ['foo' => 'bar'];

        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn($session);

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->with($token, TestDefaults::SALES_CHANNEL, $session)
            ->willReturn($context);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(new SalesChannelContextCreatedEvent($context, $token, $session));

        $this->setupSessionAndRequest();

        $service = new SalesChannelContextService(
            $factory,
            static::createStub(CartCalculator::class),
            $persister,
            static::createStub(CartService::class),
            $eventDispatcher,
            $this->requestStack,
        );

        $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $token));
    }

    #[DataProvider('skipCartCalculationIfAlreadyDoneAndESISubrequestProvider')]
    public function testSkipCartCalculationIfAlreadyDoneAndESISubrequest(Request $request, bool $hasCart, bool $expectCalculation): void
    {
        $customerId = Uuid::randomHex();
        $token = Uuid::randomHex();
        $cart = new Cart($token);

        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn(['expired' => false, SalesChannelContextService::CUSTOMER_ID => $customerId]);

        $context = Generator::generateSalesChannelContext();

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory
            ->expects($this->once())
            ->method('create')
            ->willReturn($context);

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('hasCart')
            ->with($token)
            ->willReturn($hasCart);

        $cartCalculator = $this->createMock(CartCalculator::class);

        if ($expectCalculation) {
            $cartCalculator
                ->expects($this->once())
                ->method('calculateByToken')
                ->with($token, $context)
                ->willReturn($cart);

            $cartService
                ->expects($this->once())
                ->method('setCart')
                ->with($cart);
        } else {
            $cartCalculator
                ->expects($this->never())
                ->method(static::anything());

            $cartService
                ->expects($this->never())
                ->method('setCart');
        }

        $session = new Session(new MockArraySessionStorage());
        $session->set(SalesChannelContextService::RULE_IDS, ['rule-1', 'rule-2']);
        $session->set(SalesChannelContextService::AREA_RULE_IDS, [RuleAreas::PRODUCT_AREA => ['rule-1'], RuleAreas::PROMOTION_AREA => ['rule-2']]);

        $request->setSession($session);
        $this->requestStack->push($request);

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            $persister,
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $context = $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $token, Defaults::LANGUAGE_SYSTEM));

        static::assertSame($session->get(SalesChannelContextService::RULE_IDS), $context->getRuleIds());
        static::assertSame($session->get(SalesChannelContextService::AREA_RULE_IDS), $context->getAreaRuleIds());
    }

    public static function skipCartCalculationIfAlreadyDoneAndESISubrequestProvider(): \Generator
    {
        yield 'esi request with cart => false' => [new Request(attributes: ['_esi' => true]), true, false];
        yield 'esi request without cart => true' => [new Request(attributes: ['_esi' => true]), false, true];
        yield 'no esi request but cart => true' => [new Request(), true, true];
        yield 'no esi request and no cart => true' => [new Request(), false, true];
    }

    #[DataProvider('esiRequestWithoutStoredRulesProvider')]
    public function testCalculatesRulesForEsiRequestWithoutStoredRules(Request $request): void
    {
        $token = Uuid::randomHex();
        $cart = new Cart($token);
        $areaRuleIds = [RuleAreas::PRODUCT_AREA => ['rule-1'], RuleAreas::PROMOTION_AREA => ['rule-2']];

        $factory = static::createStub(SalesChannelContextFactory::class);
        $factory->method('create')->willReturn(Generator::generateSalesChannelContext());

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator
            ->expects($this->once())
            ->method('calculateByToken')
            ->willReturnCallback(static function (string $token, SalesChannelContext $context) use ($cart, $areaRuleIds): Cart {
                $context->setRuleIds(['rule-1', 'rule-2']);
                $context->setAreaRuleIds($areaRuleIds);

                return $cart;
            });

        $cartService = $this->createMock(CartService::class);
        $cartService->method('hasCart')->willReturn(true);
        $cartService->expects($this->once())->method('setCart')->with($cart);

        $this->requestStack->push($request);

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            static::createStub(SalesChannelContextPersister::class),
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $context = $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $token));

        static::assertSame(['rule-1', 'rule-2'], $context->getRuleIds());
        static::assertSame($areaRuleIds, $context->getAreaRuleIds());
    }

    public static function esiRequestWithoutStoredRulesProvider(): \Generator
    {
        yield 'request without a session' => [new Request(attributes: ['_esi' => true])];

        $lazySessionRequest = new Request(attributes: ['_esi' => true]);
        $lazySessionRequest->setSessionFactory(static fn (): never => static::fail('The session must not be initialized.'));

        yield 'request with a session that is not initialized, as in fragments of an error page' => [$lazySessionRequest];

        $emptySessionRequest = new Request(attributes: ['_esi' => true]);
        $emptySessionRequest->setSession(new Session(new MockArraySessionStorage()));

        yield 'request with a session that holds no rules' => [$emptySessionRequest];
    }

    public function testReusesStoredEmptyRulesForEsiRequest(): void
    {
        $factory = static::createStub(SalesChannelContextFactory::class);
        $factory->method('create')->willReturn(Generator::generateSalesChannelContext());

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator->expects($this->never())->method(static::anything());

        $cartService = static::createStub(CartService::class);
        $cartService->method('hasCart')->willReturn(true);

        $this->setupSessionAndRequest([
            SalesChannelContextService::RULE_IDS => [],
            SalesChannelContextService::AREA_RULE_IDS => [],
        ], ['_esi' => true]);

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            static::createStub(SalesChannelContextPersister::class),
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $context = $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, Uuid::randomHex()));

        static::assertSame([], $context->getRuleIds());
        static::assertSame([], $context->getAreaRuleIds());
    }

    public function testAddStatesFromOriginalContext(): void
    {
        $token = 'test-token';
        $originalContext = new Context(new SystemSource());
        $originalContext->addState(Context::ELASTICSEARCH_EXPLAIN_MODE);
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('withPermissions')->willReturn(new Cart($token));
        $context->expects($this->once())
            ->method('addState')
            ->with(Context::ELASTICSEARCH_EXPLAIN_MODE);
        $session = [
            'foo' => 'bar',
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'originalContext' => $originalContext,
        ];

        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn($session);

        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->with($token, TestDefaults::SALES_CHANNEL, $session)
            ->willReturn($context);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(new SalesChannelContextCreatedEvent($context, $token, $session));

        $service = new SalesChannelContextService(
            $factory,
            static::createStub(CartCalculator::class),
            $persister,
            static::createStub(CartService::class),
            $dispatcher,
            $this->requestStack,
        );

        $this->setupSessionAndRequest();

        $service->get(new SalesChannelContextServiceParameters(
            TestDefaults::SALES_CHANNEL,
            $token,
            Defaults::LANGUAGE_SYSTEM,
            null,
            null,
            $originalContext,
        ));
    }

    public function testESIRequestsCopyRulesFromSession(): void
    {
        $token = Uuid::randomHex();
        $ruleIds = ['rule-1', 'rule-2', 'rule-3'];

        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn(['expired' => false, SalesChannelContextService::CUSTOMER_ID => Uuid::randomHex()]);

        $context = $this->createMock(SalesChannelContext::class);
        $factory = $this->createMock(SalesChannelContextFactory::class);
        $factory
            ->expects($this->once())
            ->method('create')
            ->willReturn($context);

        $cartService = $this->createMock(CartService::class);
        $cartService
            ->expects($this->once())
            ->method('hasCart')
            ->with($token)
            ->willReturn(true);

        $context
            ->expects($this->once())
            ->method('setRuleIds')
            ->with($ruleIds);

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator
            ->expects($this->never())
            ->method('calculateByToken');
        $cartService
            ->expects($this->never())
            ->method('setCart');

        $this->setupSessionAndRequest([
            'sw-rule-ids' => $ruleIds,
        ], [
            '_esi' => true,
        ]);

        $service = new SalesChannelContextService(
            $factory,
            $cartCalculator,
            $persister,
            $cartService,
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );

        $service->get(new SalesChannelContextServiceParameters(TestDefaults::SALES_CHANNEL, $token, Defaults::LANGUAGE_SYSTEM));
    }

    /**
     * @param array<string, mixed> $sessionData
     * @param array<string, mixed> $requestAttributes
     */
    private function setupSessionAndRequest(array $sessionData = [], array $requestAttributes = []): Request
    {
        $session = new Session(new MockArraySessionStorage());

        foreach ($sessionData as $key => $value) {
            $session->set($key, $value);
        }

        $request = new Request(attributes: $requestAttributes);
        $request->setSession($session);
        $this->requestStack->push($request);

        return $request;
    }

    private function createContextService(SalesChannelContextFactory $factory, SalesChannelContextPersister $persister, string $token): SalesChannelContextService
    {
        $cartCalculator = static::createStub(CartCalculator::class);
        $cartCalculator->method('calculateByToken')->willReturn(new Cart($token));

        return new SalesChannelContextService(
            $factory,
            $cartCalculator,
            $persister,
            static::createStub(CartService::class),
            static::createStub(EventDispatcherInterface::class),
            $this->requestStack,
        );
    }
}

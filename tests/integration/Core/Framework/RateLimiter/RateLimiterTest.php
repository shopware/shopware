<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\RateLimiter;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\AuthorizationServer;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Checkout\Customer\Api\ConvertGuestController;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Checkout\Customer\SalesChannel\LoginRoute;
use Shopware\Core\Checkout\Customer\Service\CustomerAccountLookup;
use Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Controller\AuthController as AdminAuthController;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimiterFactory;
use Shopware\Core\Framework\Test\RateLimiter\DisableRateLimiterCompilerPass;
use Shopware\Core\Framework\Test\RateLimiter\RateLimiterTestTrait;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\User\Api\UserRecoveryController;
use Shopware\Core\System\User\Recovery\UserRecoveryRecipientStruct;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Shopware\Core\Test\Integration\Traits\CustomerTestTrait;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\Policy\SlidingWindowLimiter;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * @internal
 */
#[Package('framework')]
class RateLimiterTest extends TestCase
{
    use CustomerTestTrait;
    use OrderFixture;
    use RateLimiterTestTrait;

    private const TEST_THROTTLE_LIMIT = 1;

    private Context $context;

    private IdsCollection $ids;

    private KernelBrowser $browser;

    private AbstractSalesChannelContextFactory $salesChannelContextFactory;

    private static bool $rateLimitedKernelBooted = false;

    public static function setUpBeforeClass(): void
    {
        DisableRateLimiterCompilerPass::disableNoLimit();
    }

    public static function tearDownAfterClass(): void
    {
        DisableRateLimiterCompilerPass::enableNoLimit();
        // shut down only: the next class boots its kernel lazily inside a test context, which
        // recompiles with the rate limiter restored
        KernelLifecycleManager::ensureKernelShutdown();
        self::$rateLimitedKernelBooted = false;
    }

    protected function setUp(): void
    {
        // the rate-limiter pass applies at container compile time, so this class needs a freshly
        // compiled kernel. It is booted here rather than in setUpBeforeClass(): a deprecation
        // triggered during a static-context kernel boot has no TestCase object on the call stack
        // and crashes PHPUnit's event system instead of being recorded
        if (!self::$rateLimitedKernelBooted) {
            DisableRateLimiterCompilerPass::disableNoLimit();
            KernelLifecycleManager::bootKernel(true, 'rate_limiter_enabled');
            self::$rateLimitedKernelBooted = true;
        }

        $this->context = Context::createDefaultContext();
        $this->ids = new IdsCollection();

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
        ]);
        $this->assignSalesChannelContext($this->browser);

        $this->salesChannelContextFactory = static::getContainer()->get(SalesChannelContextFactory::class)->getDecorated();

        $this->clearCache();
        $this->overrideRateLimiters();
    }

    protected function tearDown(): void
    {
        DisableRateLimiterCompilerPass::enableNoLimit();
    }

    public function testRateLimitLoginRoute(): void
    {
        $email = Uuid::randomHex() . '@example.com';
        $password = 'wrongPassword';
        $this->createCustomer($email);

        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/store-api/account/login',
                    [
                        'email' => $email,
                        'password' => $password,
                    ]
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            static::assertArrayHasKey('errors', $response);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('CHECKOUT__CUSTOMER_AUTH_THROTTLED', $response['errors'][0]['code']);
            } else {
                static::assertSame(401, (int) $response['errors'][0]['status']);
                static::assertSame('Unauthorized', $response['errors'][0]['title']);
            }
        }
    }

    public function testLookupSelectsTheSameNewestAccountAsLogin(): void
    {
        $email = 'overlap@example.com';
        $older = $this->createCustomer();
        $newer = $this->createCustomer(email: $email, customerOverride: ['boundSalesChannelId' => TestDefaults::SALES_CHANNEL]);

        // Recreate a legacy unbound account overlapping a newer channel-bound account.
        static::getContainer()->get(Connection::class)->update('customer', [
            'email' => $email,
            'created_at' => '2020-01-01 00:00:00',
        ], ['id' => Uuid::fromHexToBytes($older)]);

        $context = $this->salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $accounts = new CustomerAccountLookup(static::getContainer()->get('customer.repository'));
        $login = static::getContainer()->get(AccountService::class);

        static::assertSame($newer, $login->getCustomerByEmail($email, $context)->getId());
        static::assertSame($newer, $accounts->findId($email, $context));
    }

    public function testCountersFollowStoredCustomerBindingAfterRegistrationSettingsChange(): void
    {
        $config = static::getContainer()->get(SystemConfigService::class);
        $setting = 'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel';
        $otherChannel = $this->ids->get('sales-channel');
        $first = $this->salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $second = $this->salesChannelContextFactory->create(Uuid::randomHex(), $otherChannel);
        $accounts = new CustomerAccountLookup(static::getContainer()->get('customer.repository'));

        $shared = $this->createCustomer(email: 'shared@example.com');
        $config->set($setting, true);
        static::assertSame($shared, $accounts->findId('shared@example.com', $first));
        static::assertSame($shared, $accounts->findId('shared@example.com', $second));

        $bound = $this->createCustomer(email: 'bound@example.com', customerOverride: ['boundSalesChannelId' => TestDefaults::SALES_CHANNEL]);
        $other = $this->createCustomer(email: 'bound@example.com', customerOverride: ['boundSalesChannelId' => $otherChannel, 'salesChannelId' => $otherChannel]);
        $config->set($setting, false);
        static::assertSame($bound, $accounts->findId('bound@example.com', $first));
        static::assertSame($other, $accounts->findId('bound@example.com', $second));
    }

    public function testCurrentPasswordDefaultsMatchLoginBackoff(): void
    {
        $config = static::getContainer()->getParameter('shopware.api.rate_limiter');
        static::assertIsArray($config);
        foreach (['policy', 'limits', 'reset'] as $setting) {
            static::assertSame($config[RateLimiter::LOGIN_ROUTE][$setting], $config[RateLimiter::CUSTOMER_PASSWORD][$setting]);
        }
    }

    public function testRecoveryTokenDefaultsAllowSixtyRequestsPerNetwork(): void
    {
        /** @var array<string, array{enabled: bool, policy: string, limit: int, interval: string}> $config */
        $config = static::getContainer()->getParameter('shopware.api.rate_limiter');
        foreach ([RateLimiter::CUSTOMER_RECOVERY_TOKEN, RateLimiter::USER_RECOVERY_TOKEN] as $route) {
            $factory = new RateLimiterFactory(
                [...$config[$route], 'id' => $route, 'enabled' => true],
                new CacheStorage(new ArrayAdapter()),
                static::createStub(SystemConfigService::class),
                new NativeClock(),
            );
            $limiter = $factory->create('192.0.2.1');
            static::assertInstanceOf(SlidingWindowLimiter::class, $limiter);
            static::assertSame('10 minutes', $config[$route]['interval']);
            static::assertTrue($limiter->consume(60)->isAccepted());
            static::assertFalse($limiter->consume()->isAccepted());
            static::assertTrue($factory->create('192.0.2.2')->consume()->isAccepted());
        }
    }

    public function testProfileChangesShareTheCurrentPasswordLimit(): void
    {
        $customer = $this->createCustomer();
        $token = $this->getLoggedInContextToken($customer, $this->ids->get('sales-channel'));
        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $token);
        $this->browser->request('POST', '/store-api/account/change-email', [
            'email' => 'changed@example.com',
            'emailConfirmation' => 'changed@example.com',
            'password' => 'wrong',
        ]);
        static::assertSame(400, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('POST', '/store-api/account/change-password', [
            'newPassword' => 'NewPassword123!',
            'newPasswordConfirm' => 'NewPassword123!',
            'password' => 'wrong',
        ]);
        static::assertSame(429, $this->browser->getResponse()->getStatusCode());
    }

    public function testRecoveryCheckAndResetShareTheClientNetworkLimit(): void
    {
        $hash = Uuid::randomHex();
        $this->browser->request('POST', '/store-api/account/customer-recovery-is-expired', ['hash' => $hash], [], ['REMOTE_ADDR' => '2001:db8::1']);
        static::assertSame(404, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('POST', '/store-api/account/recovery-password-confirm', [
            'hash' => $hash,
            'newPassword' => 'NewPassword123!',
            'newPasswordConfirm' => 'NewPassword123!',
        ], [], ['REMOTE_ADDR' => '2001:db8::2']);
        static::assertSame(429, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('POST', '/store-api/account/customer-recovery-is-expired', ['hash' => $hash], [], ['REMOTE_ADDR' => '2001:db8:0:1::1']);
        static::assertSame(404, $this->browser->getResponse()->getStatusCode());
    }

    public function testRateLimitLoginRouteByUserWithRotatingIps(): void
    {
        $email = 'jose-' . Uuid::randomHex() . '@example.com';
        $this->createCustomer($email);

        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/store-api/account/login',
                    [
                        'email' => $i === 0 ? $email : strtoupper($email),
                        'password' => 'wrongPassword',
                    ],
                    [],
                    ['REMOTE_ADDR' => '10.0.0.' . $i]
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            static::assertArrayHasKey('errors', $response);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('CHECKOUT__CUSTOMER_AUTH_THROTTLED', $response['errors'][0]['code']);
            } else {
                static::assertSame(401, (int) $response['errors'][0]['status']);
            }
        }
    }

    public function testLoginLimitIgnoresSurroundingWhitespace(): void
    {
        $email = Uuid::randomHex() . '@example.com';
        $this->createCustomer($email);

        $this->browser->request('POST', '/store-api/account/login', [
            'email' => $email,
            'password' => 'wrongPassword',
        ], server: ['REMOTE_ADDR' => '10.0.0.1']);
        static::assertSame(401, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('POST', '/store-api/account/login', [
            'email' => ' ' . $email,
            'password' => 'wrongPassword',
        ], server: ['REMOTE_ADDR' => '10.0.0.2']);
        static::assertSame(429, $this->browser->getResponse()->getStatusCode());
    }

    public function testRateLimitLoginRouteByClientWithRotatingEmails(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $email = 'user' . $i . '@example.com';
            $this->createCustomer($email);

            $this->browser
                ->request(
                    'POST',
                    '/store-api/account/login',
                    [
                        'email' => $email,
                        'password' => 'wrongPassword',
                    ],
                    [],
                    ['REMOTE_ADDR' => '10.0.0.1']
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            static::assertArrayHasKey('errors', $response);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('CHECKOUT__CUSTOMER_AUTH_THROTTLED', $response['errors'][0]['code']);
            } else {
                static::assertSame(401, (int) $response['errors'][0]['status']);
            }
        }
    }

    public function testResetRateLimitLoginRoute(): void
    {
        $route = new LoginRoute(
            static::getContainer()->get(AccountService::class),
            static::getContainer()->get('request_stack'),
            $this->mockResetLimiter([
                RateLimiter::LOGIN_ROUTE => 1,
            ]),
            new ExtensionDispatcher(new EventDispatcher()),
            new CustomerAccountLookup(static::getContainer()->get('customer.repository')),
            static::getContainer()->get('validator'),
        );

        $this->createCustomer('loginTest@example.com');

        static::getContainer()->get('request_stack')->push(new Request([
            'email' => 'loginTest@example.com',
            'password' => 'shopware',
        ]));

        $route->login(new RequestDataBag([
            'email' => 'loginTest@example.com',
            'password' => 'shopware',
        ]), $this->salesChannelContextFactory->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL));
    }

    public function testRateLimitOauth(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/api/oauth/token',
                    [
                        'grant_type' => 'password',
                        'client_id' => 'administration',
                        'username' => 'admin',
                        'password' => 'bla',
                    ]
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            static::assertArrayHasKey('errors', $response);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertSame(429, (int) $response['errors'][0]['status']);
                // @deprecated tag:v6.8.0 - Only `FRAMEWORK__AUTH_THROTTLED` remains
                static::assertSame(Feature::isActive('v6.8.0.0') ? 'FRAMEWORK__AUTH_THROTTLED' : 'FRAMEWORK__NOTIFICATION_THROTTLED', $response['errors'][0]['code']);
            } else {
                static::assertSame(400, (int) $response['errors'][0]['status']);
                static::assertSame('6', $response['errors'][0]['code']);
            }
        }
    }

    public function testRateLimitOauthByUserWithRotatingIps(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/api/oauth/token',
                    [
                        'grant_type' => 'password',
                        'client_id' => 'administration',
                        'username' => 'admin',
                        'password' => 'bla',
                    ],
                    [],
                    ['REMOTE_ADDR' => '10.0.0.' . $i]
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            static::assertArrayHasKey('errors', $response);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertSame(429, (int) $response['errors'][0]['status']);
                // @deprecated tag:v6.8.0 - Only `FRAMEWORK__AUTH_THROTTLED` remains
                static::assertSame(Feature::isActive('v6.8.0.0') ? 'FRAMEWORK__AUTH_THROTTLED' : 'FRAMEWORK__NOTIFICATION_THROTTLED', $response['errors'][0]['code']);
            } else {
                static::assertSame(400, (int) $response['errors'][0]['status']);
                static::assertSame('6', $response['errors'][0]['code']);
            }
        }
    }

    public function testOAuthUserLimitIsSharedAcrossJsonContentTypes(): void
    {
        $body = json_encode([
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => 'admin',
            'password' => 'bla',
        ], \JSON_THROW_ON_ERROR);

        $this->browser->request('POST', '/api/oauth/token', server: [
            'CONTENT_TYPE' => 'application/x-json',
            'REMOTE_ADDR' => '10.0.0.1',
        ], content: $body);
        static::assertSame(400, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('POST', '/api/oauth/token', server: [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '10.0.0.2',
        ], content: $body);
        static::assertSame(429, $this->browser->getResponse()->getStatusCode());
    }

    public function testRateLimitOauthByClientWithRotatingUsernames(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/api/oauth/token',
                    [
                        'grant_type' => 'password',
                        'client_id' => 'administration',
                        'username' => 'user' . $i,
                        'password' => 'bla',
                    ],
                    [],
                    ['REMOTE_ADDR' => '10.0.0.1']
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            static::assertArrayHasKey('errors', $response);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertSame(429, (int) $response['errors'][0]['status']);
                // @deprecated tag:v6.8.0 - Only `FRAMEWORK__AUTH_THROTTLED` remains
                static::assertSame(Feature::isActive('v6.8.0.0') ? 'FRAMEWORK__AUTH_THROTTLED' : 'FRAMEWORK__NOTIFICATION_THROTTLED', $response['errors'][0]['code']);
            } else {
                static::assertSame(400, (int) $response['errors'][0]['status']);
                static::assertSame('6', $response['errors'][0]['code']);
            }
        }
    }

    public function testResetRateLimitOauth(): void
    {
        $psrFactory = static::createStub(PsrHttpFactory::class);
        $psrFactory->method('createRequest')->willReturn(static::createStub(ServerRequest::class));
        $psrFactory->method('createResponse')->willReturn(static::createStub(ResponseInterface::class));

        $authorizationServer = static::createStub(AuthorizationServer::class);
        $authorizationServer->method('respondToAccessTokenRequest')->willReturn(new Response());

        $controller = new AdminAuthController(
            $authorizationServer,
            $psrFactory,
            $this->mockResetLimiter([
                RateLimiter::OAUTH => 1,
            ]),
            static::getContainer()->get(Connection::class),
        );

        $controller->token(new Request());
    }

    public function testRateLimitContactForm(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/store-api/contact-form',
                    [
                        'salutationId' => $this->getValidSalutationId(),
                        'firstName' => 'John',
                        'lastName' => 'Doe',
                        'email' => 'test@example.com',
                        'phone' => '+49123456789',
                        'subject' => 'Test contact request',
                        'comment' => 'Hello, this is my test request.',
                    ],
                    [],
                    ['REMOTE_ADDR' => '2001:db8::' . ($i + 1)]
                );

            $response = $this->browser->getResponse()->getContent();
            $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertArrayHasKey('errors', $response, print_r($response, true));
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('FRAMEWORK__RATE_LIMIT_EXCEEDED', $response['errors'][0]['code']);
            } else {
                static::assertSame(200, $this->browser->getResponse()->getStatusCode());
            }
        }
    }

    public function testRateLimitCartAddLineItemPerSalesChannel(): void
    {
        $systemConfig = static::getContainer()->get(SystemConfigService::class);
        $scopedChannelId = $this->ids->get('sales-channel');

        $otherBrowser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel-2'),
            'domains' => [
                [
                    'languageId' => Defaults::LANGUAGE_SYSTEM,
                    'currencyId' => Defaults::CURRENCY,
                    'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                    'url' => 'http://localhost.second-channel',
                ],
            ],
        ]);
        $this->assignSalesChannelContext($otherBrowser);

        $product = (new ProductBuilder($this->ids, 'rate-limited-product'))
            ->price(10)
            ->visibility($scopedChannelId)
            ->visibility($this->ids->get('sales-channel-2'))
            ->build();
        static::getContainer()->get('product.repository')->create([$product], $this->context);
        $productId = $this->ids->get('rate-limited-product');

        // a single-entry time_backoff limit allows the configured number of attempts inside the
        // interval, so a value of 1 allows one addition and throttles the second; the global
        // value is pinned explicitly so ambient state cannot throttle the second channel
        $systemConfig->set('core.cart.lineItemAddLimit', null);
        $systemConfig->set('core.cart.lineItemAddLimit', self::TEST_THROTTLE_LIMIT, $scopedChannelId);

        try {
            for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
                $this->addProductToCart($this->browser, $productId);

                if ($i >= self::TEST_THROTTLE_LIMIT) {
                    static::assertSame(429, $this->browser->getResponse()->getStatusCode());

                    $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

                    static::assertArrayHasKey('errors', $response, print_r($response, true));
                    static::assertSame(429, (int) $response['errors'][0]['status']);
                    static::assertSame('FRAMEWORK__RATE_LIMIT_EXCEEDED', $response['errors'][0]['code']);
                } else {
                    static::assertSame(200, $this->browser->getResponse()->getStatusCode());
                }
            }

            // same product and client ip on a second sales channel without an override: not throttled
            for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
                $this->addProductToCart($otherBrowser, $productId);

                static::assertSame(200, $otherBrowser->getResponse()->getStatusCode(), (string) $otherBrowser->getResponse()->getContent());
            }
        } finally {
            $systemConfig->set('core.cart.lineItemAddLimit', null, $scopedChannelId);
            $systemConfig->set('core.cart.lineItemAddLimit', null);
        }
    }

    public function testRateLimitUserRecovery(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/api/_action/user/user-recovery',
                    [
                        'email' => 'test@example.com',
                    ]
                );

            $response = $this->browser->getResponse()->getContent();

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertJson((string) $response, (string) $response);
                $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);
                static::assertIsArray($response);
                static::assertArrayHasKey('errors', $response);
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('FRAMEWORK__RATE_LIMIT_EXCEEDED', $response['errors'][0]['code']);
            } else {
                static::assertSame(200, $this->browser->getResponse()->getStatusCode());
            }
        }
    }

    public function testRateLimitUserRecoveryByClientWithRotatingEmails(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser->request(
                'POST',
                '/api/_action/user/user-recovery',
                ['email' => 'admin' . $i . '@example.com'],
                [],
                ['REMOTE_ADDR' => '10.0.0.1']
            );

            $this->assertRecoveryResponse($i >= self::TEST_THROTTLE_LIMIT);
        }
    }

    public function testRateLimitUserRecoveryByUserWithRotatingIps(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser->request(
                'POST',
                '/api/_action/user/user-recovery',
                ['email' => 'admin@example.com'],
                [],
                ['REMOTE_ADDR' => '10.0.0.' . $i]
            );

            $this->assertRecoveryResponse($i >= self::TEST_THROTTLE_LIMIT);
        }
    }

    public function testRateLimitRecoveryMailByClientWithRotatingEmails(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser->request(
                'POST',
                '/store-api/account/recovery-password',
                ['email' => 'user' . $i . '@example.com', 'storefrontUrl' => 'http://localhost'],
                [],
                ['REMOTE_ADDR' => '10.0.0.1']
            );

            $this->assertRecoveryResponse($i >= self::TEST_THROTTLE_LIMIT);
        }
    }

    public function testRateLimitRecoveryMailByUserWithRotatingIps(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser->request(
                'POST',
                '/store-api/account/recovery-password',
                ['email' => 'user@example.com', 'storefrontUrl' => 'http://localhost'],
                [],
                ['REMOTE_ADDR' => '10.0.0.' . $i]
            );

            $this->assertRecoveryResponse($i >= self::TEST_THROTTLE_LIMIT);
        }
    }

    public function testAdminGuestConversionIsNotLimitedByClient(): void
    {
        static::getContainer()->get('request_stack')->push(new Request(server: ['REMOTE_ADDR' => '10.0.0.1']));
        $controller = static::getContainer()->get(ConvertGuestController::class);

        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $customerId = $this->createCustomer('guest' . $i . '@example.com', guest: true);

            $response = $controller->convert(new Request(), $this->context, $customerId);

            static::assertSame(204, $response->getStatusCode());
        }
    }

    public function testUserRecoveryResetsOnlyLoginAndMailLimits(): void
    {
        $recoveryService = static::createStub(UserRecoveryService::class);
        $recoveryService->method('getRecoveryByToken')->willReturn(new UserRecoveryStruct(
            Uuid::randomHex(),
            Uuid::randomHex(),
            'admin',
            new \DateTimeImmutable(),
            new UserRecoveryRecipientStruct('test@test.de', 'Max', 'Mustermann'),
        ));
        $recoveryService->method('updatePassword')->willReturn(true);

        $controller = new UserRecoveryController(
            $recoveryService,
            $this->mockResetLimiter([
                RateLimiter::OAUTH => 1,
                RateLimiter::USER_RECOVERY => 1,
                RateLimiter::USER_RECOVERY_TOKEN => 0,
            ]),
        );

        $request = new Request();
        $request->request->set('token', 'a-recovery-token');

        $controller->updateUserPassword($request, $this->context);
    }

    public function testItThrowsExceptionOnInvalidRoute(): void
    {
        $rateLimiter = new RateLimiter();

        $this->expectException(\RuntimeException::class);
        $rateLimiter->reset('test', 'test-key');
    }

    public function testIgnoreLimitWhenDisabled(): void
    {
        $config = [
            'enabled' => false,
            'id' => 'test_limit',
            'policy' => 'time_backoff',
            'reset' => '5 minutes',
            'limits' => [
                [
                    'limit' => 3,
                    'interval' => '10 seconds',
                ],
            ],
        ];

        $factory = new RateLimiterFactory(
            $config,
            new CacheStorage(new ArrayAdapter()),
            static::createStub(SystemConfigService::class),
            new NativeClock(),
            static::createStub(LockFactory::class),
        );

        static::assertInstanceOf(NoLimiter::class, $factory->create('example'));
    }

    public function testRateLimitNewsletterSubscribeForm(): void
    {
        for ($i = 0; $i <= self::TEST_THROTTLE_LIMIT; ++$i) {
            $this->browser
                ->request(
                    'POST',
                    '/store-api/newsletter/subscribe',
                    [
                        'email' => 'test@example.com',
                        'option' => 'subscribe',
                        'storefrontUrl' => 'http://localhost',
                    ]
                );

            $response = $this->browser->getResponse()->getContent();

            if ($i >= self::TEST_THROTTLE_LIMIT) {
                static::assertJson((string) $response);
                $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

                static::assertArrayHasKey('errors', $response);
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('FRAMEWORK__RATE_LIMIT_EXCEEDED', $response['errors'][0]['code']);
            } else {
                static::assertSame(200, $this->browser->getResponse()->getStatusCode());
            }
        }
    }

    public function testRateLimitNewsletterUnsubscribeForm(): void
    {
        $emailList = [
            'testOne@example.com',
            'testTwo@example.com',
        ];

        $this->createNewsletterRecipient($emailList);

        foreach ($emailList as $email) {
            $this->browser
                ->request(
                    'POST',
                    '/store-api/newsletter/unsubscribe',
                    [
                        'email' => $email,
                    ]
                );

            $response = $this->browser->getResponse()->getContent();

            if ($email === 'testTwo@example.com') {
                static::assertJson((string) $response);
                $response = json_decode((string) $response, true, 512, \JSON_THROW_ON_ERROR);

                static::assertArrayHasKey('errors', $response);
                static::assertSame(429, (int) $response['errors'][0]['status']);
                static::assertSame('FRAMEWORK__RATE_LIMIT_EXCEEDED', $response['errors'][0]['code']);
            } else {
                static::assertSame(200, $this->browser->getResponse()->getStatusCode());
            }
        }
    }

    /**
     * @param List<string> $emailList
     */
    private function createNewsletterRecipient(array $emailList): void
    {
        $newsletterRecipients = [];
        foreach ($emailList as $email) {
            $newsletterRecipients[] = [
                'email' => $email,
                'status' => NewsletterSubscribeRoute::STATUS_DIRECT,
                'hash' => Uuid::randomHex(),
                'salesChannelId' => $this->ids->get('sales-channel'),
                'languageId' => Defaults::LANGUAGE_SYSTEM,
            ];
        }

        $this->getContainer()->get('newsletter_recipient.repository')->upsert($newsletterRecipients, $this->context);
    }

    private function assertRecoveryResponse(bool $rateLimited): void
    {
        $response = $this->browser->getResponse();

        if (!$rateLimited) {
            static::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

            return;
        }

        static::assertSame(429, $response->getStatusCode());

        $content = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($content);
        static::assertArrayHasKey('errors', $content);
        static::assertSame('FRAMEWORK__RATE_LIMIT_EXCEEDED', $content['errors'][0]['code']);
    }

    private function addProductToCart(KernelBrowser $browser, string $productId): void
    {
        $browser->request(
            'POST',
            '/store-api/checkout/cart/line-item',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'items' => [
                    [
                        'type' => 'product',
                        'referencedId' => $productId,
                        'quantity' => 1,
                    ],
                ],
            ], \JSON_THROW_ON_ERROR)
        );
    }

    private function overrideRateLimiters(): void
    {
        $limitOneConfig = [
            'enabled' => true,
            'policy' => 'time_backoff',
            'reset' => '1 hour',
            'limits' => [['limit' => 1, 'interval' => '1 hour']],
        ];

        $routes = [
            RateLimiter::LOGIN_ROUTE,
            RateLimiter::LOGIN_USER,
            RateLimiter::LOGIN_CLIENT,
            RateLimiter::OAUTH,
            RateLimiter::OAUTH_USER,
            RateLimiter::OAUTH_CLIENT,
            RateLimiter::CONTACT_FORM,
            RateLimiter::RESET_PASSWORD,
            RateLimiter::RESET_PASSWORD_USER,
            RateLimiter::RESET_PASSWORD_CLIENT,
            RateLimiter::CUSTOMER_RECOVERY_TOKEN,
            RateLimiter::CUSTOMER_PASSWORD,
            RateLimiter::USER_RECOVERY,
            RateLimiter::USER_RECOVERY_USER,
            RateLimiter::USER_RECOVERY_CLIENT,
            RateLimiter::NEWSLETTER_FORM,
            RateLimiter::NEWSLETTER_UNSUBSCRIBE_FORM,
        ];

        // LoginRoute is injected with RateLimiter::class, AuthController with 'shopware.rate_limiter'
        // These may be separate instances in the compiled container, so override both
        foreach ([RateLimiter::class, 'shopware.rate_limiter'] as $serviceId) {
            $rateLimiter = static::getContainer()->get($serviceId);
            \assert($rateLimiter instanceof RateLimiter);
            foreach ($routes as $name) {
                $rateLimiter->registerLimiterFactory($name, new RateLimiterFactory(
                    $limitOneConfig + ['id' => $name],
                    new CacheStorage(new ArrayAdapter()),
                    static::createStub(SystemConfigService::class),
                    new NativeClock(),
                ));
            }
        }
    }
}

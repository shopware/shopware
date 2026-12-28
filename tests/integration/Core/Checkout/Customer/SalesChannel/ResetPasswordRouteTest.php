<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Event\CustomerAccountRecoverRequestEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
#[Package('checkout')]
#[Group('store-api')]
class ResetPasswordRouteTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private KernelBrowser $browser;

    private IdsCollection $ids;

    /**
     * @var EntityRepository<CustomerCollection>
     */
    private EntityRepository $customerRepository;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
        ]);
        $this->assignSalesChannelContext($this->browser);
        $this->customerRepository = static::getContainer()->get('customer.repository');
    }

    public function testWithInvalidHash(): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                [
                    'hash' => 'lol@lol.de',
                    'newPassword' => 'password123456',
                    'newPasswordConfirm' => 'password123456',
                ]
            );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertSame('CHECKOUT__CUSTOMER_RECOVERY_HASH_EXPIRED', $response['errors'][0]['code']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidHashProvider')]
    public function testInvalidHashReturnsValidationError(array $payload, string $expectedCode): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                $payload
            );

        $response = $this->browser->getResponse();
        static::assertSame(400, $response->getStatusCode());

        $content = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertArrayHasKey('errors', $content);
        static::assertSame('/hash', $content['errors'][0]['source']['pointer'] ?? null);
        static::assertSame($expectedCode, $content['errors'][0]['code'] ?? null);
    }

    /**
     * @return iterable<string, array{payload: array<string, mixed>, expectedCode: string}>
     */
    public static function invalidHashProvider(): iterable
    {
        $passwords = [
            'newPassword' => 'password123456',
            'newPasswordConfirm' => 'password123456',
        ];

        yield 'missing hash' => [
            'payload' => $passwords,
            'expectedCode' => 'VIOLATION::IS_BLANK_ERROR',
        ];

        yield 'empty hash' => [
            'payload' => ['hash' => ''] + $passwords,
            'expectedCode' => 'VIOLATION::IS_BLANK_ERROR',
        ];

        yield 'non-string hash' => [
            'payload' => ['hash' => ['invalid']] + $passwords,
            'expectedCode' => 'VIOLATION::INVALID_TYPE_ERROR',
        ];
    }

    public function testCheckingAndRedeemingRequireTheExactRecoveryToken(): void
    {
        $customerId = $this->createCustomer('shopware1234', 'exact-token@example.com');
        $token = 'A' . Random::getAlphanumericString(31);
        $hasher = static::getContainer()->get('shopware.recovery_token_hasher.customer');
        static::getContainer()->get('customer_recovery.repository')->create([[
            'customerId' => $customerId,
            'hash' => $hasher->fingerprint($token),
        ]], Context::createDefaultContext());

        $other = lcfirst($token);
        $this->browser->request('POST', '/store-api/account/customer-recovery-is-expired', ['hash' => $other]);
        static::assertSame(404, $this->browser->getResponse()->getStatusCode());

        $passwords = ['newPassword' => 'password123456', 'newPasswordConfirm' => 'password123456'];
        $this->browser->request('POST', '/store-api/account/recovery-password-confirm', ['hash' => $other] + $passwords);
        static::assertSame(410, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('POST', '/store-api/account/recovery-password-confirm', ['hash' => $token] + $passwords);
        static::assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    public function testSuccessReset(): void
    {
        $this->createCustomer('shopware1234', 'foo-test@test.de');

        $token = $this->requestRecoveryAndReturnToken('foo-test@test.de');

        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                [
                    'hash' => $token,
                    'newPassword' => 'password123456',
                    'newPasswordConfirm' => 'password123456',
                ]
            );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());

        $this->browser
            ->request(
                'POST',
                '/store-api/account/login',
                [
                    'email' => 'foo-test@test.de',
                    'password' => 'password123456',
                ]
            );

        $response = $this->browser->getResponse();

        // After login successfully, the context token will be set in the header
        $contextToken = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN) ?? '';
        static::assertNotSame('', $contextToken);
    }

    public function testSuccessResetWithLegacyPassword(): void
    {
        $customerId = $this->createCustomer('shopware1234', 'foo-test@test.de', true);

        $token = $this->requestRecoveryAndReturnToken('foo-test@test.de');

        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                [
                    'hash' => $token,
                    'newPassword' => 'password123456',
                    'newPasswordConfirm' => 'password123456',
                ]
            );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());

        $this->browser
            ->request(
                'POST',
                '/store-api/account/login',
                [
                    'email' => 'foo-test@test.de',
                    'password' => 'password123456',
                ]
            );

        $response = $this->browser->getResponse();

        // After login successfully, the context token will be set in the header
        $contextToken = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN) ?? '';
        static::assertNotSame('', $contextToken);

        $criteria = new Criteria([$customerId]);

        /** @var CustomerEntity $customer */
        $customer = static::getContainer()->get('customer.repository')->search($criteria, Context::createDefaultContext())->getEntities()->first();

        static::assertNull($customer->getLegacyEncoder());
        static::assertNull($customer->getLegacyPassword());
    }

    public function testSuccessResetConfirmsUnconfirmedDoubleOptInCustomer(): void
    {
        $customerId = $this->createCustomer('shopware1234', 'double-opt-in@test.de', false, true);

        $token = $this->requestRecoveryAndReturnToken('double-opt-in@test.de');

        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                [
                    'hash' => $token,
                    'newPassword' => 'password123456',
                    'newPasswordConfirm' => 'password123456',
                ]
            );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());

        $customer = $this->fetchCustomer($customerId);
        static::assertNotNull($customer->getDoubleOptInConfirmDate());

        $this->browser
            ->request(
                'POST',
                '/store-api/account/login',
                [
                    'email' => 'double-opt-in@test.de',
                    'password' => 'password123456',
                ]
            );

        $response = $this->browser->getResponse();

        // After login successfully, the context token will be set in the header
        $contextToken = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN) ?? '';
        static::assertNotSame('', $contextToken);
    }

    public function testPlaintextRecoveryRowIsRejected(): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        $token = $this->createPlaintextRecovery('plaintext@test.de');

        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                [
                    'hash' => $token,
                    'newPassword' => 'password123456',
                    'newPasswordConfirm' => 'password123456',
                ]
            );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $response);
        static::assertSame('CHECKOUT__CUSTOMER_RECOVERY_HASH_EXPIRED', $response['errors'][0]['code']);
    }

    /**
     * @deprecated tag:v6.8.0 - Removed with the plaintext storage of customer recovery tokens
     */
    public function testPlaintextRecoveryRowIsAcceptedBeforeV68(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $token = $this->createPlaintextRecovery('plaintext@test.de');

        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password-confirm',
                [
                    'hash' => $token,
                    'newPassword' => 'password123456',
                    'newPasswordConfirm' => 'password123456',
                ]
            );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @return string the token written to the row as an extension would before 6.8
     */
    private function createPlaintextRecovery(string $email): string
    {
        $customerId = $this->createCustomer('shopware1234', $email);
        $token = Random::getAlphanumericString(32);

        static::getContainer()->get('customer_recovery.repository')->create([[
            'customerId' => $customerId,
            'hash' => $token,
        ]], Context::createDefaultContext());

        return $token;
    }

    /**
     * @return string the plaintext token taken from the mailed reset URL
     */
    private function requestRecoveryAndReturnToken(string $email): string
    {
        $resetUrl = '';
        EventHookDispatcher::fromContainer(static::getContainer())->on(CustomerAccountRecoverRequestEvent::EVENT_NAME, static function (CustomerAccountRecoverRequestEvent $event) use (&$resetUrl): void {
            $resetUrl = $event->getResetUrl();
        });

        $this->browser
            ->request(
                'POST',
                '/store-api/account/recovery-password',
                [
                    'email' => $email,
                    'storefrontUrl' => 'http://localhost',
                ]
            );

        parse_str((string) parse_url($resetUrl, \PHP_URL_QUERY), $params);

        return \is_string($params['hash'] ?? null) ? $params['hash'] : '';
    }

    private function createCustomer(string $password, ?string $email = null, bool $addLegacyPassword = false, bool $doubleOptInRegistration = false): string
    {
        $customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $customer = [
            'id' => $customerId,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'defaultShippingAddress' => [
                'id' => $addressId,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Schoöppingen',
                'zipcode' => '12345',
                'countryId' => $this->getValidCountryId(),
            ],
            'defaultBillingAddressId' => $addressId,
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'email' => $email,
            'password' => $password,
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'customerNumber' => '12345',
            'doubleOptInRegistration' => $doubleOptInRegistration,
        ];

        if ($addLegacyPassword) {
            $customer['legacyPassword'] = Hasher::hash('test', 'md5');
            $customer['legacyEncoder'] = 'Md5';
        }

        $this->customerRepository->create([
            $customer,
        ], Context::createDefaultContext());

        return $customerId;
    }

    private function fetchCustomer(string $customerId): CustomerEntity
    {
        $criteria = new Criteria([$customerId]);

        $customer = $this->customerRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(CustomerEntity::class, $customer);

        return $customer;
    }
}

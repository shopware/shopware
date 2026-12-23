<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentToken;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenGenerator;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionTokenGenerator::class)]
class TestSessionTokenGeneratorTest extends TestCase
{
    use ClockSensitiveTrait;

    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private ClockInterface $clock;

    protected function setUp(): void
    {
        $this->clock = self::mockTime('2026-12-23 12:00:00');
    }

    public function testATokenStartsATestSessionInItsSalesChannel(): void
    {
        $generator = $this->generator();

        $token = $generator->create(self::SALES_CHANNEL_ID)['token'];

        static::assertSame(self::SALES_CHANNEL_ID, $generator->verify($token, self::SALES_CHANNEL_ID)->salesChannelId);
    }

    public function testATokenExpiresAfterTheConfiguredLifetime(): void
    {
        $generator = $this->generator('PT15M');
        $created = $generator->create(self::SALES_CHANNEL_ID);

        $this->clock->sleep(15 * 60);
        static::assertEquals($this->clock->now(), $created['expiresAt']);

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify($created['token'], self::SALES_CHANNEL_ID);
    }

    public function testATokenWithoutExpiryIsRejected(): void
    {
        $now = $this->clock->now();
        $key = InMemory::plainText(str_repeat('test-secret-', 6));
        // signature only: a token without expiry passes the shop's time constraint as well
        $configuration = Configuration::forSymmetricSigner(new Sha256(), $key)->withValidationConstraints(new SignedWith(new Sha256(), $key));

        $token = $configuration->builder()
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->relatedTo(TestSessionTokenGenerator::SUBJECT)
            ->withClaim('salesChannelId', self::SALES_CHANNEL_ID)
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();

        $generator = new TestSessionTokenGenerator($configuration, new DataValidator(Validation::createValidator()), 'PT15M');

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify($token, self::SALES_CHANNEL_ID);
    }

    public function testATokenOfAnotherSalesChannelIsRejected(): void
    {
        $generator = $this->generator();
        $token = $generator->create(self::SALES_CHANNEL_ID)['token'];

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify($token, 'another-sales-channel-id');
    }

    public function testAPaymentTokenSignedWithTheSameKeyStartsNoTestSession(): void
    {
        $paymentTokens = new PaymentTokenGenerator($this->configuration(), new DataValidator(Validation::createValidator()), new StaticSystemConfigService());

        $paymentToken = new PaymentToken();
        $paymentToken->paymentMethodId = 'payment-method-id';
        $paymentToken->transactionId = 'transaction-id';
        $paymentToken->salesChannelId = self::SALES_CHANNEL_ID;

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $this->generator()->verify($paymentTokens->encode($paymentToken), self::SALES_CHANNEL_ID);
    }

    /**
     * @param non-empty-string|null $subject
     */
    #[DataProvider('foreignSubjectProvider')]
    public function testATokenSignedWithTheSameKeyForAnotherSubjectStartsNoTestSession(?string $subject): void
    {
        $now = $this->clock->now();
        $configuration = $this->configuration();

        // the claims a test session token needs, with another subject or none
        $builder = $configuration->builder()
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+1 minute'))
            ->withClaim('salesChannelId', self::SALES_CHANNEL_ID);

        if ($subject !== null) {
            $builder = $builder->relatedTo($subject);
        }

        $token = $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $this->generator()->verify($token, self::SALES_CHANNEL_ID);
    }

    /**
     * @return iterable<string, array{non-empty-string|null}>
     */
    public static function foreignSubjectProvider(): iterable
    {
        yield 'a token of another kind' => ['payment'];
        yield 'a token without subject' => [null];
    }

    public function testATamperedTokenIsRejected(): void
    {
        $generator = $this->generator();
        $token = $generator->create(self::SALES_CHANNEL_ID)['token'];

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify($token . 'x', self::SALES_CHANNEL_ID);
    }

    public function testAWrongLifetimeStillVerifiesTokens(): void
    {
        $token = $this->generator()->create(self::SALES_CHANNEL_ID)['token'];

        static::assertSame(self::SALES_CHANNEL_ID, $this->generator('15 minutes')->verify($token, self::SALES_CHANNEL_ID)->salesChannelId);
    }

    private function generator(string $ttl = 'PT15M'): TestSessionTokenGenerator
    {
        return new TestSessionTokenGenerator(
            $this->configuration(),
            new DataValidator(Validation::createValidator()),
            $ttl,
        );
    }

    private function configuration(): Configuration
    {
        $key = InMemory::plainText(str_repeat('test-secret-', 6));

        return Configuration::forSymmetricSigner(new Sha256(), $key)
            ->withValidationConstraints(new SignedWith(new Sha256(), $key), new StrictValidAt($this->clock));
    }
}

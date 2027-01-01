<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HmacSigner;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionTokenGenerator::class)]
class TestSessionTokenGeneratorTest extends TestCase
{
    private const SECRET = 'app-secret';

    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-23 12:00:00');
    }

    public function testATokenIsValidThroughTheLastSecondOfTheConfiguredLifetime(): void
    {
        $generator = $this->generator();
        $created = $generator->create(self::SALES_CHANNEL_ID);

        $this->clock->sleep(15 * 60);
        static::assertEquals($this->clock->now(), $created['expiresAt']);
        $generator->verify($created['token'], self::SALES_CHANNEL_ID);

        $this->clock->sleep(1);
        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify($created['token'], self::SALES_CHANNEL_ID);
    }

    /**
     * @param \Closure(string, string): string $forge gets the expiry and the signature of a valid token
     */
    #[DataProvider('invalidTokenProvider')]
    public function testAnyOtherTokenIsRejected(\Closure $forge): void
    {
        $generator = $this->generator();
        [$expiry, $signature] = explode('.', $generator->create(self::SALES_CHANNEL_ID)['token']);

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify($forge($expiry, $signature), self::SALES_CHANNEL_ID);
    }

    public static function invalidTokenProvider(): \Generator
    {
        yield 'another sales channel' => [
            static fn (): string => self::generatorWith(self::SECRET)->create('another-sales-channel-id')['token'],
        ];
        yield 'another secret' => [
            static fn (): string => self::generatorWith('another-secret')->create(self::SALES_CHANNEL_ID)['token'],
        ];
        yield 'a later expiry' => [static fn (string $expiry, string $signature): string => ((int) $expiry + 60) . '.' . $signature];
        yield 'a changed signature' => [static fn (string $expiry, string $signature): string => $expiry . '.' . $signature . 'x'];
        yield 'the same secret signing for another purpose' => [
            static fn (string $expiry): string => $expiry . '.' . (new HmacSigner(self::SECRET, new MockClock()))->sign(self::SALES_CHANNEL_ID . '|' . $expiry),
        ];
        yield 'nothing' => [static fn (): string => ''];
        yield 'a word' => [static fn (): string => 'a'];
        yield 'a dot' => [static fn (): string => '.'];
        yield 'three parts' => [static fn (): string => '1.2.3'];
        yield 'a huge number' => [static fn (string $expiry, string $signature): string => '99999999999999999999.' . $signature];
        yield 'a negative number' => [static fn (string $expiry, string $signature): string => '-1.' . $signature];
    }

    #[DoesNotPerformAssertions]
    public function testAWrongLifetimeStillVerifiesTokens(): void
    {
        $token = $this->generator()->create(self::SALES_CHANNEL_ID)['token'];

        $this->generator('15 minutes')->verify($token, self::SALES_CHANNEL_ID);
    }

    private function generator(string $ttl = 'PT15M'): TestSessionTokenGenerator
    {
        return new TestSessionTokenGenerator(self::SECRET, $this->clock, $ttl);
    }

    private static function generatorWith(string $secret): TestSessionTokenGenerator
    {
        return new TestSessionTokenGenerator($secret, new MockClock('2026-12-23 12:00:00'), 'PT15M');
    }
}

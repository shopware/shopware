<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HmacSigner;

/**
 * Signs and verifies the tokens that start test sessions, see {@see CheckoutTestMode}.
 * The lifetime comes from `shopware.checkout.test_session_token_ttl`.
 *
 * @internal
 */
#[Package('checkout')]
class TestSessionTokenGenerator
{
    private readonly HmacSigner $signer;

    public function __construct(
        #[\SensitiveParameter]
        string $appSecret,
        private readonly ClockInterface $clock,
        private readonly string $tokenTtl,
    ) {
        $this->signer = new HmacSigner($appSecret, $clock);
    }

    /**
     * @return array{token: non-empty-string, expiresAt: \DateTimeImmutable}
     */
    public function create(string $salesChannelId): array
    {
        // not parsed in the constructor: a wrong lifetime must not fail every storefront and Store API request
        $expiresAt = $this->clock->now()->add(new \DateInterval($this->tokenTtl));
        $expiry = (string) $expiresAt->getTimestamp();

        return ['token' => $expiry . '.' . $this->signer->sign($this->signedData($salesChannelId, $expiry)), 'expiresAt' => $expiresAt];
    }

    /**
     * @throws TestOrderException when the token is malformed, not signed by this shop, not a test session token,
     *                            expired, or bound to another sales channel
     */
    public function verify(string $token, string $salesChannelId): void
    {
        [$expiry, $signature] = explode('.', $token, 2) + ['', ''];

        if (!ctype_digit($expiry)
            || !$this->signer->verify($this->signedData($salesChannelId, $expiry), $signature)
            || $this->signer->isExpired((int) $expiry)
        ) {
            throw TestOrderException::invalidTestSessionToken();
        }
    }

    /**
     * The label tells test session tokens from anything else signed with the same secret.
     */
    private function signedData(string $salesChannelId, string $expiry): string
    {
        return 'test-session|' . $salesChannelId . '|' . $expiry;
    }
}

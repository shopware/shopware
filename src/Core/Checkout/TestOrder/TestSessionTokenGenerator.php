<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Validation\Constraint\RelatedTo;
use Shopware\Core\Framework\JWT\JWTException;
use Shopware\Core\Framework\JWT\SalesChannel\JWTGenerator;
use Shopware\Core\Framework\JWT\Struct\JWTStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Signs and verifies the tokens that start test sessions, see {@see CheckoutTestMode}.
 * The lifetime comes from `shopware.checkout.test_session_token_ttl`.
 *
 * @extends JWTGenerator<TestSessionToken>
 *
 * @final
 */
#[Package('checkout')]
class TestSessionTokenGenerator extends JWTGenerator
{
    /**
     * Subject of every test session token. Other tokens signed with the same key, payment tokens for example, lack it.
     */
    final public const SUBJECT = 'test-session';

    /**
     * @internal
     */
    public function __construct(
        Configuration $configuration,
        DataValidator $validator,
        private readonly string $tokenTtl,
    ) {
        parent::__construct($configuration, $validator);
    }

    /**
     * @return array{token: non-empty-string, expiresAt: \DateTimeImmutable}
     */
    public function create(string $salesChannelId): array
    {
        $jwt = new TestSessionToken(['salesChannelId' => $salesChannelId, 'sub' => self::SUBJECT]);
        $token = $this->encode($jwt);

        \assert($jwt->exp instanceof \DateTimeImmutable);

        return ['token' => $token, 'expiresAt' => $jwt->exp];
    }

    /**
     * @throws TestOrderException when the token is malformed, not signed by this shop, not a test session token,
     *                            expired, or bound to another sales channel
     */
    public function verify(string $token, string $salesChannelId): TestSessionToken
    {
        try {
            $jwt = $this->decode($token);
        } catch (JWTException|ConstraintViolationException $e) {
            throw TestOrderException::invalidTestSessionToken($e);
        }

        if ($jwt->salesChannelId !== $salesChannelId) {
            throw TestOrderException::invalidTestSessionToken();
        }

        return $jwt;
    }

    protected function getTokenLifetime(JWTStruct $jwt): int
    {
        // parsed only when a token is issued: every storefront and Store API request builds this service, and a wrong lifetime must not fail them
        return self::toSeconds($this->tokenTtl);
    }

    protected function getJWTStructClass(): string
    {
        return TestSessionToken::class;
    }

    protected function getTokenValidationConstraints(): array
    {
        return [...parent::getTokenValidationConstraints(), new RelatedTo(self::SUBJECT)];
    }

    protected function getStructConstraints(): DataValidationDefinition
    {
        return parent::getStructConstraints()
            ->add('salesChannelId', new NotBlank(), new Type('string'));
    }

    private static function toSeconds(string $ttl): int
    {
        try {
            $interval = new \DateInterval($ttl);
        } catch (\Exception $e) {
            throw TestOrderException::invalidTestSessionTtl($ttl, $e);
        }

        $now = new \DateTimeImmutable('@0');
        $seconds = $now->add($interval)->getTimestamp();

        if ($seconds <= 0) {
            throw TestOrderException::invalidTestSessionTtl($ttl);
        }

        return $seconds;
    }
}

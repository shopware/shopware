<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\AclToken;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AclToken\AppAclToken;
use Shopware\Core\Framework\App\AclToken\AppAclTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppAclTokenGenerator::class)]
class AppAclTokenGeneratorTest extends TestCase
{
    use ClockSensitiveTrait;

    private const APP_SECRET = 'an-app-secret-with-at-least-256-bits';

    private AppAclTokenGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new AppAclTokenGenerator(self::APP_SECRET, static::createStub(DataValidator::class));
    }

    public function testTokenIsSignedWithTheAppSecretUsingHs256(): void
    {
        $token = (new Parser(new JoseEncoder()))->parse($this->generator->encode(new AppAclToken()));

        static::assertTrue(
            (new Validator())->validate($token, new SignedWith(new Sha256(), InMemory::plainText(self::APP_SECRET)))
        );
    }

    public function testTokenLivesFiveMinutesAndCarriesWholeSecondTimestamps(): void
    {
        self::mockTime('2026-12-02 10:00:00.500000 UTC');
        $token = new AppAclToken();

        $claims = $this->decodeClaims($this->generator->encode($token));

        static::assertSame(1796205600, $claims['iat']);
        static::assertSame(1796205600, $claims['nbf']);
        static::assertSame(1796205900, $claims['exp']);
        static::assertSame(1796205900, $token->exp?->getTimestamp());
    }

    public function testTokenGetsAUniqueId(): void
    {
        $first = $this->decodeClaims($this->generator->encode(new AppAclToken()));
        $second = $this->decodeClaims($this->generator->encode(new AppAclToken()));

        static::assertTrue(Uuid::isValid($first['jti']));
        static::assertNotSame($first['jti'], $second['jti']);
    }

    public function testTokenKeepsAnEmptyPermissionList(): void
    {
        $claims = $this->decodeClaims($this->generator->encode(new AppAclToken()));

        static::assertSame([], $claims['permissions']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeClaims(string $token): array
    {
        $claims = json_decode((new JoseEncoder())->base64UrlDecode(explode('.', $token)[1]), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($claims);

        return $claims;
    }
}

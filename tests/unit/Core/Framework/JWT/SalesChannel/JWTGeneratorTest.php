<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\JWT\SalesChannel;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IdentifiedBy;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\RelatedTo;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\JWT\JWTException;
use Shopware\Core\Framework\JWT\SalesChannel\JWTGenerator;
use Shopware\Core\Framework\JWT\Struct\JWTStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(JWTGenerator::class)]
class JWTGeneratorTest extends TestCase
{
    public function testEncodeAppliesClaimsBranches(): void
    {
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));
        $dataValidator = static::createStub(DataValidator::class);

        $jwtStructClass = (new class extends JWTStruct {
            public string $foo;

            public ?string $nullValue;
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        $jwt = new $jwtStructClass([
            RegisteredClaims::AUDIENCE => ['audA'],
            RegisteredClaims::SUBJECT => 'subject-1',
            RegisteredClaims::ISSUER => 'issuer-1',
            RegisteredClaims::ID => 'id-123',
            'foo' => 'bar',
            'nullValue' => null,
            // Date claims should be ignored in the foreach (handled earlier)
            RegisteredClaims::ISSUED_AT => new \DateTimeImmutable('-1 minute'),
            RegisteredClaims::NOT_BEFORE => new \DateTimeImmutable('-1 minute'),
            RegisteredClaims::EXPIRATION_TIME => new \DateTimeImmutable('+1 hour'),
        ]);

        $tokenString = $generator->encode($jwt);
        $token = $config->parser()->parse($tokenString);
        static::assertInstanceOf(UnencryptedToken::class, $token);

        $claims = $token->claims();
        static::assertSame('issuer-1', $claims->get(RegisteredClaims::ISSUER));
        static::assertSame('subject-1', $claims->get(RegisteredClaims::SUBJECT));
        static::assertSame('id-123', $claims->get(RegisteredClaims::ID));
        static::assertSame(['audA'], $claims->get(RegisteredClaims::AUDIENCE));
        static::assertSame('bar', $claims->get('foo'));
        static::assertInstanceOf(\DateTimeImmutable::class, $claims->get(RegisteredClaims::ISSUED_AT));
        static::assertInstanceOf(\DateTimeImmutable::class, $claims->get(RegisteredClaims::NOT_BEFORE));
        static::assertInstanceOf(\DateTimeImmutable::class, $claims->get(RegisteredClaims::EXPIRATION_TIME));
    }

    public function testEncodeUsesDefaultLifetimeForDates(): void
    {
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));
        $dataValidator = static::createStub(DataValidator::class);

        $jwtStructClass = (new class extends JWTStruct {
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        $jwt = new $jwtStructClass([]); // no explicit dates -> use defaults

        $tokenString = $generator->encode($jwt);
        $token = $config->parser()->parse($tokenString);
        static::assertInstanceOf(UnencryptedToken::class, $token);

        $claims = $token->claims();
        $iat = $claims->get(RegisteredClaims::ISSUED_AT);
        $nbf = $claims->get(RegisteredClaims::NOT_BEFORE);
        $exp = $claims->get(RegisteredClaims::EXPIRATION_TIME);

        static::assertInstanceOf(\DateTimeImmutable::class, $iat);
        static::assertInstanceOf(\DateTimeImmutable::class, $nbf);
        static::assertInstanceOf(\DateTimeImmutable::class, $exp);

        static::assertSame($iat->getTimestamp(), $nbf->getTimestamp(), 'nbf should equal iat when not provided');
        static::assertSame(3600, $exp->getTimestamp() - $iat->getTimestamp(), 'exp should be iat + 3600 by default');
    }

    public function testDecodeThrowsOnEmptyToken(): void
    {
        // use real configuration (final class)
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));
        $dataValidator = static::createStub(DataValidator::class);

        $jwtStructClass = (new class extends JWTStruct {
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        $this->expectException(JWTException::class);
        $generator->decode('');
    }

    public function testDecodeThrowsWhenValidationFails(): void
    {
        // Real configuration and real validator with failing constraint (aud mismatch)
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));
        $config = $config->withValidationConstraints(
            new SignedWith($config->signer(), $config->verificationKey()),
            new LooseValidAt(new NativeClock('UTC')),
            new PermittedFor('expected-aud') // will fail
        );

        // Build a real token that doesn't satisfy the PermittedFor constraint
        $now = new \DateTimeImmutable();
        $token = $config->builder()
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+1 hour'))
            ->identifiedBy('id-x')
            ->permittedFor('wrong-aud')
            ->relatedTo('sub-x')
            ->issuedBy('iss-x')
            ->withClaim('k', 'v')
            ->getToken($config->signer(), $config->signingKey());

        $dataValidator = static::createStub(DataValidator::class);

        $jwtStructClass = (new class extends JWTStruct {
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        $this->expectException(JWTException::class);
        $generator->decode($token->toString());
    }

    public function testDecodeReturnsAssignedStructOnSuccess(): void
    {
        // Real configuration and constraints that match the token
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));

        $now = new \DateTimeImmutable();
        $token = $config->builder()
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+1 hour'))
            ->identifiedBy('id-ok')
            ->permittedFor('aud-ok')
            ->relatedTo('sub-ok')
            ->issuedBy('iss-ok')
            ->withClaim('foo', 'bar')
            ->getToken($config->signer(), $config->signingKey());

        // Ensure all constraints succeed
        $config = $config->withValidationConstraints(
            new SignedWith($config->signer(), $config->verificationKey()),
            new LooseValidAt(new NativeClock('UTC')),
            new PermittedFor('aud-ok'),
            new IssuedBy('iss-ok'),
            new RelatedTo('sub-ok'),
            new IdentifiedBy('id-ok')
        );

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator->expects($this->once())->method('validate');

        $jwtStructClass = (new class extends JWTStruct {
            public string $foo;
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        $result = $generator->decode($token->toString());
        static::assertInstanceOf($jwtStructClass, $result);

        $vars = $result->getVars();
        static::assertSame('iss-ok', $vars[RegisteredClaims::ISSUER] ?? null);
        static::assertSame('sub-ok', $vars[RegisteredClaims::SUBJECT] ?? null);
        static::assertSame('id-ok', $vars[RegisteredClaims::ID] ?? null);
        static::assertSame('bar', $vars['foo'] ?? null);
        static::assertArrayHasKey(RegisteredClaims::ISSUED_AT, $vars);
        static::assertArrayHasKey(RegisteredClaims::NOT_BEFORE, $vars);
        static::assertArrayHasKey(RegisteredClaims::EXPIRATION_TIME, $vars);
    }

    public function testDecodeReturnsStructWhenValidationDisabled(): void
    {
        // create a configuration and sign a token that would normally fail validation
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));

        $now = new \DateTimeImmutable();
        $token = $config->builder()
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+1 hour'))
            ->identifiedBy('id-disable')
            ->permittedFor('wrong-aud')
            ->relatedTo('sub-disable')
            ->issuedBy('iss-disable')
            ->withClaim('foo', 'bar')
            ->getToken($config->signer(), $config->signingKey());

        // Set validation constraints that would fail (aud mismatch)
        $config = $config->withValidationConstraints(
            new SignedWith($config->signer(), $config->verificationKey()),
            new LooseValidAt(new NativeClock('UTC')),
            new PermittedFor('expected-aud')
        );

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator->expects($this->never())->method('validate');

        $jwtStructClass = (new class extends JWTStruct {
            public string $foo;
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        // disable validation; should return struct despite the failing constraints
        $result = $generator->decode($token->toString(), true);
        static::assertInstanceOf($jwtStructClass, $result);

        $vars = $result->getVars();
        static::assertSame('bar', $vars['foo'] ?? null);
        static::assertSame('iss-disable', $vars[RegisteredClaims::ISSUER] ?? null);
    }

    public function testDecodeThrowsOnInvalidTokenParseException(): void
    {
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));
        $dataValidator = static::createStub(DataValidator::class);

        $jwtStructClass = (new class extends JWTStruct {
        })::class;

        $generator = new class($config, $dataValidator, $jwtStructClass) extends JWTGenerator {
            /**
             * @param class-string<JWTStruct> $jwtStructClass
             */
            public function __construct(
                Configuration $configuration,
                DataValidator $validator,
                private readonly string $jwtStructClass
            ) {
                parent::__construct($configuration, $validator);
            }

            protected function getJWTStructClass(): string
            {
                return $this->jwtStructClass;
            }
        };

        $this->expectException(JWTException::class);
        $this->expectExceptionMessageMatches('/Failed to parse JWT/');

        // invalid token that will cause the parser to throw
        $generator->decode('abc');
    }

    public function testSignSetsRegisteredClaimsAndKeepsEmptyCustomClaims(): void
    {
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));
        $expiresAt = new \DateTimeImmutable('+5 minutes');

        $tokenString = JWTGenerator::sign($config, [
            RegisteredClaims::ISSUER => 'issuer-1',
            RegisteredClaims::AUDIENCE => 'audA',
            RegisteredClaims::SUBJECT => 'subject-1',
            'permissions' => [],
        ], $expiresAt);

        $token = $config->parser()->parse($tokenString);
        static::assertInstanceOf(UnencryptedToken::class, $token);
        static::assertTrue($config->validator()->validate(
            $token,
            new SignedWith($config->signer(), $config->verificationKey()),
            new IssuedBy('issuer-1'),
            new PermittedFor('audA'),
            new RelatedTo('subject-1'),
            new LooseValidAt(new NativeClock()),
        ));

        $claims = $token->claims();
        static::assertSame([], $claims->get('permissions'));
        static::assertTrue(Uuid::isValid((string) $claims->get(RegisteredClaims::ID)));
        static::assertFalse($token->isExpired($expiresAt->modify('-1 second')));
        static::assertTrue($token->isExpired($expiresAt->modify('+1 second')));
        static::assertEquals($claims->get(RegisteredClaims::ISSUED_AT), $claims->get(RegisteredClaims::NOT_BEFORE));
    }

    public function testSignPermitsEveryAudienceOfAList(): void
    {
        $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText(Random::getAlphanumericString(32)));

        $token = $config->parser()->parse(JWTGenerator::sign(
            $config,
            [RegisteredClaims::AUDIENCE => ['audA', 'audB']],
            new \DateTimeImmutable('+5 minutes'),
        ));

        static::assertTrue($token->isPermittedFor('audA'));
        static::assertTrue($token->isPermittedFor('audB'));
    }
}

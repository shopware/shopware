<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\AclToken;

use Lcobucci\JWT\Builder;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder as TokenBuilder;
use Shopware\Core\Framework\JWT\SalesChannel\JWTGenerator;
use Shopware\Core\Framework\JWT\Struct\JWTStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidator;

/**
 * @internal only for use by the app-system
 *
 * @extends JWTGenerator<AppAclToken>
 */
#[Package('framework')]
class AppAclTokenGenerator extends JWTGenerator
{
    private const TOKEN_LIFETIME = 300;

    /**
     * @param non-empty-string $appSecret
     */
    public function __construct(string $appSecret, DataValidator $validator)
    {
        $configuration = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($appSecret))
            ->withBuilderFactory(static fn () => TokenBuilder::new(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates()));

        parent::__construct($configuration, $validator);
    }

    protected function buildToken(JWTStruct $jwt): Builder
    {
        return parent::buildToken($jwt)->withClaim('permissions', $jwt->permissions);
    }

    protected function getTokenLifetime(JWTStruct $jwt): int
    {
        return self::TOKEN_LIFETIME;
    }

    protected function getJWTStructClass(): string
    {
        return AppAclToken::class;
    }
}

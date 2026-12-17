<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Sso;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Grant\PasswordGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Sso\UserService\UserService;

/**
 * @internal
 */
#[Package('framework')]
class ShopwarePasswordGrantType extends PasswordGrant
{
    private ?int $verifiedAt = null;

    public function __construct(
        UserRepositoryInterface $userRepository,
        RefreshTokenRepositoryInterface $refreshTokenRepository,
        private readonly UserService $userService,
        private readonly LocalMfa $mfa,
    ) {
        parent::__construct($userRepository, $refreshTokenRepository);
    }

    protected function validateUser(ServerRequestInterface $request, ClientEntityInterface $client): UserEntityInterface
    {
        $user = parent::validateUser($request, $client);
        $this->verifiedAt = $this->mfa->authenticate($user->getIdentifier(), (array) $request->getParsedBody());
        $this->userService->removeExternalToken($user->getIdentifier());

        return $user;
    }

    protected function issueRefreshToken(AccessTokenEntityInterface $accessToken): ?RefreshTokenEntityInterface
    {
        $refresh = parent::issueRefreshToken($accessToken);
        $id = $accessToken->getUserIdentifier();
        if ($refresh !== null && $id !== null && $this->verifiedAt !== null) {
            $this->mfa->bindRefresh($id, $refresh->getIdentifier(), $this->verifiedAt, $refresh->getExpiryDateTime()->getTimestamp());
        }

        return $refresh;
    }
}

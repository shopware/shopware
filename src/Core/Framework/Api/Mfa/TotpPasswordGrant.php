<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Grant\PasswordGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class TotpPasswordGrant extends PasswordGrant
{
    public function __construct(
        UserRepositoryInterface $users,
        RefreshTokenRepositoryInterface $tokens,
        private readonly LocalMfa $mfa
    ) {
        parent::__construct($users, $tokens);
    }

    protected function validateUser(ServerRequestInterface $request, ClientEntityInterface $client): UserEntityInterface
    {
        $user = parent::validateUser($request, $client);
        $this->mfa->authenticate($user->getIdentifier(), (array) $request->getParsedBody());

        return $user;
    }
}

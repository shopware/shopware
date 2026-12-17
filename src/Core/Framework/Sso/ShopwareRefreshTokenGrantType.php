<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Sso;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\OAuth\AccessToken;
use Shopware\Core\Framework\Api\OAuth\OAuthResource;
use Shopware\Core\Framework\Api\OAuth\RefreshToken;
use Shopware\Core\Framework\Api\OAuth\RefreshTokenRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Sso\TokenService\ExternalTokenService;
use Shopware\Core\Framework\Sso\UserService\ExternalAuthUser;
use Shopware\Core\Framework\Sso\UserService\Token;
use Shopware\Core\Framework\Sso\UserService\UserService;

/**
 * @internal
 */
#[Package('framework')]
class ShopwareRefreshTokenGrantType extends RefreshTokenGrant
{
    private ?string $refreshTokenFamilyId = null;

    private ?string $resource = null;

    private ?int $verifiedAt = null;

    private bool $sso = false;

    public function __construct(
        private readonly RefreshTokenRepository $shopwareRefreshTokenRepository,
        private readonly UserService $userService,
        private readonly ExternalTokenService $tokenService,
        private readonly ClockInterface $clock,
        private readonly LocalMfa $mfa,
    ) {
        parent::__construct($shopwareRefreshTokenRepository);
    }

    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        \DateInterval $accessTokenTTL
    ): ResponseTypeInterface {
        $this->refreshTokenFamilyId = null;
        $this->resource = null;
        $this->verifiedAt = null;
        $this->sso = false;
        $client = $this->validateClient($request);
        $oldRefreshToken = $this->validateOldRefreshToken($request, $client->getIdentifier());
        $this->refreshTokenFamilyId = $this->shopwareRefreshTokenRepository->getRefreshTokenFamilyId($oldRefreshToken['refresh_token_id']);
        if ($this->refreshTokenFamilyId === null) {
            throw OAuthServerException::invalidRefreshToken('Token has been revoked');
        }

        // a refresh keeps the RFC 8707 resource of the original grant
        $this->resource = $this->shopwareRefreshTokenRepository->getRefreshTokenResource($oldRefreshToken['refresh_token_id']);
        $requestedResource = $this->getRequestParameter(OAuthResource::PARAMETER, $request);
        if (\is_string($requestedResource) && ($this->resource === null || OAuthResource::normalize($requestedResource) !== $this->resource)) {
            throw SsoException::refreshTokenResourceMismatch();
        }

        $userId = $oldRefreshToken['user_id'];

        $origin = $client->getIdentifier() === 'administration' ? $this->mfa->origin($userId, $oldRefreshToken['refresh_token_id']) : null;
        if ($client->getIdentifier() === 'administration' && $origin !== 'sso') {
            // Older tokens without a recorded origin must reauthenticate if a policy applies.
            $this->verifiedAt = $this->mfa->refresh($userId, $oldRefreshToken['refresh_token_id']) ?? 0;
        }
        $oAuthUser = $origin === 'password' ? null : $this->userService->searchOAuthUserByUserId($userId);
        if ($oAuthUser instanceof ExternalAuthUser && $oAuthUser->token instanceof Token) {
            $this->sso = $client->getIdentifier() === 'administration';
            $newSsoTokenResult = $this->tokenService->getUserTokenByRefreshToken($oAuthUser->token->refreshToken);
            $oAuthUser = $this->userService->updateOAuthUserWithNewToken($oAuthUser, $newSsoTokenResult);
            $this->userService->saveOAuthUser($oAuthUser);

            // take the shorter token TTL to avoid that the external token gets invalid
            $accessTokenTTL = TokenTimeToLive::getLowerTTL($accessTokenTTL, new \DateInterval('PT' . $newSsoTokenResult->expiresIn . 'S'));
        } elseif ($origin === 'sso') {
            throw OAuthServerException::invalidRefreshToken('External login is no longer available.');
        }

        return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
    }

    protected function issueAccessToken(
        \DateInterval $accessTokenTTL,
        ClientEntityInterface $client,
        ?string $userIdentifier,
        array $scopes = []
    ): AccessTokenEntityInterface {
        $accessToken = parent::issueAccessToken($accessTokenTTL, $client, $userIdentifier, $scopes);

        if ($this->resource !== null && $accessToken instanceof AccessToken) {
            $accessToken->setResource($this->resource);
        }

        return $accessToken;
    }

    protected function issueRefreshToken(AccessTokenEntityInterface $accessToken): ?RefreshTokenEntityInterface
    {
        if ($this->supportsGrantType($accessToken->getClient(), 'refresh_token') === false) {
            return null;
        }

        $refreshToken = $this->refreshTokenRepository->getNewRefreshToken();
        if (!$refreshToken instanceof RefreshToken) {
            return null;
        }

        $refreshToken->setExpiryDateTime($this->clock->now()->add($this->refreshTokenTTL));
        $refreshToken->setAccessToken($accessToken);
        if ($this->refreshTokenFamilyId !== null) {
            $refreshToken->setFamilyId($this->refreshTokenFamilyId);
        }

        $maxGenerationAttempts = self::MAX_RANDOM_TOKEN_GENERATION_ATTEMPTS;

        while ($maxGenerationAttempts-- > 0) {
            $refreshToken->setIdentifier($this->generateUniqueIdentifier());

            try {
                $this->refreshTokenRepository->persistNewRefreshToken($refreshToken);
                $id = $accessToken->getUserIdentifier();
                if ($this->sso && $id !== null) {
                    $this->mfa->bindSso($id, $refreshToken->getIdentifier(), $refreshToken->getExpiryDateTime()->getTimestamp());
                } elseif ($this->verifiedAt !== null && $id !== null) {
                    $this->mfa->bindRefresh($id, $refreshToken->getIdentifier(), $this->verifiedAt, $refreshToken->getExpiryDateTime()->getTimestamp());
                }

                return $refreshToken;
            } catch (UniqueTokenIdentifierConstraintViolationException $exception) {
                if ($maxGenerationAttempts === 0) {
                    throw $exception;
                }
            }
        }

        return $refreshToken;
    }
}

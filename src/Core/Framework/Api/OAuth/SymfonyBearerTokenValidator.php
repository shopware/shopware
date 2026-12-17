<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\OAuth;

use Doctrine\DBAL\Connection;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Exception;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('framework')]
readonly class SymfonyBearerTokenValidator
{
    /**
     * @internal
     */
    public function __construct(
        private AccessTokenRepositoryInterface $accessTokenRepository,
        private Connection $connection,
        private Configuration $jwtConfiguration
    ) {
    }

    /**
     * A token bound to an RFC 8707 resource (the MCP endpoint) is rejected unless the caller explicitly accepts it.
     * Only the authentication of `/api/_mcp` does, see ApiAuthenticationListener.
     */
    public function validateAuthorization(Request $request, bool $acceptResourceBoundToken = false): void
    {
        if ($request->headers->has('authorization') === false) {
            throw OAuthServerException::accessDenied('Missing "Authorization" header');
        }

        $header = $request->headers->get('authorization', '');
        $jwt = \trim((string) \preg_replace('/^\s*Bearer\s/', '', $header));

        if ($jwt === '') {
            throw OAuthServerException::accessDenied('Missing token in "Authorization" header');
        }

        try {
            // Attempt to parse the JWT
            /** @var UnencryptedToken $token */
            $token = $this->jwtConfiguration->parser()->parse($jwt);
        } catch (Exception $exception) {
            throw OAuthServerException::accessDenied($exception->getMessage(), null, $exception);
        }

        try {
            // Attempt to validate the JWT
            $constraints = $this->jwtConfiguration->validationConstraints();
            $this->jwtConfiguration->validator()->assert($token, ...$constraints);
        } catch (RequiredConstraintsViolated $exception) {
            throw OAuthServerException::accessDenied('Access token could not be verified', null, $exception);
        }

        $claims = $token->claims();

        // Check if the token has been revoked
        if ($this->accessTokenRepository->isAccessTokenRevoked($claims->get('jti'))) {
            throw OAuthServerException::accessDenied('Access token has been revoked');
        }

        $aud = $claims->get('aud');
        $resources = [];

        if (\is_array($aud)) {
            $resources = $aud;
            $aud = array_shift($resources);
        }

        // the client id is the first audience, a bound RFC 8707 resource follows it
        $resource = $resources[0] ?? null;
        $isResourceBound = \is_string($resource) && $resource !== '';

        if ($isResourceBound && !$acceptResourceBoundToken) {
            throw ApiException::oauthTokenNotValidForResource();
        }

        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_ACCESS_TOKEN_ID, $claims->get('jti'));
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, $aud);

        if ($isResourceBound) {
            $request->attributes->set(OAuthResource::REQUEST_ATTRIBUTE, $resource);
        }
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_SCOPES, $claims->get('scopes'));

        $userId = $claims->get('sub');

        // for integrations we get the access key as "sub", we only want to set it when it is the real user id
        if ($userId && Uuid::isValid($userId)) {
            $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_USER_ID, $userId);
            /** @var \DateTimeImmutable $issued */
            $issued = $claims->get('iat');
            $this->validateAccessTokenIssuedAt($issued, $userId);
            $request->attributes->set('oauth_authenticated_at', $claims->get('auth_time', $issued->getTimestamp()));
        }
    }

    private function validateAccessTokenIssuedAt(\DateTimeImmutable $tokenIssuedAt, string $userId): void
    {
        $user = $this->connection->createQueryBuilder()
            ->select('last_updated_password_at', 'active')
            ->from('user')
            ->where('id = :userId')
            ->setParameter('userId', Uuid::fromHexToBytes($userId))
            ->executeQuery()
            ->fetchAssociative();

        if ($user === false || !(bool) $user['active']) {
            throw OAuthServerException::accessDenied('Access token is invalid');
        }

        $lastUpdatedPasswordAt = $user['last_updated_password_at'];

        if ($lastUpdatedPasswordAt === null) {
            return;
        }

        $lastUpdated = new \DateTime($lastUpdatedPasswordAt);

        if ($lastUpdated > $tokenIssuedAt) {
            throw OAuthServerException::accessDenied('Access token is expired');
        }
    }
}

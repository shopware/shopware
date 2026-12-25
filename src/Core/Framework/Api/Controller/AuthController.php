<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('fundamentals@framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class AuthController extends AbstractController
{
    /**
     * @internal
     */
    public function __construct(
        private readonly AuthorizationServer $authorizationServer,
        private readonly PsrHttpFactory $psrHttpFactory,
        private readonly RateLimiter $rateLimiter,
        private readonly Connection $connection,
    ) {
    }

    #[Route(path: '/api/oauth/token', name: 'api.oauth.token', defaults: ['auth_required' => false], methods: ['POST'])]
    public function token(Request $request): Response
    {
        $response = new Response();

        $psr7Request = $this->psrHttpFactory->createRequest($request);
        $body = (array) $psr7Request->getParsedBody();
        $grantType = $body['grant_type'] ?? null;
        $username = $body['username'] ?? null;
        $usernameKey = $grantType === 'password' && \is_scalar($username)
            ? RateLimitKey::getIdentifierKey(trim((string) $username))
            : null;
        $clientIpKey = RateLimitKey::getNetworkKey($request->getClientIp());
        $combinedKey = ($usernameKey ?? 'client') . '-' . $clientIpKey;
        $clientKey = $usernameKey === null ? $combinedKey : $clientIpKey;

        try {
            $this->rateLimiter->ensureAccepted(RateLimiter::OAUTH, $combinedKey);
            if ($usernameKey !== null) {
                $this->rateLimiter->ensureAcceptedIfConfigured(RateLimiter::OAUTH_USER, $usernameKey);
            }
            $this->rateLimiter->ensureAcceptedIfConfigured(RateLimiter::OAUTH_CLIENT, $clientKey);
        } catch (RateLimitExceededException $exception) {
            if (!Feature::isActive('v6.8.0.0')) {
                // @deprecated tag:v6.8.0 - Remove this branch, only `ApiException::authThrottled` remains
                Feature::silent('v6.8.0.0', static fn (): never => throw ApiException::notificationThrottled($exception->getWaitTime(), $exception));
            }

            throw ApiException::authThrottled($exception->getWaitTime(), $exception);
        }

        $psr7Response = $this->psrHttpFactory->createResponse($response);

        if (\in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
            $response = $this->respondToAccessTokenRequestInTransaction($psr7Request, $psr7Response);
        } else {
            $response = $this->authorizationServer->respondToAccessTokenRequest($psr7Request, $psr7Response);
        }

        $this->rateLimiter->reset(RateLimiter::OAUTH, $combinedKey);
        if ($usernameKey !== null) {
            $this->rateLimiter->resetIfConfigured(RateLimiter::OAUTH_USER, $usernameKey);
        }
        $this->rateLimiter->resetIfConfigured(RateLimiter::OAUTH_CLIENT, $clientKey);

        return (new HttpFoundationFactory())->createResponse($response);
    }

    private function respondToAccessTokenRequestInTransaction(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $this->connection->beginTransaction();

        try {
            $response = $this->authorizationServer->respondToAccessTokenRequest($request, $response);
            $this->connection->commit();

            return $response;
        } catch (OAuthServerException $exception) {
            $this->connection->commit();

            throw $exception;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }
    }
}

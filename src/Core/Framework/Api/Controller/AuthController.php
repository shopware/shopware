<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use League\OAuth2\Server\AuthorizationServer;
use Shopware\Core\Framework\Api\Controller\Exception\AuthThrottledException;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
#[Package('fundamentals@framework')]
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
        $cacheKey = ($usernameKey ?? 'client') . '-' . $clientIpKey;

        try {
            $this->rateLimiter->ensureAccepted(RateLimiter::OAUTH, $cacheKey);
        } catch (RateLimitExceededException $exception) {
            throw new AuthThrottledException($exception->getWaitTime(), $exception);
        }

        $psr7Response = $this->psrHttpFactory->createResponse($response);

        if (\in_array($request->request->getString('grant_type'), ['password', 'refresh_token'], true)) {
            $this->connection->beginTransaction();
            try {
                $response = $this->authorizationServer->respondToAccessTokenRequest($psr7Request, $psr7Response);
            } catch (\Throwable $exception) {
                if ($exception instanceof MfaChallenge) {
                    // Preserve pending setup and consumed codes across challenges.
                    $this->connection->commit();

                    return $exception->response();
                }
                $this->connection->rollBack();

                throw $exception;
            }
            $this->connection->commit();
        } else {
            $response = $this->authorizationServer->respondToAccessTokenRequest($psr7Request, $psr7Response);
        }

        $this->rateLimiter->reset(RateLimiter::OAUTH, $cacheKey);

        return (new HttpFoundationFactory())->createResponse($response);
    }
}

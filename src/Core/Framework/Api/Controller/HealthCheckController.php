<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Controller;

use League\OAuth2\Server\Exception\OAuthServerException;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\HealthCheck\Event\HealthCheckEvent;
use Shopware\Core\Framework\Api\OAuth\SymfonyBearerTokenValidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\SystemCheck\SystemChecker;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class HealthCheckController
{
    public const HEADER_AUTHORIZATION = 'Authorization';

    /**
     * @internal
     */
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SystemChecker $systemChecker,
        private readonly SymfonyBearerTokenValidator $tokenValidator,
        private readonly ?string $staticToken,
    ) {
    }

    /**
     * This is a simple health check to check that the basic application runs.
     * Use it in Docker HEALTHCHECK with curl --silent --fail http://localhost/api/_info/health-check
     */
    #[Route(path: '/api/_info/health-check', name: 'api.info.health.check', defaults: ['auth_required' => false], methods: ['GET'])]
    public function check(Context $context): Response
    {
        $event = new HealthCheckEvent($context);
        $this->eventDispatcher->dispatch($event);

        $response = new Response('');
        $response->setPrivate();

        return $response;
    }

    #[Route(path: '/api/_info/system-health-check', name: 'api.info.system-health.check', defaults: ['auth_required' => false], methods: ['GET'])]
    public function health(Request $request): Response
    {
        $this->validateStaticOrBearerAuthorization($request);

        $executionContextRaw = $request->query->getString('context', SystemCheckExecutionContext::WEB->value);
        $executionContext = SystemCheckExecutionContext::tryFrom($executionContextRaw);
        if (!$executionContext instanceof SystemCheckExecutionContext) {
            throw ApiException::badRequest('Invalid execution context: ' . $executionContextRaw);
        }

        $result = $this->systemChecker->check($executionContext);

        return (new JsonResponse(['checks' => $result]))->setPrivate();
    }

    /**
     * @param list<string>|null $checks
     *
     * @internal
     */
    #[Route(
        path: '/api/_info/system-check/latest-results',
        name: 'api.info.system-check.latest-results',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system:system_health']],
        methods: ['GET'],
    )]
    public function latestSystemCheckResults(
        #[MapQueryParameter]
        ?array $checks = null,
    ): JsonResponse {
        return new JsonResponse([
            'checks' => $this->systemChecker->checks($checks),
            'results' => $this->systemChecker->latestResults($checks),
        ]);
    }

    /**
     * Queues the checks named in the body, all checks without names. Their results show up in latestSystemCheckResults()
     * once a worker ran them.
     *
     * @internal
     */
    #[Route(
        path: '/api/_action/system-check/run',
        name: 'api.action.system-check.run',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system:system_health']],
        methods: ['POST'],
    )]
    public function runSystemChecks(Request $request): Response
    {
        $names = $request->request->has('checks') ? array_values(array_map(strval(...), $request->request->all('checks'))) : null;
        $this->systemChecker->queueCheck($names);

        return new Response(null, Response::HTTP_ACCEPTED);
    }

    /**
     * Validates Authorization header for either a 'Static' token or 'Bearer' token that is valid
     * Otherwise throws exception.
     *
     * @throws OAuthServerException
     */
    private function validateStaticOrBearerAuthorization(Request $request): void
    {
        $authorizationHeader = $request->headers->get(self::HEADER_AUTHORIZATION);
        if (
            $this->staticToken !== null
            && $this->staticToken !== ''
            && $authorizationHeader !== null
            && str_contains($authorizationHeader, 'Static')
        ) {
            $token = \trim((string) \preg_replace('/^\s*Static\s/', '', $authorizationHeader));

            // compare header token against configured static token
            if ($token !== $this->staticToken) {
                throw OAuthServerException::accessDenied('Static token is invalid');
            }
        } else {
            $this->tokenValidator->validateAuthorization($request);
        }
    }
}

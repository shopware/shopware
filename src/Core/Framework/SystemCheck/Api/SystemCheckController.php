<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck\Api;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\SystemCheck\BaseCheck;
use Shopware\Core\Framework\SystemCheck\Check\StoredResult;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\SystemCheck\SystemChecker;
use Shopware\Core\Framework\SystemCheck\SystemCheckResultStorage;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class SystemCheckController
{
    /**
     * @param iterable<BaseCheck> $checks
     */
    public function __construct(
        private readonly iterable $checks,
        private readonly SystemCheckResultStorage $resultStorage,
        private readonly SystemChecker $systemChecker,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/api/_info/system-check/results', name: 'api.info.system-check.results', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system:system_health']], methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['checks' => $this->results()]);
    }

    /**
     * Queues the slow checks and answers with every check like list(), so the fast ones come back right away.
     */
    #[Route(path: '/api/_action/system-check/run', name: 'api.action.system-check.run', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system:system_health']], methods: ['POST'])]
    public function run(Request $request): JsonResponse
    {
        $this->systemChecker->queueCheck($request->query->has('check') ? $request->query->getString('check') : null);

        return new JsonResponse(['checks' => $this->results()], Response::HTTP_ACCEPTED);
    }

    /**
     * Checks that are fast enough for a web request run now, every other check shows its last stored result.
     *
     * @return list<array<string, mixed>>
     */
    private function results(): array
    {
        $now = $this->clock->now();
        $stored = $this->resultStorage->all();

        $live = [];
        foreach ($this->systemChecker->check(SystemCheckExecutionContext::WEB) as $webResult) {
            $live[$webResult->name] = new StoredResult($webResult, $now);
        }

        $checks = [];
        foreach ($this->checks as $check) {
            $last = $check->allowedToRunIn(SystemCheckExecutionContext::WEB)
                ? $live[$check->name()] ?? null
                : $stored[$check->name()] ?? null;

            $checks[] = [
                'name' => $check->name(),
                'category' => $check->category()->name,
                'tags' => $check->tags(),
                'result' => $last === null ? null : [
                    'status' => $last->result->status->value,
                    'healthy' => $last->result->healthy,
                    'message' => $last->result->message,
                    'extra' => $last->result->extra,
                    'checkedAt' => $last->checkedAt->format(\DATE_ATOM),
                    'stale' => $last->checkedAt->getTimestamp() + $check->ttl() < $now->getTimestamp(),
                ],
            ];
        }

        return $checks;
    }
}

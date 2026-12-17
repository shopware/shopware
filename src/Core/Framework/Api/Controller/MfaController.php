<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Controller;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Api\OAuth\Scope\UserVerifiedScope;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class MfaController
{
    public function __construct(private readonly LocalMfa $mfa, private readonly ClockInterface $clock, private readonly MfaPolicy $policy)
    {
    }

    #[Route(path: '/api/_action/user/mfa', name: 'api.action.user.mfa', methods: ['GET'])]
    public function status(Context $context): JsonResponse
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource || !$source->getUserId()) {
            throw ApiException::missingPrivileges(['user:read']);
        }
        $states = $this->mfa->states();

        return new JsonResponse(['states' => (object) ($source->isAdmin() ? $states : array_intersect_key($states, [$source->getUserId() => true]))], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route(path: '/api/_action/user/{userId}/reset-mfa', name: 'api.action.user.reset_mfa', methods: ['POST'])]
    public function reset(string $userId, Context $context, Request $request): JsonResponse
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource || !$source->isAdmin() || !$source->getUserId() || !Uuid::isValid($userId) || strtolower($userId) === $source->getUserId()) {
            throw ApiException::missingPrivileges(['admin']);
        }
        $this->requireVerified($request);

        return new JsonResponse(['ticket' => $this->mfa->reset(strtolower($userId), $source->getUserId())], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route(path: '/api/_action/user/mfa-policy', name: 'api.action.user.mfa_policy', methods: ['GET', 'POST'])]
    public function policy(Context $context, Request $request): JsonResponse
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource || !$source->isAdmin() || !$source->getUserId()) {
            throw ApiException::missingPrivileges(['admin']);
        }
        if ($request->isMethod('POST')) {
            $this->requireVerified($request);
            $rules = $request->request->all()['rules'] ?? null;
            if (!\is_array($rules) || !array_is_list($rules)) {
                throw ApiException::invalidMfaRule();
            }
            $this->policy->save($rules, $source->getUserId());
        }

        return new JsonResponse(['rules' => $this->policy->rules()], 200, ['Cache-Control' => 'no-store']);
    }

    private function requireVerified(Request $request): void
    {
        if ($request->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID) !== 'administration'
            || !\in_array(UserVerifiedScope::IDENTIFIER, $request->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_SCOPES, []), true)
            || $request->attributes->getInt('oauth_authenticated_at') > $this->clock->now()->getTimestamp()
            || $request->attributes->getInt('oauth_authenticated_at') < $this->clock->now()->getTimestamp() - 300) {
            throw ApiException::invalidScopeAccessToken(UserVerifiedScope::IDENTIFIER);
        }
    }
}

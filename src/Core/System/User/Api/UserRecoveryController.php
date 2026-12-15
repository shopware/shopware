<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Api;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('fundamentals@framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID], PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST => true])]
class UserRecoveryController extends AbstractController
{
    /**
     * @internal
     */
    public function __construct(
        private readonly UserRecoveryService $userRecoveryService,
        private readonly RateLimiter $rateLimiter,
        private readonly bool $userRecoveryEnabled = true
    ) {
    }

    #[Route(path: '/api/_action/user/user-recovery', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery', methods: ['POST'])]
    public function createUserRecovery(Request $request, Context $context): Response
    {
        if (!$this->userRecoveryEnabled) {
            // Silently do nothing to avoid revealing that the flow is disabled or whether the email exists.
            return new Response();
        }

        $email = (string) $request->request->get('email');
        $emailKey = mb_strtolower(mb_trim($email));
        $clientIp = (string) $request->getClientIp();

        $this->rateLimiter->ensureAccepted(RateLimiter::USER_RECOVERY_CLIENT, $this->clientNetworkKey($request));
        $this->rateLimiter->ensureAccepted(RateLimiter::USER_RECOVERY, $emailKey . '-' . $clientIp);
        // last, so a request blocked by an IP limit does not use up the limit of the email owner
        $this->rateLimiter->ensureAcceptedIfConfigured(RateLimiter::USER_RECOVERY_USER, $emailKey);

        $this->userRecoveryService->generateUserRecovery($email, $context);

        return new Response();
    }

    #[Route(path: '/api/_action/user/user-recovery/token/check', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery.token.check', methods: ['POST'])]
    public function checkUserRecoveryToken(#[\SensitiveParameter] Request $request, Context $context): Response
    {
        $this->ensureTokenGuessingIsLimited($request);

        return $this->tokenCheckResponse((string) $request->request->get('token'), $context);
    }

    /**
     * @deprecated tag:v6.8.0 - Route will be removed. Use the POST route "api.action.user.user-recovery.token.check", which keeps the token out of the query string.
     */
    #[Route(path: '/api/_action/user/user-recovery/hash', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery.hash', methods: ['GET'])]
    public function checkUserRecovery(#[\SensitiveParameter] Request $request, Context $context): Response
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            'Route "api.action.user.user-recovery.hash" is deprecated and will be removed in v6.8.0.0. Use "api.action.user.user-recovery.token.check" instead.'
        );

        $this->ensureTokenGuessingIsLimited($request);

        return $this->tokenCheckResponse((string) $request->query->get('hash'), $context);
    }

    #[Route(path: '/api/_action/user/user-recovery/password', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery.password', methods: ['PATCH'])]
    public function updateUserPassword(#[\SensitiveParameter] Request $request, Context $context): Response
    {
        if (!$this->userRecoveryEnabled) {
            return $this->getErrorResponse();
        }

        $this->ensureTokenGuessingIsLimited($request);

        $token = $this->readToken($request);
        $password = (string) $request->request->get('password');
        $passwordConfirm = (string) $request->request->get('passwordConfirm');

        if ($passwordConfirm !== $password) {
            return $this->getErrorResponse();
        }

        // Read the account before redemption consumes the recovery; the limiters below are keyed on it.
        $recovery = $this->userRecoveryService->getRecoveryByToken($token);
        if ($recovery === null) {
            return $this->getErrorResponse();
        }

        if (!$this->userRecoveryService->updatePassword($token, $password, $context)) {
            return $this->getErrorResponse();
        }

        $this->rateLimiter->reset(RateLimiter::USER_RECOVERY_TOKEN, $this->clientNetworkKey($request));
        $usernameKey = mb_strtolower(mb_trim($recovery->getUsername()));
        $this->rateLimiter->reset(RateLimiter::OAUTH, $usernameKey . '-' . $request->getClientIp());
        $this->rateLimiter->resetIfConfigured(RateLimiter::OAUTH_USER, $usernameKey);
        $this->rateLimiter->resetIfConfigured(RateLimiter::OAUTH_CLIENT, (string) $request->getClientIp());
        $emailKey = mb_strtolower(mb_trim($recovery->getUser()->getEmail()));
        $this->rateLimiter->reset(RateLimiter::USER_RECOVERY, $emailKey . '-' . $request->getClientIp());
        $this->rateLimiter->resetIfConfigured(RateLimiter::USER_RECOVERY_USER, $emailKey);

        return new Response();
    }

    private function ensureTokenGuessingIsLimited(Request $request): void
    {
        $this->rateLimiter->ensureAccepted(RateLimiter::USER_RECOVERY_TOKEN, $this->clientNetworkKey($request));
    }

    /**
     * An IPv6 client can rotate through its whole /64, so the network shares one limit.
     */
    private function clientNetworkKey(Request $request): string
    {
        $clientIp = (string) $request->getClientIp();

        return $clientIp === '' ? '' : IpUtils::anonymize($clientIp, 0, 8);
    }

    private function readToken(#[\SensitiveParameter] Request $request): string
    {
        $token = (string) $request->request->get('token');

        if ($token !== '') {
            return $token;
        }

        if (!$request->request->has('hash')) {
            return '';
        }

        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            'Sending the recovery token as "hash" is deprecated, send it as "token" instead.'
        );

        return (string) $request->request->get('hash');
    }

    private function tokenCheckResponse(#[\SensitiveParameter] string $token, Context $context): Response
    {
        $valid = $this->userRecoveryEnabled
            && $token !== ''
            && $this->userRecoveryService->checkToken($token, $context);

        return new Response('', $valid ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST, ['Cache-Control' => 'private, no-store']);
    }

    private function getErrorResponse(): Response
    {
        return new Response('', Response::HTTP_BAD_REQUEST);
    }
}

<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Api;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['api'], PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST => true])]
#[Package('fundamentals@framework')]
class UserRecoveryController extends AbstractController
{
    /**
     * @internal
     */
    public function __construct(
        private readonly UserRecoveryService $userRecoveryService,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    #[Route(path: '/api/_action/user/user-recovery', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery', methods: ['POST'])]
    public function createUserRecovery(Request $request, Context $context): Response
    {
        $email = (string) $request->request->get('email');

        $this->rateLimiter->ensureAccepted(
            RateLimiter::USER_RECOVERY,
            strtolower($email) . '-' . $request->getClientIp()
        );

        $this->userRecoveryService->generateUserRecovery($email, $context);

        return new Response();
    }

    #[Route(path: '/api/_action/user/user-recovery/token/check', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery.token.check', methods: ['POST'])]
    public function checkUserRecoveryToken(#[\SensitiveParameter] Request $request, Context $context): Response
    {
        $this->ensureTokenGuessingIsLimited($request);

        return $this->tokenCheckResponse((string) $request->request->get('token'), $context);
    }

    #[Route(path: '/api/_action/user/user-recovery/hash', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery.hash', methods: ['GET'])]
    public function checkUserRecovery(#[\SensitiveParameter] Request $request, Context $context): Response
    {
        $this->ensureTokenGuessingIsLimited($request);

        return $this->tokenCheckResponse((string) $request->query->get('hash'), $context);
    }

    #[Route(path: '/api/_action/user/user-recovery/password', defaults: ['auth_required' => false], name: 'api.action.user.user-recovery.password', methods: ['PATCH'])]
    public function updateUserPassword(#[\SensitiveParameter] Request $request, Context $context): Response
    {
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
        $this->rateLimiter->reset(RateLimiter::OAUTH, mb_strtolower(mb_trim($recovery->getUsername())) . '-' . $request->getClientIp());
        $this->rateLimiter->reset(RateLimiter::USER_RECOVERY, strtolower($recovery->getUser()->getEmail()) . '-' . $request->getClientIp());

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

        return (string) $request->request->get('hash');
    }

    private function tokenCheckResponse(#[\SensitiveParameter] string $token, Context $context): Response
    {
        $valid = $token !== '' && $this->userRecoveryService->checkToken($token, $context);

        return new Response('', $valid ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST, ['Cache-Control' => 'private, no-store']);
    }

    private function getErrorResponse(): Response
    {
        return new Response('', Response::HTTP_BAD_REQUEST);
    }
}

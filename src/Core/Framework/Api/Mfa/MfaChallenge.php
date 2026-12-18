<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @internal
 */
#[Package('framework')]
final class MfaChallenge extends \RuntimeException
{
    /**
     * @param array<string, string> $details
     */
    public function __construct(string $challenge, #[\SensitiveParameter] private readonly array $details = [])
    {
        parent::__construct($challenge);
    }

    public function response(): JsonResponse
    {
        return new JsonResponse(['error' => $this->getMessage()] + $this->details, 400, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}

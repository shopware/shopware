<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MfaChallenge::class)]
class MfaChallengeTest extends TestCase
{
    public function testSetupResponseIsNotCacheable(): void
    {
        $challenge = new MfaChallenge('mfa_setup', ['secret' => 'example']);
        $response = $challenge->response();
        static::assertSame(400, $response->getStatusCode());
        static::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        static::assertSame('mfa_setup', $challenge->getMessage());
        static::assertJsonStringEqualsJsonString('{"error":"mfa_setup","secret":"example"}', (string) $response->getContent());
    }
}

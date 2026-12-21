<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AclToken\AppAclTokenIssuer;
use Shopware\Core\Framework\App\AclToken\IssuedAppAclToken;
use Shopware\Core\Framework\App\Api\AppAclTokenController;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppAclTokenController::class)]
class AppAclTokenControllerTest extends TestCase
{
    public function testRespondsWithTheIssuedTokenAndItsExpiry(): void
    {
        $context = Context::createDefaultContext();
        $issuer = $this->createMock(AppAclTokenIssuer::class);
        $issuer->expects($this->once())
            ->method('issue')
            ->with('SwagExample', $context)
            ->willReturn(new IssuedAppAclToken('a-signed-token', new \DateTimeImmutable('2026-12-02 10:05:00 UTC')));

        $response = (new AppAclTokenController($issuer))->generate('SwagExample', $context);

        static::assertSame(
            ['token' => 'a-signed-token', 'expiresAt' => '2026-12-02T10:05:00+00:00'],
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)
        );
    }
}

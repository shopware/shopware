<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Controller\MfaController;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MfaController::class)]
class MfaControllerTest extends TestCase
{
    public function testSystemContextCannotIssueResetTickets(): void
    {
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->never())->method('reset');
        $controller = new MfaController($mfa, new MockClock(), new MfaPolicy(static::createStub(Connection::class), new NullLogger()));
        $this->expectException(MissingPrivilegeException::class);
        $controller->reset(Uuid::randomHex(), Context::createDefaultContext(), new Request());
    }
}

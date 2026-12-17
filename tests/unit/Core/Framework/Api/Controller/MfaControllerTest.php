<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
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
    public function testStatusIsScopedAndResetRequiresRecentVerification(): void
    {
        $actor = Uuid::randomHex();
        $target = Uuid::randomHex();
        $source = new AdminApiSource($actor);
        $context = new Context($source);
        $clock = new MockClock('2026-01-15T10:00:00Z');
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->method('states')->willReturn([$actor => 'enabled', $target => 'reset']);
        $mfa->expects($this->once())->method('reset')->with($target, $actor)->willReturn('ticket');
        $controller = new MfaController($mfa, $clock, new MfaPolicy(static::createStub(Connection::class), new NullLogger()));
        static::assertJsonStringEqualsJsonString(json_encode(['states' => [$actor => 'enabled']], \JSON_THROW_ON_ERROR), (string) $controller->status($context)->getContent());

        $source->setIsAdmin(true);
        $request = new Request(attributes: [
            'oauth_client_id' => 'administration',
            'oauth_scopes' => ['user-verified'],
            'oauth_authenticated_at' => $clock->now()->getTimestamp(),
        ]);
        $clock->sleep(300);
        static::assertJsonStringEqualsJsonString('{"ticket":"ticket"}', (string) $controller->reset($target, $context, $request)->getContent());
        $clock->sleep(1);
        $this->expectException(ApiException::class);
        $controller->reset($target, $context, $request);
    }

    public function testPolicyRequiresAnAdministratorAndFreshVerificationToWrite(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $context = new Context($source);
        $source->setIsAdmin(true);
        $clock = new MockClock();
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([]);
        $controller = new MfaController(static::createStub(LocalMfa::class), $clock, new MfaPolicy($connection, new NullLogger()));
        $request = new Request();
        $before = $controller->policy($context, $request);
        static::assertSame(200, $before->getStatusCode());

        $request->setMethod('POST');
        $request->request->set('rules', []);
        $request->attributes->add([
            'oauth_client_id' => 'administration',
            'oauth_scopes' => ['user-verified'],
            'oauth_authenticated_at' => $clock->now()->getTimestamp(),
        ]);
        static::assertSame($before->getContent(), $controller->policy($context, $request)->getContent());
        $clock->sleep(301);
        $this->expectException(ApiException::class);
        $controller->policy($context, $request);
    }

    public function testNonAdministratorCannotReadPolicy(): void
    {
        $controller = new MfaController(static::createStub(LocalMfa::class), new MockClock(), new MfaPolicy(static::createStub(Connection::class), new NullLogger()));
        $this->expectException(MissingPrivilegeException::class);
        $controller->policy(new Context(new AdminApiSource(Uuid::randomHex())), new Request());
    }

    public function testSystemContextCannotIssueResetTickets(): void
    {
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->never())->method('reset');
        $controller = new MfaController($mfa, new MockClock(), new MfaPolicy(static::createStub(Connection::class), new NullLogger()));
        $this->expectException(MissingPrivilegeException::class);
        $controller->reset(Uuid::randomHex(), Context::createDefaultContext(), new Request());
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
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
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MfaController::class)]
class MfaControllerTest extends TestCase
{
    public function testNonAdministratorOnlySeesTheirOwnStatus(): void
    {
        $actor = Uuid::randomHex();
        $target = Uuid::randomHex();
        $context = new Context(new AdminApiSource($actor));
        $mfa = static::createStub(LocalMfa::class);
        $mfa->method('states')->willReturn([$actor => 'enabled', $target => 'reset']);
        $controller = $this->createController($mfa);

        static::assertJsonStringEqualsJsonString(json_encode(['states' => [$actor => 'enabled']], \JSON_THROW_ON_ERROR), (string) $controller->status($context)->getContent());
    }

    public function testVerifiedAdministratorCanResetAnotherUserWithoutAnAuthenticationTimestamp(): void
    {
        $actor = Uuid::randomHex();
        $target = Uuid::randomHex();
        $source = new AdminApiSource($actor);
        $source->setIsAdmin(true);
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->once())->method('reset')->with($target, $actor)->willReturn('ticket');
        $controller = $this->createController($mfa);
        $request = new Request(attributes: [
            'oauth_client_id' => 'administration',
            'oauth_scopes' => ['user-verified'],
        ]);

        $response = $controller->reset($target, new Context($source), $request);
        static::assertJsonStringEqualsJsonString('{"ticket":"ticket"}', (string) $response->getContent());
    }

    #[TestWith(['administration', 'write'])]
    #[TestWith(['other-client', 'user-verified'])]
    public function testResetRequiresVerifiedScopeOnTheAdministrationClient(string $client, string $scope): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin(true);
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->never())->method('reset');
        $controller = $this->createController($mfa);
        $request = new Request(attributes: ['oauth_client_id' => $client, 'oauth_scopes' => [$scope]]);

        $this->expectExceptionObject(ApiException::invalidScopeAccessToken('user-verified'));
        $controller->reset(Uuid::randomHex(), new Context($source), $request);
    }

    public function testVerifiedAdministratorCanUpdatePolicyWithoutAnAuthenticationTimestamp(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $context = new Context($source);
        $source->setIsAdmin(true);
        $controller = $this->createController(static::createStub(LocalMfa::class));
        $request = new Request();
        $before = $controller->policy($context, $request);
        static::assertSame(200, $before->getStatusCode());

        $request->setMethod('POST');
        $request->request->set('rules', []);
        $request->attributes->add([
            'oauth_client_id' => 'administration',
            'oauth_scopes' => ['user-verified'],
        ]);
        static::assertSame($before->getContent(), $controller->policy($context, $request)->getContent());
    }

    public function testAdministratorCannotUpdatePolicyWithoutVerifiedScope(): void
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin(true);
        $controller = $this->createController(static::createStub(LocalMfa::class));
        $request = new Request(request: ['rules' => []], attributes: [
            'oauth_client_id' => 'administration',
            'oauth_scopes' => ['write'],
        ]);
        $request->setMethod('POST');

        $this->expectExceptionObject(ApiException::invalidScopeAccessToken('user-verified'));
        $controller->policy(new Context($source), $request);
    }

    public function testNonAdministratorCannotReadPolicy(): void
    {
        $controller = $this->createController(static::createStub(LocalMfa::class));
        $this->expectException(MissingPrivilegeException::class);
        $controller->policy(new Context(new AdminApiSource(Uuid::randomHex())), new Request());
    }

    public function testSystemContextCannotIssueResetTickets(): void
    {
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->never())->method('reset');
        $controller = $this->createController($mfa);
        $this->expectException(MissingPrivilegeException::class);
        $controller->reset(Uuid::randomHex(), Context::createDefaultContext(), new Request());
    }

    private function createController(LocalMfa $mfa): MfaController
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([]);

        return new MfaController($mfa, new MfaPolicy($connection, new NullLogger()));
    }
}

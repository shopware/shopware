<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Controller\MfaController;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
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
        $controller = new MfaController($mfa);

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
        $controller = new MfaController($mfa);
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
        $controller = new MfaController($mfa);
        $request = new Request(attributes: ['oauth_client_id' => $client, 'oauth_scopes' => [$scope]]);

        $this->expectExceptionObject(ApiException::invalidScopeAccessToken('user-verified'));
        $controller->reset(Uuid::randomHex(), new Context($source), $request);
    }

    public function testSystemContextCannotIssueResetTickets(): void
    {
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->never())->method('reset');
        $controller = new MfaController($mfa);
        $this->expectException(MissingPrivilegeException::class);
        $controller->reset(Uuid::randomHex(), Context::createDefaultContext(), new Request());
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\MfaProof;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MfaProof::class)]
class MfaProofTest extends TestCase
{
    public function testSecureBrowserCookieIsBoundToTheOriginalVerificationTime(): void
    {
        $clock = new MockClock();
        $now = $clock->now()->getTimestamp();
        $requests = new RequestStack();
        $request = Request::create('https://localhost');
        $requests->push($request);
        $connection = static::createStub(Connection::class);
        $stored = [];
        $connection->method('insert')->willReturnCallback(static function (string $table, array $row) use (&$stored): int {
            $stored[$table] = $row;

            return 1;
        });
        $proof = new MfaProof($connection, $requests, $clock);
        $id = Uuid::randomHex();
        static::assertNull($proof->remembered($id, 60));
        $proof->remember($id, 60, $now);
        $cookie = $request->attributes->get(MfaProof::RESPONSE_COOKIE);
        static::assertInstanceOf(Cookie::class, $cookie);
        static::assertSame('__Host-sw-admin-mfa', $cookie->getName());
        static::assertTrue($cookie->isSecure());
        static::assertTrue($cookie->isHttpOnly());
        static::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        static::assertSame($now + 3600, $cookie->getExpiresTime());
        static::assertSame([
            'user_id' => Uuid::fromHexToBytes($id),
            'token_hash' => Hasher::hashSecretBinary('device:' . $cookie->getValue()),
            'verified_at' => $now,
            'expires_at' => $now + 3600,
            'device' => 1,
        ], $stored['mfa_proof']);
        $request->cookies->set($cookie->getName(), $cookie->getValue());
        $connection->method('fetchAssociative')->willReturn(['verified_at' => $now, 'last_updated_password_at' => null]);
        $clock->sleep(3599);
        static::assertSame($now, $proof->remembered($id, 60));
        static::assertNull($proof->remembered($id, 0));
        static::assertNull($proof->remembered($id, 5));
        $clock->sleep(1);
        static::assertNull($proof->remembered($id, 60));
    }

    public function testProofIsRejectedAfterPasswordChangeOrIfTheClockMovesBackwards(): void
    {
        $clock = new MockClock();
        $now = $clock->now()->getTimestamp();
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(
            ['verified_at' => $now - 60, 'last_updated_password_at' => $clock->now()->format(\DATE_ATOM)],
            ['verified_at' => $now + 1, 'last_updated_password_at' => null],
            false
        );
        $proof = new MfaProof($connection, new RequestStack(), $clock);
        $id = Uuid::randomHex();
        static::assertNull($proof->refresh($id, 'changed', null));
        static::assertNull($proof->refresh($id, 'future', null));
        static::assertNull($proof->refresh($id, 'unknown', null));
    }

    public function testPlainHttpCannotIssueOrUseVerificationCookies(): void
    {
        $requests = new RequestStack();
        $request = Request::create('http://localhost', 'GET', [], ['__Host-sw-admin-mfa' => 'example']);
        $requests->push($request);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->never())->method('fetchAssociative');
        $proof = new MfaProof($connection, $requests, new MockClock());
        $id = Uuid::randomHex();
        $proof->remember($id, 60, 123);
        static::assertFalse($request->attributes->has(MfaProof::RESPONSE_COOKIE));
        static::assertNull($proof->remembered($id, 60));
    }
}

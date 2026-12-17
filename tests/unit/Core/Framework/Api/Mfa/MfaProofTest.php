<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\MfaProof;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MfaProof::class)]
class MfaProofTest extends TestCase
{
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

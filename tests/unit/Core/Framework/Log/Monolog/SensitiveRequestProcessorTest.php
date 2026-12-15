<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Log\Monolog;

use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Monolog\SensitiveRequestProcessor;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(SensitiveRequestProcessor::class)]
class SensitiveRequestProcessorTest extends TestCase
{
    public function testRedactsTheQueryStringOfRecoveryRouteDiagnostics(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route "{route}".', [
            'route' => 'api.action.user.user-recovery.hash',
            'route_parameters' => [PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST => true],
            'request_uri' => 'https://example.com/api/_action/user/user-recovery/hash?hash=test-token',
            'method' => 'GET',
        ]);

        $processed = (new SensitiveRequestProcessor())($record);

        static::assertSame([
            'route' => 'api.action.user.user-recovery.hash',
            'route_parameters' => [PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST => true],
            'request_uri' => 'https://example.com/api/_action/user/user-recovery/hash?[redacted]',
            'method' => 'GET',
        ], $processed->context);
    }

    public function testKeepsASensitiveRequestWithoutAQueryStringUntouched(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route "{route}".', [
            'route' => 'api.action.user.user-recovery.token.check',
            'route_parameters' => [PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST => true],
            'request_uri' => 'https://example.com/api/_action/user/user-recovery/token/check',
            'method' => 'POST',
        ]);

        static::assertSame($record, (new SensitiveRequestProcessor())($record));
    }

    public function testPreservesUnrelatedRequestLogs(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route "{route}".', [
            'route' => 'api.info.config',
            'request_uri' => 'https://example.com/api/_info/config',
        ]);

        static::assertSame($record, (new SensitiveRequestProcessor())($record));
    }
}

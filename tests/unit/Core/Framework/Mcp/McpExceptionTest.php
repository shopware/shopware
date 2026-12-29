<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp;

use Mcp\Exception\PromptGetException;
use Mcp\Exception\ResourceReadException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpException::class)]
class McpExceptionTest extends TestCase
{
    public function testThrottledPreservesPreviousException(): void
    {
        $previous = new \RuntimeException('rate limit hit');
        $e = McpException::throttled(30, $previous);

        static::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $e->getStatusCode());
        static::assertSame('MCP__THROTTLED', $e->getErrorCode());
        static::assertSame($previous, $e->getPrevious());
    }

    public function testMissingAuthenticationContextIsUnauthorized(): void
    {
        $e = McpException::missingAuthenticationContext();

        static::assertSame(Response::HTTP_UNAUTHORIZED, $e->getStatusCode());
        static::assertSame('MCP__MISSING_AUTHENTICATION_CONTEXT', $e->getErrorCode());
    }

    public function testOAuthProtectedResourceMetadataUnavailableIsNotFoundWithTheReason(): void
    {
        $previous = new \InvalidArgumentException('must use https');
        $e = McpException::oauthProtectedResourceMetadataUnavailable('http://shop.example/api/_mcp', $previous);

        static::assertSame(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        static::assertSame('MCP__OAUTH_PROTECTED_RESOURCE_METADATA_UNAVAILABLE', $e->getErrorCode());
        static::assertSame('No OAuth protected resource metadata for "http://shop.example/api/_mcp": must use https', $e->getMessage());
        static::assertSame($previous, $e->getPrevious());
    }

    public function testStoreApiDisabledIsNotFound(): void
    {
        $e = McpException::storeApiDisabled();

        static::assertSame(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        static::assertSame('MCP__STORE_API_DISABLED', $e->getErrorCode());
        static::assertSame('The Store API MCP endpoint is not enabled for this sales channel.', $e->getMessage());
    }

    public function testDryRunRollbackFailedKeepsTheCauseOutOfTheMessage(): void
    {
        $previous = new \RuntimeException('SQLSTATE[HY000]: secret_table');
        $operationException = new \RuntimeException('SQLSTATE[23000]: operation failed on secret_table');
        $e = McpException::dryRunRollbackFailed($previous, $operationException);

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $e->getStatusCode());
        static::assertSame('MCP__DRY_RUN_ROLLBACK_FAILED', $e->getErrorCode());
        static::assertSame('Dry-run rollback failed: data may have been persisted.', $e->getMessage());
        static::assertSame($previous, $e->getPrevious());
        static::assertSame($operationException, $e->getOperationException());
    }

    public function testToolResultNotFoundNamesTheIdWithoutSayingWhoStoredIt(): void
    {
        $e = McpException::toolResultNotFound('abc');

        static::assertSame('Tool result "abc" not found. It may have expired or been stored by another caller.', $e->uri);
    }

    public function testOpenApiEntityNotFoundNamesTheEntity(): void
    {
        $e = McpException::openApiEntityNotFound('product');

        static::assertSame('No OpenAPI schema for entity "product". It does not exist, the API does not expose it, or the caller may not read it.', $e->uri);
    }

    public function testAppPromptFailedPassesTheErrorOfTheAppToTheClient(): void
    {
        static::assertSame('ERP unreachable', McpException::appPromptFailed('my-app-context', 'ERP unreachable')->getMessage());
        static::assertSame('App prompt "my-app-context" failed.', McpException::appPromptFailed('my-app-context', '')->getMessage());
        static::assertSame('App prompt "my-app-context" failed.', McpException::appPromptFailed('my-app-context', null)->getMessage());
    }

    public function testInvalidAppPromptMessagesNameThePromptAndPreserveTheFormattingError(): void
    {
        static::assertEquals(
            new PromptGetException('App prompt "my-app-context" returned invalid messages: Invalid message format at index 0.'),
            McpException::appPromptMessagesInvalid('my-app-context', 'Invalid message format at index 0.'),
        );
    }

    public function testAppResourceFailedPassesTheErrorOfTheAppToTheClient(): void
    {
        static::assertSame('ERP unreachable', McpException::appResourceFailed('my-app-stats', 'ERP unreachable')->getMessage());
        static::assertSame('App resource "my-app-stats" failed.', McpException::appResourceFailed('my-app-stats', '')->getMessage());
        static::assertSame('App resource "my-app-stats" failed.', McpException::appResourceFailed('my-app-stats', null)->getMessage());
    }

    public function testAnUnusableAppPromptResponseNamesThePrompt(): void
    {
        static::assertEquals(
            new PromptGetException('App prompt "my-app-context" returned a response that is not valid JSON.'),
            McpException::appPromptResponseNotJson('my-app-context'),
        );
        static::assertEquals(
            new PromptGetException('App prompt "my-app-context" must respond with a JSON array of messages.'),
            McpException::appPromptResponseNotAMessageList('my-app-context'),
        );
    }

    public function testAnUnusableAppResourceResponseNamesTheResource(): void
    {
        static::assertEquals(
            new ResourceReadException('App resource "my-app-stats" returned a response that is not valid JSON.'),
            McpException::appResourceResponseNotJson('my-app-stats'),
        );
        static::assertEquals(
            new ResourceReadException('App resource "my-app-stats" must respond with a JSON object holding a "text" or "blob" string.'),
            McpException::appResourceResponseInvalid('my-app-stats'),
        );
    }
}

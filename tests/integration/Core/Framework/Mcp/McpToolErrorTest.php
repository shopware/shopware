<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * A failed write reaches the client as an error with a stable code and, where the DAL says where it failed,
 * a pointer to the field and the index of the record. No result carries the message of the database.
 *
 * Each case runs as a dry run and as a real write: both end in the same error.
 *
 * @internal
 */
#[Package('framework')]
class McpToolErrorTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    #[DataProvider('dryRunProvider')]
    public function testAValidationFailureNamesTheFieldAndTheRecord(bool $dryRun): void
    {
        $error = $this->failedUpsert('tax', '[{"name":"valid","taxRate":7},{"name":"invalid","taxRate":"abc"}]', $dryRun);

        static::assertSame('validation_failed', $error['code']);
        static::assertSame('/taxRate', $error['pointer']);
        static::assertSame(1, $error['recordIndex']);
    }

    #[DataProvider('dryRunProvider')]
    public function testAMissingRequiredFieldIsReported(bool $dryRun): void
    {
        $error = $this->failedUpsert('tax', '{"taxRate":7}', $dryRun);

        static::assertSame('required_field_missing', $error['code']);
        static::assertSame('/name', $error['pointer']);
        static::assertSame(0, $error['recordIndex']);
    }

    #[DataProvider('dryRunProvider')]
    public function testAMissingReferenceNamesTheForeignKeyField(bool $dryRun): void
    {
        $payload = json_encode(['countryId' => Uuid::randomHex(), 'shortCode' => 'XX', 'name' => 'Nowhere'], \JSON_THROW_ON_ERROR);

        $error = $this->failedUpsert('country_state', $payload, $dryRun);

        static::assertSame('reference_not_found', $error['code']);
        static::assertNull($error['pointer'] ?? null);
        static::assertStringContainsString('"countryId" on "country_state"', $error['message']);
        static::assertStringContainsString('"country"', $error['message']);
    }

    #[DataProvider('dryRunProvider')]
    public function testADuplicateValueNamesTheUniqueField(bool $dryRun): void
    {
        $payload = '{"name":"mcp_duplicate_field","type":"text"}';
        $this->callTool('shopware-entity-upsert', ['entity' => 'custom_field', 'payload' => $payload, 'dryRun' => false]);

        $error = $this->failedUpsert('custom_field', $payload, $dryRun);

        static::assertSame('duplicate_value', $error['code']);
        static::assertNull($error['pointer'] ?? null);
        static::assertStringContainsString('"name" on "custom_field"', $error['message']);
    }

    public function testSeveralFailuresAreListedWithTheirOwnPointer(): void
    {
        $error = $this->failedUpsert('tax', '[{"taxRate":7},{"name":"invalid","taxRate":"abc"}]', true);

        static::assertSame('write_failed', $error['code']);
        static::assertSame([
            ['code' => 'required_field_missing', 'pointer' => '/name', 'recordIndex' => 0],
            ['code' => 'validation_failed', 'pointer' => '/taxRate', 'recordIndex' => 1],
        ], array_map(
            static fn (array $violation): array => array_intersect_key($violation, ['code' => true, 'pointer' => true, 'recordIndex' => true]),
            $error['details']['violations'],
        ));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function dryRunProvider(): iterable
    {
        yield 'dry run' => [true];
        yield 'write' => [false];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedUpsert(string $entity, string $payload, bool $dryRun): array
    {
        $result = $this->callTool('shopware-entity-upsert', ['entity' => $entity, 'payload' => $payload, 'dryRun' => $dryRun]);
        $encoded = json_encode($result, \JSON_THROW_ON_ERROR);

        static::assertTrue($result['isError'] ?? false, $encoded);
        static::assertStringNotContainsString('SQLSTATE', $encoded);
        static::assertStringNotContainsString('Integrity constraint', $encoded);

        $error = $result['structuredContent']['error'] ?? null;
        static::assertIsArray($error, $encoded);

        return $error;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(string $name, array $arguments): array
    {
        $browser = $this->getBrowser();
        $browser->request('POST', '/api/_mcp', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'mcp-tool-error-test', 'version' => '1.0'],
            ],
            'id' => 1,
        ], \JSON_THROW_ON_ERROR));

        $sessionId = $browser->getResponse()->headers->get('mcp-session-id');
        static::assertIsString($sessionId, 'initialize did not return an MCP session id');

        $browser->request('POST', '/api/_mcp', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_MCP_SESSION_ID' => $sessionId], json_encode([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
            'id' => 2,
        ], \JSON_THROW_ON_ERROR));

        $content = (string) $browser->getResponse()->getContent();
        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($response['result'] ?? null, $content);

        return $response['result'];
    }
}

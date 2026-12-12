<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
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

    #[DataProvider('dryRunProvider')]
    public function testAnUnknownFieldIsRejectedAndNothingIsWritten(bool $dryRun): void
    {
        $error = $this->failedUpsert('tax', '[{"name":"mcp_valid","taxRate":7},{"name":"mcp_typo","taxRte":7}]', $dryRun);

        static::assertSame('unknown_field', $error['code']);
        static::assertSame('/taxRte', $error['pointer']);
        static::assertSame(1, $error['recordIndex']);
        static::assertSame('taxRate', $error['details']['suggestion']);
        static::assertSame(0, (int) $this->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM tax WHERE name LIKE \'mcp\\_%\''));
    }

    #[DataProvider('dryRunProvider')]
    public function testAnUnknownFieldInAnAssociationPayloadNamesItsPath(bool $dryRun): void
    {
        $payload = json_encode([
            'name' => 'mcp_product',
            'manufacturer' => ['name' => 'ACME', 'nmae' => 'typo'],
            'categories' => [['id' => Uuid::randomHex()]],
            'translations' => ['en-GB' => ['nmae' => 'typo']],
        ], \JSON_THROW_ON_ERROR);

        $error = $this->failedUpsert('product', $payload, $dryRun);

        static::assertSame('write_failed', $error['code']);
        static::assertSame(
            [['unknown_field', '/manufacturer/nmae'], ['unknown_field', '/translations/en-GB/nmae']],
            array_map(static fn (array $violation): array => [$violation['code'], $violation['pointer']], $error['details']['violations']),
        );
    }

    #[DataProvider('dryRunProvider')]
    public function testAWriteProtectedFieldIsRejectedForTheScopeOfTheRequest(bool $dryRun): void
    {
        $error = $this->failedUpsert('category', '{"name":"mcp_category","childCount":3}', $dryRun);

        static::assertSame('read_only_field', $error['code']);
        static::assertSame('/childCount', $error['pointer']);
        static::assertSame('write_protected', $error['details']['reason']);
    }

    #[DataProvider('dryRunProvider')]
    public function testUpdatedAtIsRejected(bool $dryRun): void
    {
        $error = $this->failedUpsert('tax', '{"name":"mcp_timestamp","taxRate":7,"updatedAt":"2026-01-01T00:00:00+00:00"}', $dryRun);

        static::assertSame('read_only_field', $error['code']);
        static::assertSame('/updatedAt', $error['pointer']);
        static::assertSame('timestamp', $error['details']['reason']);
    }

    public function testCreatedAtIsWrittenWhenTheRecordIsCreated(): void
    {
        $id = Uuid::randomHex();
        $result = $this->callTool('shopware-entity-upsert', [
            'entity' => 'tax',
            'payload' => json_encode(['id' => $id, 'name' => 'mcp_created_at', 'taxRate' => 7, 'createdAt' => '2020-01-02T03:04:05+00:00'], \JSON_THROW_ON_ERROR),
            'dryRun' => false,
        ]);

        static::assertFalse($result['isError'] ?? false, json_encode($result, \JSON_THROW_ON_ERROR));
        static::assertSame(
            '2020-01-02 03:04:05',
            substr((string) $this->getContainer()->get(Connection::class)->fetchOne('SELECT created_at FROM tax WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]), 0, 19),
        );
    }

    #[DataProvider('dryRunProvider')]
    public function testCreatedAtIsRejectedWhenTheRecordExists(bool $dryRun): void
    {
        $id = Uuid::randomHex();
        $created = $this->callTool('shopware-entity-upsert', [
            'entity' => 'tax',
            'payload' => json_encode(['id' => $id, 'name' => 'mcp_exists', 'taxRate' => 7], \JSON_THROW_ON_ERROR),
            'dryRun' => false,
        ]);
        static::assertFalse($created['isError'] ?? false, json_encode($created, \JSON_THROW_ON_ERROR));

        $error = $this->failedUpsert('tax', json_encode(['id' => $id, 'createdAt' => '2020-01-02T03:04:05+00:00'], \JSON_THROW_ON_ERROR), $dryRun);

        static::assertSame('read_only_field', $error['code']);
        static::assertSame('/createdAt', $error['pointer']);
        static::assertSame('timestamp', $error['details']['reason']);
    }

    public function testCreatedAtIsWrittenWhenTheVersionedRecordIsCreated(): void
    {
        $id = Uuid::randomHex();
        $result = $this->callTool('shopware-entity-upsert', [
            'entity' => 'category',
            'payload' => json_encode(['id' => $id, 'name' => 'mcp_category_created_at', 'createdAt' => '2020-01-02T03:04:05+00:00'], \JSON_THROW_ON_ERROR),
            'dryRun' => false,
        ]);

        static::assertFalse($result['isError'] ?? false, json_encode($result, \JSON_THROW_ON_ERROR));
        static::assertSame(
            '2020-01-02 03:04:05',
            substr((string) $this->getContainer()->get(Connection::class)->fetchOne('SELECT created_at FROM category WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]), 0, 19),
        );
    }

    #[DataProvider('dryRunProvider')]
    public function testCreatedAtIsRejectedWhenTheVersionedRecordExists(bool $dryRun): void
    {
        $id = Uuid::randomHex();
        $created = $this->callTool('shopware-entity-upsert', [
            'entity' => 'category',
            'payload' => json_encode(['id' => $id, 'name' => 'mcp_category_exists'], \JSON_THROW_ON_ERROR),
            'dryRun' => false,
        ]);
        static::assertFalse($created['isError'] ?? false, json_encode($created, \JSON_THROW_ON_ERROR));

        $error = $this->failedUpsert('category', json_encode(['id' => $id, 'createdAt' => '2020-01-02T03:04:05+00:00'], \JSON_THROW_ON_ERROR), $dryRun);

        static::assertSame('read_only_field', $error['code']);
        static::assertSame('/createdAt', $error['pointer']);
        static::assertSame('timestamp', $error['details']['reason']);
    }

    #[DataProvider('dryRunProvider')]
    public function testCreatedAtInsideExtensionsIsRejectedWhenTheVersionedRecordExists(bool $dryRun): void
    {
        $id = Uuid::randomHex();
        $created = $this->callTool('shopware-entity-upsert', [
            'entity' => 'category',
            'payload' => json_encode(['id' => $id, 'name' => 'mcp_category_extensions'], \JSON_THROW_ON_ERROR),
            'dryRun' => false,
        ]);
        static::assertFalse($created['isError'] ?? false, json_encode($created, \JSON_THROW_ON_ERROR));

        $error = $this->failedUpsert('category', json_encode(['id' => $id, 'extensions' => ['createdAt' => '2020-01-02T03:04:05+00:00']], \JSON_THROW_ON_ERROR), $dryRun);

        static::assertSame('read_only_field', $error['code']);
        static::assertSame('/extensions/createdAt', $error['pointer']);
        static::assertSame('timestamp', $error['details']['reason']);
    }

    #[DataProvider('dryRunProvider')]
    public function testAValidPayloadWithTranslationsIsStillWritten(bool $dryRun): void
    {
        $payload = json_encode([
            'name' => 'mcp_manufacturer',
            'translations' => [Defaults::LANGUAGE_SYSTEM => ['name' => 'mcp_manufacturer', 'customFields' => ['any' => ['key' => 1]]]],
            'customFields' => ['not_validated' => true],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->callTool('shopware-entity-upsert', ['entity' => 'product_manufacturer', 'payload' => $payload, 'dryRun' => $dryRun]);

        static::assertFalse($result['isError'] ?? false, json_encode($result, \JSON_THROW_ON_ERROR));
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

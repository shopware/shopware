<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Validation;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class McpWritePayloadValidatorIntegrationTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private McpWritePayloadValidator $validator;

    protected function setUp(): void
    {
        $this->validator = static::getContainer()->get(McpWritePayloadValidator::class);
    }

    public function testACreatedAtIsAcceptedWhenTheRecordExistsOnlyLiveAndThePayloadCreatesItInADraftVersion(): void
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);
        $versionId = $this->createDraftVersion();

        $error = $this->validator->validate(
            static::getContainer()->get(ProductDefinition::class),
            [['id' => $productId, 'versionId' => $versionId, 'createdAt' => '2026-01-01T00:00:00+00:00']],
            Context::createDefaultContext(),
        );

        static::assertNull($error, 'the product exists only live, so the write creates it in the draft version and stores its createdAt');
    }

    public function testACreatedAtIsRejectedWhenTheRecordExistsInTheDraftVersionOfThePayload(): void
    {
        $productId = Uuid::randomHex();
        $versionId = $this->createDraftVersion();
        $this->createProduct($productId, Context::createDefaultContext()->createWithVersionId($versionId));

        $error = $this->validator->validate(
            static::getContainer()->get(ProductDefinition::class),
            [['id' => $productId, 'versionId' => $versionId, 'createdAt' => '2026-01-01T00:00:00+00:00']],
            Context::createDefaultContext(),
        );

        static::assertNotNull($error);
        static::assertSame(McpToolError::READ_ONLY_FIELD, $error->code);
        static::assertSame('/createdAt', $error->pointer);
        static::assertSame(['reason' => McpWritePayloadValidator::REASON_TIMESTAMP], $error->details);
    }

    private function createProduct(string $id, ?Context $context = null): void
    {
        static::getContainer()->get('product.repository')->create([[
            'id' => $id,
            'productNumber' => Uuid::randomHex(),
            'stock' => 1,
            'name' => 'MCP product',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
            'tax' => ['name' => 'MCP tax', 'taxRate' => 19.0],
        ]], $context ?? Context::createDefaultContext());
    }

    /**
     * Returns a draft version that does not contain the products of a test, by versioning an unrelated product.
     */
    private function createDraftVersion(): string
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);

        return static::getContainer()->get('product.repository')->createVersion($productId, Context::createDefaultContext());
    }
}

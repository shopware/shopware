<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\Serializer\JsonEntityEncoder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Tool\EntityReadTool;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class EntityReadToolIntegrationTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private EntityReadTool $tool;

    protected function setUp(): void
    {
        $registry = static::getContainer()->get(DefinitionInstanceRegistry::class);

        $criteriaBuilder = static::getContainer()->get(RequestCriteriaBuilder::class);
        \assert($criteriaBuilder instanceof RequestCriteriaBuilder);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        $encoder = static::getContainer()->get(JsonEntityEncoder::class);
        \assert($encoder instanceof JsonEntityEncoder);

        $criteriaValidator = static::getContainer()->get(AclCriteriaValidator::class);
        \assert($criteriaValidator instanceof AclCriteriaValidator);

        $this->tool = new EntityReadTool($registry, $criteriaBuilder, $contextProvider, $encoder, $criteriaValidator);
    }

    public function testIncludesNarrowTheInjectedTranslatedBlock(): void
    {
        $ids = new IdsCollection();
        (new ProductBuilder($ids, 'p1'))
            ->price(10)
            ->name('Shirt')
            ->description('A long description')
            ->customField('mcp_narrow_test', 'value')
            ->write(static::getContainer());

        $output = ($this->tool)('product', $ids->get('p1'), json_encode([
            'includes' => ['product' => ['id', 'productNumber', 'name']],
        ], \JSON_THROW_ON_ERROR));

        static::assertFalse($output->isError());
        static::assertSame(['name' => 'Shirt'], $output->data['translated']);
    }

    public function testWithoutIncludesTheTranslatedBlockStaysComplete(): void
    {
        $ids = new IdsCollection();
        (new ProductBuilder($ids, 'p1'))
            ->price(10)
            ->name('Shirt')
            ->description('A long description')
            ->write(static::getContainer());

        $output = ($this->tool)('product', $ids->get('p1'));

        static::assertFalse($output->isError());
        static::assertSame('Shirt', $output->data['translated']['name']);
        static::assertSame('A long description', $output->data['translated']['description']);
    }
}

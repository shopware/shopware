<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Write;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTag\CategoryTagDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Mcp\Write\McpStoredLinkFinder;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Tag\TagDefinition;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpStoredLinkFinder::class)]
class McpStoredLinkFinderTest extends TestCase
{
    private const CATEGORY = '0190a5f0e5a07b6a8f3e1d2c3b4a5968';
    private const STORED_TAG = '0190a5f0e5a07b6a8f3e1d2c3b4a5969';
    private const NEW_TAG = '0190a5f0e5a07b6a8f3e1d2c3b4a5970';
    private const TAX = '0190a5f0e5a07b6a8f3e1d2c3b4a5971';

    private StaticDefinitionInstanceRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            [CategoryTagDefinition::class, CategoryDefinition::class, TagDefinition::class, TaxDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
    }

    public function testFindsTheStoredLinksOfAMappingEntityAmongTheInsertsOfTheWrite(): void
    {
        $repository = $this->linkRepository([['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]]);
        $context = Context::createDefaultContext();
        $finder = new McpStoredLinkFinder($this->registry, $this->existence($repository), $context);

        $finder(EntityWriteEvent::create(WriteContext::createFromContext($context), [
            $this->link(self::STORED_TAG),
            $this->link(self::NEW_TAG),
            // Not a mapping entity: its insert is never looked up.
            new InsertCommand($this->registry->get(TaxDefinition::class), [], ['id' => Uuid::fromHexToBytes(self::TAX)], EntityExistence::createEmpty(), '/1'),
        ]));

        static::assertTrue($finder->isStoredLink('category_tag', ['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]));
        static::assertFalse($finder->isStoredLink('category_tag', ['categoryId' => self::CATEGORY, 'tagId' => self::NEW_TAG]));
        static::assertFalse($finder->isStoredLink('tax', self::TAX));
        static::assertCount(1, $repository->searchedCriteria, 'one lookup for all links of the entity');
    }

    public function testAnUpdateOfALinkIsNoStoredLink(): void
    {
        $repository = $this->linkRepository([['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]]);
        $context = Context::createDefaultContext();
        $finder = new McpStoredLinkFinder($this->registry, $this->existence($repository), $context);

        $finder(EntityWriteEvent::create(WriteContext::createFromContext($context), [$this->link(self::STORED_TAG, UpdateCommand::class)]));

        static::assertFalse($finder->isStoredLink('category_tag', ['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]));
        static::assertSame([], $repository->searchedCriteria);
    }

    public function testInspectsOnlyTheFirstWriteOfItsOwnContext(): void
    {
        $repository = $this->linkRepository([['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]]);
        $context = Context::createDefaultContext();
        $finder = new McpStoredLinkFinder($this->registry, $this->existence($repository), $context);

        // A write in another context, e.g. one a subscriber starts, is not the write of the tool.
        $finder(EntityWriteEvent::create(WriteContext::createFromContext(Context::createDefaultContext()), [$this->link(self::STORED_TAG)]));
        static::assertFalse($finder->isStoredLink('category_tag', ['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]));

        $finder(EntityWriteEvent::create(WriteContext::createFromContext($context), [$this->link(self::NEW_TAG)]));
        // A later write of the same call, e.g. a version commit, is ignored.
        $finder(EntityWriteEvent::create(WriteContext::createFromContext($context), [$this->link(self::STORED_TAG)]));

        static::assertFalse($finder->isStoredLink('category_tag', ['categoryId' => self::CATEGORY, 'tagId' => self::STORED_TAG]));
        static::assertCount(1, $repository->searchedCriteria);
    }

    /**
     * @param class-string<InsertCommand|UpdateCommand> $class
     */
    private function link(string $tagId, string $class = InsertCommand::class): WriteCommand
    {
        $primaryKey = [
            'category_id' => Uuid::fromHexToBytes(self::CATEGORY),
            'category_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'tag_id' => Uuid::fromHexToBytes($tagId),
        ];

        return new $class($this->registry->get(CategoryTagDefinition::class), [], $primaryKey, EntityExistence::createEmpty(), '/0');
    }

    /**
     * @param list<array<string, string>> $stored
     *
     * @return StaticEntityRepository<*>
     */
    private function linkRepository(array $stored): StaticEntityRepository
    {
        return StaticEntityRepository::of(EntityCollection::class, [
            static function (Criteria $criteria, Context $context) use ($stored): IdSearchResult {
                $data = [];
                foreach ($stored as $primaryKey) {
                    $data[implode('-', $primaryKey)] = ['primaryKey' => $primaryKey, 'data' => []];
                }

                return new IdSearchResult(\count($data), $data, $criteria, $context);
            },
        ]);
    }

    /**
     * @param StaticEntityRepository<*> $repository
     */
    private function existence(StaticEntityRepository $repository): McpRecordExistence
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        return new McpRecordExistence($registry, static::createStub(Connection::class));
    }
}

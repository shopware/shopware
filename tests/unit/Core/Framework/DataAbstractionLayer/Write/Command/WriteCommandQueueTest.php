<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Write\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTag\CategoryTagDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Tag\TagDefinition;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WriteCommandQueue::class)]
class WriteCommandQueueTest extends TestCase
{
    public function testEnsureIsAcceptsCommandsOfTheExpectedClass(): void
    {
        $definition = $this->taxDefinition();
        $queue = new WriteCommandQueue();
        $queue->add('tax', '1', $this->command(InsertCommand::class, $definition, Uuid::randomBytes(), '/0'));
        $queue->add('tax', '2', $this->command(InsertCommand::class, $definition, Uuid::randomBytes(), '/1'));

        $queue->ensureIs($definition, InsertCommand::class);

        static::assertCount(2, $queue->getCommands()['tax']);
    }

    public function testEnsureIsNamesTheFirstRecordWhoseCommandDoesNotMatch(): void
    {
        $definition = $this->taxDefinition();
        $id = Uuid::randomBytes();
        $queue = new WriteCommandQueue();
        $queue->add('tax', '1', $this->command(InsertCommand::class, $definition, Uuid::randomBytes(), '/0'));
        $queue->add('tax', '2', $this->command(UpdateCommand::class, $definition, $id, '/1'));
        $queue->add('tax', '3', $this->command(UpdateCommand::class, $definition, Uuid::randomBytes(), '/2'));

        try {
            $queue->ensureIs($definition, InsertCommand::class);
            static::fail('ensureIs() must reject the update command');
        } catch (WriteTypeIntendException $e) {
            static::assertSame('tax', $e->getEntityName());
            static::assertSame(InsertCommand::class, $e->getExpectedClass());
            static::assertSame(UpdateCommand::class, $e->getActualClass());
            static::assertSame('/1', $e->getPath());
            static::assertSame(['id' => Uuid::fromBytesToHex($id)], $e->getPrimaryKey());
        }
    }

    public function testEnsureIsNamesTheForeignKeysOfAMappingEntityAsHex(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [new CategoryTagDefinition(), new CategoryDefinition(), new TagDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
        $definition = $registry->get(CategoryTagDefinition::class);
        $categoryId = Uuid::randomBytes();
        $tagId = Uuid::randomBytes();
        $primaryKey = ['category_id' => $categoryId, 'category_version_id' => Uuid::randomBytes(), 'tag_id' => $tagId];

        $queue = new WriteCommandQueue();
        $queue->add('category_tag', '1', new InsertCommand($definition, $primaryKey, $primaryKey, EntityExistence::createEmpty(), '/0'));

        try {
            $queue->ensureIs($definition, UpdateCommand::class);
            static::fail('ensureIs() must reject the insert command');
        } catch (WriteTypeIntendException $e) {
            static::assertSame('/0', $e->getPath());
            static::assertSame(['categoryId' => Uuid::fromBytesToHex($categoryId), 'tagId' => Uuid::fromBytesToHex($tagId)], $e->getPrimaryKey());
        }
    }

    private function taxDefinition(): EntityDefinition
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [new TaxDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        return $registry->get(TaxDefinition::class);
    }

    /**
     * @param class-string<InsertCommand|UpdateCommand> $class
     */
    private function command(string $class, EntityDefinition $definition, string $id, string $path): InsertCommand|UpdateCommand
    {
        return new $class($definition, ['id' => $id], ['id' => $id], EntityExistence::createEmpty(), $path);
    }
}

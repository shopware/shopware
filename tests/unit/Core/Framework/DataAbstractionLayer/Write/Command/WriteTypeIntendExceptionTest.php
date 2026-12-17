<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Write\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Integration\Core\Framework\Api\ApiDefinition\EntityDefinition\SimpleDefinition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WriteTypeIntendException::class)]
#[CoversClass(DataAbstractionLayerException::class)]
class WriteTypeIntendExceptionTest extends TestCase
{
    public function testErrorSignalsBadRequest(): void
    {
        $exception = new WriteTypeIntendException(
            new SimpleDefinition(),
            'expected',
            'actual'
        );

        static::assertSame(400, $exception->getStatusCode());
    }

    public function testDoesHintAtCorrectApiUsage(): void
    {
        $exception = new WriteTypeIntendException(
            new SimpleDefinition(),
            UpdateCommand::class,
            InsertCommand::class
        );

        static::assertSame(
            \sprintf('Expected command for "simple" to be "%s". (Got: %s) Hint: Use POST method to create new entities.', UpdateCommand::class, InsertCommand::class),
            $exception->getMessage()
        );
    }

    public function testWithoutARecordTheExceptionHasNoPathAndNoPrimaryKey(): void
    {
        $exception = DataAbstractionLayerException::writeTypeIntendError(new SimpleDefinition(), InsertCommand::class, UpdateCommand::class);

        static::assertInstanceOf(WriteTypeIntendException::class, $exception);
        static::assertSame('simple', $exception->getEntityName());
        static::assertSame(InsertCommand::class, $exception->getExpectedClass());
        static::assertSame(UpdateCommand::class, $exception->getActualClass());
        static::assertNull($exception->getPath());
        static::assertSame([], $exception->getPrimaryKey());
        static::assertSame(
            \sprintf('Expected command for "simple" to be "%s". (Got: %s)', InsertCommand::class, UpdateCommand::class),
            $exception->getMessage()
        );
    }

    public function testNamesTheRecordInTheGettersAndTheParameters(): void
    {
        $primaryKey = ['id' => '0190a1b2c3d4e5f60718293a4b5c6d7e'];
        $exception = DataAbstractionLayerException::writeTypeIntendErrorForRecord(
            new SimpleDefinition(),
            UpdateCommand::class,
            InsertCommand::class,
            '/0/children/1',
            $primaryKey
        );

        static::assertSame(WriteTypeIntendException::WRITE_TYPE_INTEND_ERROR, $exception->getErrorCode());
        static::assertSame('simple', $exception->getEntityName());
        static::assertSame(UpdateCommand::class, $exception->getExpectedClass());
        static::assertSame(InsertCommand::class, $exception->getActualClass());
        static::assertSame('/0/children/1', $exception->getPath());
        static::assertSame($primaryKey, $exception->getPrimaryKey());
        static::assertSame(
            [
                'definition' => 'simple',
                'expectedClass' => UpdateCommand::class,
                'actualClass' => InsertCommand::class,
                'path' => '/0/children/1',
                'primaryKey' => $primaryKey,
            ],
            $exception->getParameters()
        );
    }
}

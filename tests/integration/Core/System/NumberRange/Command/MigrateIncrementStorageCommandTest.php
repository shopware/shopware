<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\NumberRange\Command;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\NumberRange\Command\MigrateIncrementStorageCommand;
use Shopware\Core\System\NumberRange\ValueGenerator\Pattern\IncrementStorage\IncrementSqlStorage;
use Shopware\Core\System\NumberRange\ValueGenerator\Pattern\IncrementStorage\IncrementStorageRegistry;
use Shopware\Core\Test\Stub\System\NumberRange\ValueGenerator\IncrementArrayStorage;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * @internal
 */
#[Package('framework')]
class MigrateIncrementStorageCommandTest extends TestCase
{
    use IntegrationTestBehaviour;

    private IncrementSqlStorage $sqlStorage;

    private IncrementArrayStorage $arrayStorage;

    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->sqlStorage = static::getContainer()->get(IncrementSqlStorage::class);
        $this->arrayStorage = new IncrementArrayStorage([]);

        $command = new MigrateIncrementStorageCommand(
            new IncrementStorageRegistry(new ServiceLocator([
                'SQL' => fn (): \Shopware\Core\System\NumberRange\ValueGenerator\Pattern\IncrementStorage\IncrementSqlStorage => $this->sqlStorage,
                'Array' => fn (): \Shopware\Core\Test\Stub\System\NumberRange\ValueGenerator\IncrementArrayStorage => $this->arrayStorage,
            ]), 'SQL')
        );

        $this->tester = new CommandTester($command);
    }

    public function testMigrateWithConfirmation(): void
    {
        $this->sqlStorage->set(Uuid::randomHex(), 10);
        static::assertNotCount(0, $this->sqlStorage->list());
        $before = $this->arrayStorage->list();
        static::assertCount(0, $before);

        $this->tester->setInputs(['yes']);
        $this->tester->execute(['from' => 'SQL', 'to' => 'Array']);

        $this->tester->assertCommandIsSuccessful();

        $after = $this->arrayStorage->list();
        static::assertNotCount(0, $after);
        static::assertSame($this->sqlStorage->list(), $this->arrayStorage->list());
    }

    public function testMigrateWithUserAbort(): void
    {
        $this->sqlStorage->set(Uuid::randomHex(), 10);
        static::assertNotCount(0, $this->sqlStorage->list());
        static::assertCount(0, $this->arrayStorage->list());

        $this->tester->setInputs(['no']);
        $this->tester->execute(['from' => 'SQL', 'to' => 'Array']);

        static::assertSame(Command::FAILURE, $this->tester->getStatusCode());

        static::assertCount(0, $this->arrayStorage->list());
    }
}

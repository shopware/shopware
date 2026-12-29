<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Doctrine\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\AbstractRuleLoader;
use Shopware\Core\Content\Flow\Dispatching\Action\FlowAction;
use Shopware\Core\Content\Flow\Dispatching\FlowExecutor;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Dispatching\Struct\ActionSequence;
use Shopware\Core\Content\Flow\Dispatching\Struct\Flow;
use Shopware\Core\Content\Flow\Rule\FlowRuleScopeBuilder;
use Shopware\Core\Content\Flow\Telemetry\FlowMetricsInstrumentor;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Flow\Action\AppFlowActionProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableExceptionDetector;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Tag\TagCollection;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Commits for real, because a surrounding test transaction would hide whether a rollback was complete.
 *
 * @internal
 */
#[Package('framework')]
class AtomicTransactionTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    /**
     * @var EntityRepository<TagCollection>
     */
    private EntityRepository $tagRepository;

    private string $existingTag;

    /**
     * @var list<string>
     */
    private array $tags = [];

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->tagRepository = static::getContainer()->get('tag.repository');
        $this->existingTag = $this->tag();
        $this->createTag($this->existingTag);
    }

    protected function tearDown(): void
    {
        foreach ($this->tags as $tag) {
            $this->connection->delete('tag', ['id' => Uuid::fromHexToBytes($tag)]);
        }
    }

    public function testDalWriteOutsideOfAnyTransactionNeedsNoSavepoint(): void
    {
        static::assertSame(0, $this->countSavepoints(fn () => $this->createTag($this->tag())));
    }

    public function testNestedDalWritesJoinTheAtomicTransaction(): void
    {
        $tags = [$this->tag(), $this->tag()];

        $savepoints = $this->countSavepoints(fn () => RetryableTransaction::atomic($this->connection, function () use ($tags): void {
            $this->createTag($tags[0]);
            RetryableTransaction::retryable($this->connection, fn () => $this->createTag($tags[1]));
        }));

        static::assertSame(0, $savepoints);
        static::assertSame($tags, $this->existing($tags));
    }

    public function testAtomicInsideAForeignTransactionCreatesOneSavepoint(): void
    {
        $tags = [$this->tag(), $this->tag()];

        $savepoints = $this->countSavepoints(fn () => $this->connection->transactional(
            fn () => RetryableTransaction::atomic($this->connection, function () use ($tags): void {
                $this->createTag($tags[0]);
                $this->createTag($tags[1]);
            })
        ));

        static::assertSame(1, $savepoints);
        static::assertSame($tags, $this->existing($tags));
    }

    public function testFailureInsideAForeignTransactionOnlyUndoesTheAtomicPart(): void
    {
        [$outer, $inner] = [$this->tag(), $this->tag()];

        $this->connection->transactional(function () use ($outer, $inner): void {
            $this->createTag($outer);
            $this->swallow(fn () => RetryableTransaction::atomic($this->connection, function () use ($inner): void {
                $this->createTag($inner);
                $this->failDalWrite();
            }));
        });

        static::assertSame([$outer], $this->existing([$outer, $inner]));
    }

    #[DataProvider('nestingProvider')]
    public function testSwallowedFailureRollsBackTheWholeAtomicTransaction(string $nesting): void
    {
        $outer = $this->tag();
        $exception = null;

        try {
            RetryableTransaction::atomic($this->connection, function () use ($outer, $nesting): void {
                $this->createTag($outer);
                $this->swallow(fn () => match ($nesting) {
                    'dal' => $this->failDalWrite(),
                    'atomic' => RetryableTransaction::atomic($this->connection, fn () => $this->failDalWrite()),
                    default => RetryableTransaction::retryable($this->connection, fn (): never => throw new \RuntimeException('failed')),
                });
            });
        } catch (DataAbstractionLayerException $exception) {
        }

        static::assertSame(DataAbstractionLayerException::ATOMIC_TRANSACTION_FAILED, $exception?->getErrorCode());
        static::assertNotNull($exception->getPrevious());
        static::assertSame([], $this->existing([$outer]));
        static::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nestingProvider(): iterable
    {
        yield 'DAL write' => ['dal'];
        yield 'nested atomic transaction' => ['atomic'];
        yield 'nested retryable transaction' => ['retryable'];
    }

    public function testFailedValidationBeforeAnyWriteDoesNotFailTheAtomicTransaction(): void
    {
        $outer = $this->tag();

        RetryableTransaction::atomic($this->connection, function () use ($outer): void {
            $this->createTag($outer);
            $this->swallow(fn () => $this->createTag($this->existingTag));
        });

        static::assertSame([$outer], $this->existing([$outer]));
    }

    public function testRecoverablePartCanFailInsideAnAtomicTransaction(): void
    {
        [$outer, $inner, $after] = [$this->tag(), $this->tag(), $this->tag()];

        RetryableTransaction::atomic($this->connection, function () use ($outer, $inner, $after): void {
            $this->createTag($outer);
            $this->swallow(fn () => RetryableTransaction::recoverable($this->connection, function () use ($inner): void {
                $this->createTag($inner);
                $this->failDalWrite();
            }));
            $this->createTag($after);
        });

        static::assertSame([$outer, $after], $this->existing([$outer, $inner, $after]));
    }

    public function testDirectTransactionInsideAnAtomicTransactionStaysRecoverable(): void
    {
        [$outer, $inner] = [$this->tag(), $this->tag()];

        RetryableTransaction::atomic($this->connection, function () use ($outer, $inner): void {
            $this->createTag($outer);
            $this->swallow(fn () => $this->connection->transactional(function () use ($inner): void {
                $this->createTag($inner);
                $this->failDalWrite();
            }));
        });

        static::assertSame([$outer], $this->existing([$outer, $inner]));
    }

    #[DataProvider('lostTransactionProvider')]
    public function testNothingIsWrittenAfterASwallowedDeadlock(string $nesting): void
    {
        $deadlock = $this->createDeadlockException();
        [$outer, $after] = [$this->tag(), $this->tag()];
        $exception = null;
        $fail = function () use ($deadlock): void {
            // Like a deadlock, this ends the transaction without DBAL noticing
            $this->connection->executeStatement('ROLLBACK');

            throw $deadlock;
        };
        $nested = fn () => RetryableTransaction::retryable($this->connection, $fail);

        try {
            RetryableTransaction::atomic($this->connection, function () use ($outer, $after, $nesting, $nested): void {
                $this->createTag($outer);
                $this->swallow(fn () => match ($nesting) {
                    'recoverable' => RetryableTransaction::recoverable($this->connection, $nested),
                    'swallowed in recoverable' => RetryableTransaction::recoverable($this->connection, fn () => $this->swallow($nested)),
                    'direct' => $this->connection->transactional($nested),
                    default => $nested(),
                });
                $this->swallow(fn () => $this->createTag($after));
            });
        } catch (DataAbstractionLayerException $exception) {
        }

        static::assertSame(DataAbstractionLayerException::ATOMIC_TRANSACTION_FAILED, $exception?->getErrorCode());
        static::assertSame($deadlock, RetryableExceptionDetector::detect($exception));
        static::assertSame([], $this->existing([$outer, $after]));
        static::assertSame(0, $this->connection->getTransactionNestingLevel());

        $this->createTag($after);
        static::assertSame([$after], $this->existing([$after]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lostTransactionProvider(): iterable
    {
        yield 'nested transaction' => ['joined'];
        yield 'recoverable part' => ['recoverable'];
        yield 'swallowed inside of a recoverable part' => ['swallowed in recoverable'];
        yield 'transaction which was opened on the connection' => ['direct'];
    }

    public function testFailedFlowDoesNotFailTheAtomicTransactionWhichTriggeredIt(): void
    {
        [$outer, $inner] = [$this->tag(), $this->tag()];
        $handle = function () use ($inner): void {
            $this->createTag($inner);
            $this->failDalWrite();
        };
        $action = new class($handle) extends FlowAction {
            public function __construct(private readonly \Closure $closure)
            {
            }

            public static function getName(): string
            {
                return 'action.failing';
            }

            public function requirements(): array
            {
                return [];
            }

            public function handleFlow(StorableFlow $flow): void
            {
                ($this->closure)();
            }
        };
        $sequence = new ActionSequence();
        $sequence->action = 'action.failing';
        $sequence->sequenceId = Uuid::randomHex();

        $executor = new FlowExecutor(
            new EventDispatcher(),
            static::createStub(AppFlowActionProvider::class),
            static::createStub(AbstractRuleLoader::class),
            static::createStub(FlowRuleScopeBuilder::class),
            $this->connection,
            new ExtensionDispatcher(new EventDispatcher()),
            new NullLogger(),
            ['action.failing' => $action],
            static::getContainer()->get(FlowMetricsInstrumentor::class),
        );

        RetryableTransaction::atomic($this->connection, function () use ($outer, $executor, $sequence): void {
            $this->createTag($outer);
            $this->swallow(fn () => $executor->execute(
                new Flow(Uuid::randomHex(), [$sequence]),
                new StorableFlow('test', Context::createDefaultContext())
            ));
        });

        // The action is not transactional, so its first write is kept as it is without an atomic transaction
        static::assertSame([$outer, $inner], $this->existing([$outer, $inner]));
    }

    public function testScopeEndsWithTheAtomicTransaction(): void
    {
        $this->swallow(fn () => RetryableTransaction::atomic($this->connection, fn (): never => throw new \RuntimeException('failed')));
        $outer = $this->tag();

        $this->connection->transactional(function () use ($outer): void {
            $this->createTag($outer);
            $this->swallow(fn () => $this->failDalWrite());
        });

        static::assertSame([$outer], $this->existing([$outer]));
    }

    private function createDeadlockException(): DeadlockException
    {
        return new DeadlockException(new DriverException('Deadlock found'), null);
    }

    private function tag(): string
    {
        return $this->tags[] = Uuid::randomHex();
    }

    /**
     * The unknown country violates a foreign key, so the write fails in the database and not in the validation before it.
     */
    private function failDalWrite(): void
    {
        $rounding = ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true];

        static::getContainer()->get('currency_country_rounding.repository')->create([[
            'currencyId' => Defaults::CURRENCY,
            'countryId' => Uuid::randomHex(),
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
        ]], Context::createDefaultContext());
    }

    private function createTag(string $id): void
    {
        $this->tagRepository->create([['id' => $id, 'name' => $id]], Context::createDefaultContext());
    }

    private function swallow(\Closure $closure): void
    {
        try {
            $closure();
        } catch (\Throwable) {
            return;
        }

        static::fail('Expected an exception');
    }

    private function countSavepoints(\Closure $closure): int
    {
        $read = fn (): int => (int) $this->connection->fetchAllKeyValue('SHOW SESSION STATUS LIKE \'Com_savepoint\'')['Com_savepoint'];
        $before = $read();
        $closure();

        return $read() - $before;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function existing(array $ids): array
    {
        return array_values(array_filter(
            $ids,
            fn (string $id): bool => (bool) $this->connection->fetchOne('SELECT 1 FROM tag WHERE id = ?', [Uuid::fromHexToBytes($id)])
        ));
    }
}

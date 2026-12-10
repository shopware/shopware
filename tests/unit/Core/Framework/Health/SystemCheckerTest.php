<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Health;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\BaseCheck;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\RecordedResult;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\SystemCheck\Message\RunSystemChecks;
use Shopware\Core\Framework\SystemCheck\SystemChecker;
use Shopware\Core\Framework\SystemCheck\SystemCheckException;
use Shopware\Core\Framework\SystemCheck\SystemCheckResultStorage;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SystemChecker::class)]
class SystemCheckerTest extends TestCase
{
    public function testRunAllChecks(): void
    {
        $firstCheck = $this->createMock(BaseCheck::class);
        $secondCheck = $this->createMock(BaseCheck::class);
        $checks = [$firstCheck, $secondCheck];

        $checker = new SystemChecker($checks, static::createStub(SystemCheckResultStorage::class), new CollectingMessageBus(), new MockClock(), disabledChecks: []);
        $context = SystemCheckExecutionContext::WEB;
        $result = new Result('test', Status::OK, 'test', true, []);

        $firstCheck->expects($this->once())->method('allowedToRunIn')->with($context)->willReturn(true);
        $firstCheck->expects($this->once())->method('category')->willReturn(Category::SYSTEM);
        $firstCheck->expects($this->once())->method('run')->willReturn($result);

        $secondCheck->expects($this->once())->method('allowedToRunIn')->with($context)->willReturn(true);
        $secondCheck->expects($this->once())->method('category')->willReturn(Category::SYSTEM);
        $secondCheck->expects($this->once())->method('run')->willReturn($result);

        $results = $checker->check($context);
        static::assertCount(2, $results);
        foreach ($results as $outputResult) {
            static::assertSame($result, $outputResult);
        }
    }

    public function testDoNotRunCheckThatIsNotAllowed(): void
    {
        $firstCheck = $this->createMock(BaseCheck::class);
        $secondCheck = $this->createMock(BaseCheck::class);
        $checks = [$firstCheck, $secondCheck];

        $checker = new SystemChecker($checks, static::createStub(SystemCheckResultStorage::class), new CollectingMessageBus(), new MockClock(), disabledChecks: []);
        $context = SystemCheckExecutionContext::WEB;
        $resultForRunningTest = new Result('test', Status::OK, 'test', true, []);
        $skippedResult = new Result('test', Status::SKIPPED, 'Check not allowed to run in this execution context: WEB', null, []);
        $firstCheck->expects($this->once())->method('allowedToRunIn')->with($context)->willReturn(false);
        $firstCheck->method('name')->willReturn('test');
        $firstCheck->expects($this->never())->method('run');
        $firstCheck->expects($this->never())->method('category');

        $secondCheck->expects($this->once())->method('allowedToRunIn')->with($context)->willReturn(true);
        $secondCheck->expects($this->once())->method('category')->willReturn(Category::SYSTEM);
        $secondCheck->expects($this->once())->method('run')->willReturn($resultForRunningTest);

        $results = $checker->check($context);
        static::assertCount(2, $results);
        static::assertEquals($resultForRunningTest, $results[0]);
        static::assertEquals($skippedResult, $results[1]);
    }

    public function testSkipTestsIfAnyCorePriorityCheckFails(): void
    {
        $highPriorityCheck = $this->createMock(BaseCheck::class);
        $lowPriorityCheck = $this->createMock(BaseCheck::class);

        $checker = new SystemChecker([$highPriorityCheck, $lowPriorityCheck], static::createStub(SystemCheckResultStorage::class), new CollectingMessageBus(), new MockClock(), disabledChecks: []);
        $context = SystemCheckExecutionContext::WEB;
        $result = new Result('test', Status::ERROR, 'test', false, []);
        $skippedResult = new Result('test', Status::SKIPPED, 'Check is not run due to previous failed checks.', null, []);

        $highPriorityCheck->expects($this->once())->method('allowedToRunIn')->with($context)->willReturn(true);
        $highPriorityCheck->expects($this->once())->method('category')->willReturn(Category::SYSTEM);
        $highPriorityCheck->expects($this->once())->method('run')->willReturn($result);

        $lowPriorityCheck->expects($this->once())->method('allowedToRunIn')->with($context)->willReturn(true);
        $lowPriorityCheck->expects($this->once())->method('category')->willReturn(Category::AUXILIARY);
        $lowPriorityCheck->method('name')->willReturn('test');
        $lowPriorityCheck->expects($this->never())->method('run');

        $results = $checker->check($context);
        static::assertCount(2, $results);
        static::assertSame($result, $results[0]);
        static::assertEquals($skippedResult, $results[1]);
    }

    public function testRunsChecksAllowedInAnyOfTheGivenContexts(): void
    {
        $cliCheck = $this->check('cli', SystemCheckExecutionContext::CLI);
        $preRolloutCheck = $this->check('preRollout', SystemCheckExecutionContext::PRE_ROLLOUT);
        $webCheck = $this->check('web', SystemCheckExecutionContext::WEB);

        $checker = new SystemChecker([$cliCheck, $preRolloutCheck, $webCheck], static::createStub(SystemCheckResultStorage::class), new CollectingMessageBus(), new MockClock(), disabledChecks: []);
        $results = $checker->check([SystemCheckExecutionContext::CLI, SystemCheckExecutionContext::PRE_ROLLOUT]);

        static::assertEquals([
            new Result('cli', Status::OK, 'fine', true),
            new Result('preRollout', Status::OK, 'fine', true),
            new Result('web', Status::SKIPPED, 'Check not allowed to run in this execution context: CLI, PRE_ROLLOUT'),
        ], $results);
    }

    public function testRunsOnlyTheNamedCheck(): void
    {
        $checker = new SystemChecker(
            [$this->check('first', SystemCheckExecutionContext::CLI), $this->check('second', SystemCheckExecutionContext::CLI)],
            static::createStub(SystemCheckResultStorage::class),
            new CollectingMessageBus(),
            new MockClock(),
            disabledChecks: [],
        );

        static::assertEquals([new Result('second', Status::OK, 'fine', true)], $checker->check(SystemCheckExecutionContext::CLI, ['second']));
    }

    public function testQueuesTheNamedChecks(): void
    {
        $messageBus = new CollectingMessageBus();
        $checker = new SystemChecker(
            [$this->check('AppUrlVerification', SystemCheckExecutionContext::CLI), $this->check('ShopId', SystemCheckExecutionContext::WEB)],
            static::createStub(SystemCheckResultStorage::class),
            $messageBus,
            new MockClock(),
            disabledChecks: [],
        );

        $checker->queueCheck(['AppUrlVerification', 'ShopId']);

        static::assertCount(1, $messageBus->getMessages());
        static::assertEquals(new RunSystemChecks(['AppUrlVerification', 'ShopId']), $messageBus->getMessages()[0]->getMessage());
    }

    public function testQueuesAllChecksWithoutNames(): void
    {
        $messageBus = new CollectingMessageBus();
        $checker = new SystemChecker([$this->check('ShopId', SystemCheckExecutionContext::WEB)], static::createStub(SystemCheckResultStorage::class), $messageBus, new MockClock(), disabledChecks: []);

        $checker->queueCheck();

        static::assertEquals(new RunSystemChecks(null), $messageBus->getMessages()[0]->getMessage());
    }

    public function testRejectsQueueingAnUnknownCheck(): void
    {
        $messageBus = new CollectingMessageBus();
        $checker = new SystemChecker([], static::createStub(SystemCheckResultStorage::class), $messageBus, new MockClock(), disabledChecks: []);

        $this->expectExceptionObject(SystemCheckException::unknownCheck('Unknown'));

        try {
            $checker->queueCheck(['Unknown']);
        } finally {
            static::assertSame([], $messageBus->getMessages());
        }
    }

    public function testDoesNotStoreChecksNotAllowedInTheContext(): void
    {
        $ran = new Result('ran', Status::OK, 'fine', true);
        $notAllowed = static::createStub(BaseCheck::class);
        $notAllowed->method('allowedToRunIn')->willReturn(false);
        $notAllowed->method('name')->willReturn('notAllowed');

        $allowed = static::createStub(BaseCheck::class);
        $allowed->method('allowedToRunIn')->willReturn(true);
        $allowed->method('category')->willReturn(Category::EXTERNAL);
        $allowed->method('run')->willReturn($ran);

        $storage = $this->createMock(SystemCheckResultStorage::class);
        $storage->expects($this->once())->method('save')->with([$ran]);

        (new SystemChecker([$notAllowed, $allowed], $storage, new CollectingMessageBus(), new MockClock(), disabledChecks: []))->check(SystemCheckExecutionContext::CLI);
    }

    public function testStoresChecksSkippedAfterAFailedSystemCheck(): void
    {
        $failed = new Result('database', Status::FAILURE, 'down', false);
        $systemCheck = static::createStub(BaseCheck::class);
        $systemCheck->method('allowedToRunIn')->willReturn(true);
        $systemCheck->method('category')->willReturn(Category::SYSTEM);
        $systemCheck->method('run')->willReturn($failed);

        $featureCheck = $this->createMock(BaseCheck::class);
        $featureCheck->method('allowedToRunIn')->willReturn(true);
        $featureCheck->method('category')->willReturn(Category::FEATURE);
        $featureCheck->method('name')->willReturn('feature');
        $featureCheck->expects($this->never())->method('run');

        $storage = $this->createMock(SystemCheckResultStorage::class);
        $storage->expects($this->once())->method('save')->with([$failed, new Result('feature', Status::SKIPPED, 'Check is not run due to previous failed checks.')]);

        (new SystemChecker([$systemCheck, $featureCheck], $storage, new CollectingMessageBus(), new MockClock(), disabledChecks: []))->check(SystemCheckExecutionContext::CLI);
    }

    public function testLatestResultsRunTheWebChecksAndReadTheOthersFromStorage(): void
    {
        $storedShopId = new RecordedResult(new Result('ShopId', Status::ERROR, 'changed', false), new \DateTimeImmutable('2026-11-24 10:00:00', new \DateTimeZone('UTC')));
        $storedReadiness = new RecordedResult(new Result('Readiness', Status::OK, 'fine', true), new \DateTimeImmutable('2026-11-24 10:00:00', new \DateTimeZone('UTC')));
        $storage = static::createStub(SystemCheckResultStorage::class);
        $storage->method('all')->willReturn(['ShopId' => $storedShopId, 'Readiness' => $storedReadiness]);
        $clock = new MockClock('2026-12-07 12:00:00');

        $checker = new SystemChecker(
            [$this->check('ShopId', SystemCheckExecutionContext::WEB), $this->check('Readiness', SystemCheckExecutionContext::PRE_ROLLOUT)],
            $storage,
            new CollectingMessageBus(),
            $clock,
            disabledChecks: [],
        );

        static::assertEquals(
            [new RecordedResult(new Result('ShopId', Status::OK, 'fine', true), $clock->now()), $storedReadiness],
            $checker->latestResults(),
        );
    }

    public function testLatestResultsOfTheNamedChecksOnly(): void
    {
        $stored = new RecordedResult(new Result('Readiness', Status::OK, 'fine', true), new \DateTimeImmutable('2026-11-24 10:00:00', new \DateTimeZone('UTC')));
        $storage = static::createStub(SystemCheckResultStorage::class);
        $storage->method('all')->willReturn(['Readiness' => $stored]);

        $webCheck = $this->createMock(BaseCheck::class);
        $webCheck->method('name')->willReturn('ShopId');
        $webCheck->expects($this->never())->method('run');

        $checker = new SystemChecker(
            [$webCheck, $this->check('Readiness', SystemCheckExecutionContext::PRE_ROLLOUT)],
            $storage,
            new CollectingMessageBus(),
            new MockClock(),
            disabledChecks: [],
        );

        static::assertSame([$stored], $checker->latestResults(['Readiness']));
    }

    public function testListsTheChecks(): void
    {
        $check = $this->check('ShopId', SystemCheckExecutionContext::WEB);

        $checker = new SystemChecker(new \ArrayIterator([$check]), static::createStub(SystemCheckResultStorage::class), new CollectingMessageBus(), new MockClock(), disabledChecks: []);

        static::assertSame([$check], $checker->checks());
    }

    public function testListsTheNamedChecksOnly(): void
    {
        $shopId = $this->check('ShopId', SystemCheckExecutionContext::WEB);

        $checker = new SystemChecker(
            [$shopId, $this->check('Readiness', SystemCheckExecutionContext::PRE_ROLLOUT)],
            static::createStub(SystemCheckResultStorage::class),
            new CollectingMessageBus(),
            new MockClock(),
            disabledChecks: [],
        );

        static::assertSame([$shopId], $checker->checks(['ShopId']));
    }

    public function testDoesNotRunADisabledCheck(): void
    {
        $disabled = $this->createMock(BaseCheck::class);
        $disabled->method('name')->willReturn('ShopId');
        $disabled->expects($this->never())->method('run');

        $checker = new SystemChecker(
            [$disabled, $this->check('Readiness', SystemCheckExecutionContext::CLI)],
            static::createStub(SystemCheckResultStorage::class),
            new CollectingMessageBus(),
            new MockClock(),
            disabledChecks: ['ShopId'],
        );

        static::assertEquals([new Result('Readiness', Status::OK, 'fine', true)], $checker->check(SystemCheckExecutionContext::CLI));
    }

    public function testDoesNotListADisabledCheck(): void
    {
        $readiness = $this->check('Readiness', SystemCheckExecutionContext::CLI);

        $checker = new SystemChecker(
            [$this->check('ShopId', SystemCheckExecutionContext::WEB), $readiness],
            static::createStub(SystemCheckResultStorage::class),
            new CollectingMessageBus(),
            new MockClock(),
            disabledChecks: ['ShopId'],
        );

        static::assertSame([$readiness], $checker->checks());
    }

    public function testLatestResultsLeaveOutADisabledCheckThatRanBefore(): void
    {
        $storedShopId = new RecordedResult(new Result('ShopId', Status::ERROR, 'changed', false), new \DateTimeImmutable('2026-11-24 10:00:00', new \DateTimeZone('UTC')));
        $storedReadiness = new RecordedResult(new Result('Readiness', Status::OK, 'fine', true), new \DateTimeImmutable('2026-11-24 10:00:00', new \DateTimeZone('UTC')));
        $storage = static::createStub(SystemCheckResultStorage::class);
        $storage->method('all')->willReturn(['ShopId' => $storedShopId, 'Readiness' => $storedReadiness]);

        $checker = new SystemChecker(
            [$this->check('ShopId', SystemCheckExecutionContext::WEB), $this->check('Readiness', SystemCheckExecutionContext::PRE_ROLLOUT)],
            $storage,
            new CollectingMessageBus(),
            new MockClock(),
            disabledChecks: ['ShopId'],
        );

        static::assertSame([$storedReadiness], $checker->latestResults());
    }

    public function testRejectsQueueingADisabledCheck(): void
    {
        $messageBus = new CollectingMessageBus();
        $checker = new SystemChecker(
            [$this->check('ShopId', SystemCheckExecutionContext::WEB)],
            static::createStub(SystemCheckResultStorage::class),
            $messageBus,
            new MockClock(),
            disabledChecks: ['ShopId'],
        );

        $this->expectExceptionObject(SystemCheckException::unknownCheck('ShopId'));

        try {
            $checker->queueCheck(['ShopId']);
        } finally {
            static::assertSame([], $messageBus->getMessages());
        }
    }

    private function check(string $name, SystemCheckExecutionContext $allowedContext): BaseCheck
    {
        $check = static::createStub(BaseCheck::class);
        $check->method('name')->willReturn($name);
        $check->method('category')->willReturn(Category::FEATURE);
        $check->method('allowedToRunIn')->willReturnCallback(static fn (SystemCheckExecutionContext $context): bool => $context === $allowedContext);
        $check->method('run')->willReturn(new Result($name, Status::OK, 'fine', true));

        return $check;
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\SystemCheck\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\Api\SystemCheckController;
use Shopware\Core\Framework\SystemCheck\BaseCheck;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\StoredResult;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\SystemCheck\SystemChecker;
use Shopware\Core\Framework\SystemCheck\SystemCheckResultStorage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SystemCheckController::class)]
class SystemCheckControllerTest extends TestCase
{
    private SystemChecker&MockObject $systemChecker;

    private SystemCheckController $controller;

    protected function setUp(): void
    {
        $tenOClock = new \DateTimeImmutable('2026-11-24 10:00:00', new \DateTimeZone('UTC'));

        $storage = static::createStub(SystemCheckResultStorage::class);
        $storage->method('all')->willReturn([
            'AppUrlVerification' => new StoredResult(new Result('AppUrlVerification', Status::OK, 'APP_URL points to this shop', true), $tenOClock),
            'SalesChannelsReadiness' => new StoredResult(new Result('SalesChannelsReadiness', Status::OK, 'All pages load', true), $tenOClock),
            'ShopId' => new StoredResult(new Result('ShopId', Status::ERROR, 'Shop identity changed', false), $tenOClock),
        ]);

        $this->systemChecker = $this->createMock(SystemChecker::class);
        $this->controller = new SystemCheckController(
            [
                $this->check('AppUrlVerification', ttl: 3600, tags: ['apps']),
                $this->check('SalesChannelsReadiness', ttl: 86400),
                $this->check('ShopId', ttl: 3600, web: true),
                $this->check('LocalesReadiness', ttl: 3600),
            ],
            $storage,
            $this->systemChecker,
            new MockClock('2026-11-24 12:00:00', 'UTC'),
        );
    }

    public function testRunsTheWebChecksAndShowsTheLastResultOfTheOthers(): void
    {
        $this->systemChecker->expects($this->once())
            ->method('check')
            ->with(SystemCheckExecutionContext::WEB)
            ->willReturn([new Result('ShopId', Status::OK, 'Shop identity unchanged', true)]);

        $checks = array_column(json_decode((string) $this->controller->list()->getContent(), true)['checks'], 'result', 'name');

        static::assertSame(
            ['status' => 'OK', 'healthy' => true, 'message' => 'Shop identity unchanged', 'extra' => [], 'checkedAt' => '2026-11-24T12:00:00+00:00', 'stale' => false],
            $checks['ShopId'],
        );
        static::assertSame('2026-11-24T10:00:00+00:00', $checks['AppUrlVerification']['checkedAt']);
        static::assertNull($checks['LocalesReadiness']);
    }

    public function testFlagsResultsOlderThanTheirCheckAllowsAsStale(): void
    {
        $this->systemChecker->expects($this->once())->method('check')->willReturn([]);

        $checks = array_column(json_decode((string) $this->controller->list()->getContent(), true)['checks'], 'result', 'name');

        static::assertTrue($checks['AppUrlVerification']['stale']);
        static::assertFalse($checks['SalesChannelsReadiness']['stale']);
    }

    public function testListsTheTagsOfEachCheck(): void
    {
        $this->systemChecker->expects($this->once())->method('check')->willReturn([]);

        $tags = array_column(json_decode((string) $this->controller->list()->getContent(), true)['checks'], 'tags', 'name');

        static::assertSame(['apps'], $tags['AppUrlVerification']);
        static::assertSame([], $tags['LocalesReadiness']);
    }

    public function testQueuesAllChecksAndAnswersWithTheFastOnesThatJustRan(): void
    {
        $this->systemChecker->expects($this->once())->method('queueCheck')->with(null);
        $this->systemChecker->method('check')->willReturn([new Result('ShopId', Status::OK, 'Shop identity unchanged', true)]);

        $response = $this->controller->run(new Request());
        $checks = array_column(json_decode((string) $response->getContent(), true)['checks'], 'result', 'name');

        static::assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        static::assertSame('2026-11-24T12:00:00+00:00', $checks['ShopId']['checkedAt']);
        static::assertSame('2026-11-24T10:00:00+00:00', $checks['AppUrlVerification']['checkedAt']);
    }

    public function testQueuesOneCheck(): void
    {
        $this->systemChecker->expects($this->once())->method('queueCheck')->with('LocalesReadiness');

        $this->controller->run(new Request(['check' => 'LocalesReadiness']));
    }

    /**
     * @param list<string> $tags
     */
    private function check(string $name, int $ttl, bool $web = false, array $tags = []): BaseCheck
    {
        $check = static::createStub(BaseCheck::class);
        $check->method('name')->willReturn($name);
        $check->method('category')->willReturn(Category::EXTERNAL);
        $check->method('ttl')->willReturn($ttl);
        $check->method('tags')->willReturn($tags);
        $check->method('allowedToRunIn')->willReturnCallback(static fn (SystemCheckExecutionContext $context) => $web && $context === SystemCheckExecutionContext::WEB);

        return $check;
    }
}

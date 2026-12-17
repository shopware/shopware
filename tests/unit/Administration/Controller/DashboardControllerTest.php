<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Administration\Controller\DashboardController;
use Shopware\Administration\Dashboard\News\DashboardNewsFeedClient;
use Shopware\Administration\Dashboard\News\DashboardNewsItemFilter;
use Shopware\Administration\Dashboard\News\DashboardNewsService;
use Shopware\Administration\Dashboard\OrderAmountService;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Authentication\LocaleProvider;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DashboardController::class)]
class DashboardControllerTest extends TestCase
{
    #[DataProvider('requestProvider')]
    public function testRequest(Request $request, string $since, bool $paid, string $timezone): void
    {
        $service = $this->createMock(OrderAmountService::class);

        $context = Context::createDefaultContext();

        $service->expects($this->once())
            ->method('load')
            ->with($context, $since, $paid, $timezone)
            ->willReturn([
                [
                    'date' => '2021-01-01',
                    'count' => 100,
                    'amount' => 1300.3,
                ],
                [
                    'date' => '2021-01-02',
                    'count' => 200,
                    'amount' => 2600.1,
                ],
            ]);

        $controller = new DashboardController($service, static::createStub(DashboardNewsService::class), static::createStub(LocaleProvider::class));
        $response = $controller->orderAmount($since, $request, $context);
        static::assertSame('{"statistic":[{"date":"2021-01-01","count":100,"amount":1300.3},{"date":"2021-01-02","count":200,"amount":2600.1}]}', $response->getContent());
    }

    public function testNewsReturnsTheItemsInTheLocaleOfTheUser(): void
    {
        $context = new Context(new AdminApiSource('user-id'));
        $items = [['id' => 'a', 'type' => 'row', 'startDate' => '2026-12-01T00:00:00Z', 'title' => 'Hallo', 'text' => 'Welt', 'action' => ['url' => 'https://www.shopware.com/']]];

        $localeProvider = static::createStub(LocaleProvider::class);
        $localeProvider->method('getLocaleFromContext')->willReturn('de-DE');

        $newsService = $this->createMock(DashboardNewsService::class);
        $newsService->expects($this->once())->method('getItems')->with('de-DE')->willReturn($items);

        $controller = new DashboardController(static::createStub(OrderAmountService::class), $newsService, $localeProvider);

        static::assertSame(json_encode(['items' => $items]), $controller->news($context)->getContent());
    }

    public function testNewsWithTheFlagOffReturnsNoItemsAndSendsNoRequest(): void
    {
        $requests = 0;
        $httpClient = new MockHttpClient(function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{"version":1,"items":[]}');
        });
        $feedClient = new DashboardNewsFeedClient($httpClient, new ArrayAdapter(), new NullLogger(), 'https://feed.example.com/news.json');
        $filter = new DashboardNewsItemFilter('6.7.18.0', [], new StaticEntityRepository([new AppCollection()]), new HtmlSanitizer());
        $newsService = new DashboardNewsService(true, $feedClient, $filter, new MockClock('2026-12-15T12:00:00+00:00'));

        $localeProvider = static::createStub(LocaleProvider::class);
        $localeProvider->method('getLocaleFromContext')->willReturn('en-GB');

        $controller = new DashboardController(static::createStub(OrderAmountService::class), $newsService, $localeProvider);

        $response = Feature::withFeatureDisabled('DASHBOARD_NEWS', fn (): Response => $controller->news(new Context(new AdminApiSource('user-id'))));

        static::assertSame('{"items":[]}', $response->getContent());
        static::assertSame(0, $requests);
    }

    public function testNewsRejectsAnIntegration(): void
    {
        $newsService = $this->createMock(DashboardNewsService::class);
        $newsService->expects($this->never())->method('getItems');
        $controller = new DashboardController(static::createStub(OrderAmountService::class), $newsService, static::createStub(LocaleProvider::class));

        try {
            $controller->news(new Context(new AdminApiSource(null, 'integration-id')));
            static::fail('Expected the integration to be rejected');
        } catch (ApiException $e) {
            static::assertSame(Response::HTTP_FORBIDDEN, $e->getStatusCode());
            static::assertSame(ApiException::API_EXPECTED_USER, $e->getErrorCode());
        }
    }

    public function testNewsRejectsASourceThatIsNoAdminSource(): void
    {
        $controller = new DashboardController(static::createStub(OrderAmountService::class), static::createStub(DashboardNewsService::class), static::createStub(LocaleProvider::class));

        $this->expectException(ApiException::class);

        $controller->news(new Context(new SystemSource()));
    }

    public static function requestProvider(): \Generator
    {
        yield 'Since today, paid fallback, timezone fallback' => [
            'request' => new Request(),
            'since' => 'today',
            'paid' => true,
            'timezone' => 'UTC',
        ];

        yield 'Since today, paid true, timezone fallback' => [
            'request' => new Request(['paid' => 'true']),
            'since' => 'today',
            'paid' => true,
            'timezone' => 'UTC',
        ];

        yield 'Since today, paid false, timezone fallback' => [
            'request' => new Request(['paid' => 'false']),
            'since' => 'today',
            'paid' => false,
            'timezone' => 'UTC',
        ];

        yield 'Since today, paid fallback, timezone Europe/Berlin' => [
            'request' => new Request(['timezone' => 'Europe/Berlin']),
            'since' => 'today',
            'paid' => true,
            'timezone' => 'Europe/Berlin',
        ];

        yield 'Since today, paid true, timezone Europe/Berlin' => [
            'request' => new Request(['paid' => 'true', 'timezone' => 'Europe/Berlin']),
            'since' => 'today',
            'paid' => true,
            'timezone' => 'Europe/Berlin',
        ];

        yield 'Since today, paid false, timezone Europe/Berlin' => [
            'request' => new Request(['paid' => 'false', 'timezone' => 'Europe/Berlin']),
            'since' => 'today',
            'paid' => false,
            'timezone' => 'Europe/Berlin',
        ];

        yield 'Only query parameter considered' => [
            'request' => new Request([], ['paid' => 'false', 'timezone' => 'Europe/Berlin']),
            'since' => 'today',
            'paid' => true,
            'timezone' => 'UTC',
        ];
    }
}

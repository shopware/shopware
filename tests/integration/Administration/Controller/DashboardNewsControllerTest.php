<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Administration\Controller;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class DashboardNewsControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const URL = '/api/_admin/dashboard/news';

    protected function setUp(): void
    {
        static::getContainer()->get('cache.object')->clear();

        $feed = (string) json_encode(['version' => 1, 'items' => [[
            'id' => 'store-tips',
            'type' => 'row',
            'startDate' => '2020-01-01T00:00:00Z',
            'action' => ['route' => 'sw.extension.store.landing-page'],
            'audiences' => [['shopwareVersion' => '>=6.7', 'excludedExtensions' => ['SwagNotInstalled']]],
            'translations' => ['en-GB' => ['title' => 'Find extensions in the Store', 'text' => 'Add new features to your shop.']],
        ]]]);

        /** @var MockHttpClient $httpClient */
        $httpClient = static::getContainer()->get('shopware.dashboard_news.http_client');
        $httpClient->setResponseFactory(static fn (): MockResponse => new MockResponse($feed));
    }

    protected function tearDown(): void
    {
        $this->resetBrowser();
    }

    public function testAdminUserGetsTheItems(): void
    {
        Feature::withFeatureEnabled('DASHBOARD_NEWS', function (): void {
            $this->getBrowser()->request('GET', self::URL);
            $response = $this->getBrowser()->getResponse();

            static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
            static::assertSame([
                'items' => [[
                    'id' => 'store-tips',
                    'type' => 'row',
                    'startDate' => '2020-01-01T00:00:00Z',
                    'action' => ['route' => 'sw.extension.store.landing-page'],
                    'title' => 'Find extensions in the Store',
                    'text' => 'Add new features to your shop.',
                ]],
            ], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
        });
    }

    public function testFlagOffGivesAnEmptyList(): void
    {
        Feature::withFeatureDisabled('DASHBOARD_NEWS', function (): void {
            $this->getBrowser()->request('GET', self::URL);
            $response = $this->getBrowser()->getResponse();

            static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
            static::assertSame('{"items":[]}', $response->getContent());
        });
    }

    public function testIntegrationTokenIsRejected(): void
    {
        $browser = $this->getBrowserAuthenticatedWithIntegration((new IdsCollection())->create('integration'));

        Feature::withFeatureEnabled('DASHBOARD_NEWS', function () use ($browser): void {
            $browser->request('GET', self::URL);
            $response = $browser->getResponse();

            static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
            static::assertSame(ApiException::API_EXPECTED_USER, json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0]['code']);
        });
    }
}

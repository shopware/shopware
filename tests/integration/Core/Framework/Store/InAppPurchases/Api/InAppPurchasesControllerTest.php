<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Store\InAppPurchases\Api;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Test\AppSystemTestBehaviour;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class InAppPurchasesControllerTest extends TestCase
{
    use AdminApiTestBehaviour;
    use AppSystemTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testAppReadsItsActiveInAppPurchasesWithItsIntegration(): void
    {
        $browser = $this->getBrowserAuthenticatedAsApp();

        $browser->request('GET', '/api/store/active-in-app-purchases');

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(
            ['inAppPurchases' => [], 'encodedInAppPurchases' => []],
            json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    public function testAppChecksAnInAppPurchaseWithItsIntegration(): void
    {
        $browser = $this->getBrowserAuthenticatedAsApp();

        $browser->jsonRequest('POST', '/api/store/check-in-app-purchase-active', ['identifier' => 'purchase1']);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(
            ['isActive' => false],
            json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    private function getBrowserAuthenticatedAsApp(): TestBrowser
    {
        $this->loadAppsFromDir(__DIR__ . '/../../_fixtures/TestApp');

        /** @var EntityRepository<AppCollection> $appRepository */
        $appRepository = static::getContainer()->get('app.repository');
        $app = $appRepository->search(
            (new Criteria())->addFilter(new EqualsFilter('name', 'TestApp')),
            Context::createDefaultContext()
        )->getEntities()->first();
        static::assertNotNull($app);

        return $this->getBrowserAuthenticatedWithIntegration($app->getIntegrationId());
    }
}

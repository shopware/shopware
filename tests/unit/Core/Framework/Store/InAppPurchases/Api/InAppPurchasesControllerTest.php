<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Store\InAppPurchases\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\ShopApiSource;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\InAppPurchase\Api\InAppPurchasesController;
use Shopware\Core\Framework\Store\StoreException;
use Shopware\Core\Framework\Test\Store\StaticInAppPurchaseFactory;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(InAppPurchasesController::class)]
class InAppPurchasesControllerTest extends TestCase
{
    private const INTEGRATION_ID = '0198d6b1e43c7a2f8c5d9e6f1a2b3c4d';

    private const APP_ID = '0198d6b1e43c7a2f8c5d9e6f1a2b3c4e';

    private Context $context;

    /**
     * @var list<Criteria>
     */
    private array $searchedCriteria = [];

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext(new AdminApiSource('test-user', self::INTEGRATION_ID));
    }

    public function testAppIsLookedUpByIntegrationId(): void
    {
        $request = new RequestDataBag();
        $request->set('identifier', 'purchase1');

        $controller = $this->createController();
        $controller->activeExtensionInAppPurchases($this->context);
        $controller->checkExtensionInAppPurchaseIsActive($request, $this->context);

        static::assertCount(3, $this->searchedCriteria);
        foreach ($this->searchedCriteria as $criteria) {
            static::assertSame([], $criteria->getIds());
            static::assertEquals([new EqualsFilter('integrationId', self::INTEGRATION_ID)], $criteria->getFilters());
        }
    }

    public function testIntegrationWithoutAppThrowsExtensionNotFound(): void
    {
        $this->expectExceptionObject(StoreException::extensionNotFoundFromId(self::INTEGRATION_ID));

        /** @var StaticEntityRepository<AppCollection> $repository */
        $repository = new StaticEntityRepository([new AppCollection()]);
        $controller = new InAppPurchasesController(StaticInAppPurchaseFactory::createWithFeatures(), $repository);

        $controller->activeExtensionInAppPurchases($this->context);
    }

    public function testActiveInAppPurchasesWithIncorrectContext(): void
    {
        static::expectException(StoreException::class);
        static::expectExceptionMessage('Expected context source to be "Shopware\Core\Framework\Api\Context\AdminApiSource" but got "Shopware\Core\Framework\Api\Context\ShopApiSource".');

        $this->createController()->activeExtensionInAppPurchases(
            Context::createDefaultContext(new ShopApiSource('test-channel'))
        );
    }

    public function testActiveInAppPurchasesWithNoIntegrationId(): void
    {
        static::expectException(StoreException::class);
        static::expectExceptionMessage('No integration available in context source "Shopware\Core\Framework\Api\Context\AdminApiSource"');

        $this->createController()->activeExtensionInAppPurchases(
            $this->context = Context::createDefaultContext(new AdminApiSource('test-user'))
        );
    }

    public function testActiveInAppPurchasesWithNoPurchasesShouldReturnEmptyArray(): void
    {
        $response = $this->createController()->activeExtensionInAppPurchases($this->context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);
        static::assertSame(
            [
                'inAppPurchases' => [],
                'encodedInAppPurchases' => [],
            ],
            json_decode($content, true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    public function testActiveInAppPurchasesWithPurchasesShouldReturnArrayWithApps(): void
    {
        $controller = $this->createController(['test-extension' => ['purchase1', 'purchase2']]);

        $response = $controller->activeExtensionInAppPurchases($this->context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);
        static::assertSame(
            [
                'inAppPurchases' => ['purchase1', 'purchase2'],
                'encodedInAppPurchases' => 'e7a7224d2f86ddc19057b9851032ceb0',
            ],
            json_decode($content, true, 512, \JSON_THROW_ON_ERROR)
        );

        $controller = $this->createController(['test-extension' => ['purchase1'], 'anotherExtension' => ['purchase2']]);

        $response = $controller->activeExtensionInAppPurchases($this->context);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);
        static::assertSame(
            [
                'inAppPurchases' => ['purchase1'],
                'encodedInAppPurchases' => '63589da1885d77a78fec9363d16d72da',
            ],
            json_decode($content, true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    public function testCheckInAppPurchaseActiveWithoutRequiredParameterThrowsError(): void
    {
        static::expectException(StoreException::class);
        static::expectExceptionMessage('Parameter "identifier" is missing.');

        $request = new RequestDataBag();

        $this->createController()->checkExtensionInAppPurchaseIsActive($request, $this->context);
    }

    public function testCheckInAppPurchaseActiveWithNonPurchasedAppReturnsFalse(): void
    {
        $request = new RequestDataBag();
        $request->set('identifier', 'nonPurchasedApp');

        $response = $this->createController()->checkExtensionInAppPurchaseIsActive($request, $this->context);
        static::assertIsString($response->getContent());
        static::assertSame(
            ['isActive' => false],
            json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    public function testCheckInAppPurchaseActiveWithPurchasedAppReturnsTrue(): void
    {
        $request = new RequestDataBag();
        $request->set('identifier', 'purchase1');

        $controller = $this->createController(['test-extension' => ['purchase1', 'purchase2']]);

        $response = $controller->checkExtensionInAppPurchaseIsActive($request, $this->context);
        static::assertIsString($response->getContent());
        static::assertSame(
            ['isActive' => true],
            json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR)
        );

        $request->set('identifier', 'purchase2');
        $response = $controller->checkExtensionInAppPurchaseIsActive($request, $this->context);
        static::assertIsString($response->getContent());
        static::assertSame(
            ['isActive' => true],
            json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param array<string, array<int, string>> $purchases
     */
    private function createController(array $purchases = []): InAppPurchasesController
    {
        $app = new AppEntity();
        $app->setId(self::APP_ID);
        $app->setName('test-extension');
        $findApp = function (Criteria $criteria) use ($app): AppCollection {
            $this->searchedCriteria[] = $criteria;

            return new AppCollection([$app]);
        };

        /** @var StaticEntityRepository<AppCollection> $repository */
        $repository = new StaticEntityRepository([$findApp, $findApp, $findApp]);

        return new InAppPurchasesController(
            StaticInAppPurchaseFactory::createWithFeatures($purchases),
            $repository,
        );
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('framework')]
class QueryReadRoutesTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    #[DataProvider('storeReadRoutes')]
    public function testQueryResolvesToTheIntendedReadRoute(string $path, string $routeName): void
    {
        $path = preg_replace('/\{[^}]+\}/', Defaults::LANGUAGE_SYSTEM, $path);
        static::assertNotNull($path);
        $router = static::getContainer()->get(RouterInterface::class);

        $match = $router->matchRequest(Request::create('/store-api' . $path, 'QUERY'));

        static::assertSame($routeName, $match['_route']);
    }

    #[DataProvider('unsafeRoutes')]
    public function testQueryDoesNotEnableActionsOrMixedReadWriteRoutes(string $path): void
    {
        $router = static::getContainer()->get(RouterInterface::class);

        $this->expectException(MethodNotAllowedException::class);
        $router->matchRequest(Request::create($path, 'QUERY'));
    }

    #[DataProvider('customEntityReadRoutes')]
    public function testCustomEntityQueryResolvesToTheIntendedReadRoute(string $path, string $routeName): void
    {
        $router = static::getContainer()->get(RouterInterface::class);

        $match = $router->matchRequest(Request::create($path, 'QUERY'));

        static::assertSame($routeName, $match['_route']);
    }

    public function testStoreQueryMatchesPostForBodyCriteriaAndProjection(): void
    {
        $browser = $this->getSalesChannelBrowser();
        $content = json_encode([
            'ids' => [Defaults::CURRENCY],
            'limit' => 1,
            'includes' => ['currency' => ['id', 'isoCode']],
        ], \JSON_THROW_ON_ERROR);
        $browser->request('POST', '/store-api/currency', server: ['CONTENT_TYPE' => 'application/json'], content: $content);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $expected = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        $browser->request('QUERY', '/store-api/currency', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        static::assertSame($expected, json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        static::assertCount(1, $expected);
        static::assertSame(Defaults::CURRENCY, $expected[0]['id']);
    }

    public function testAccountQueryStillRequiresLogin(): void
    {
        $browser = $this->getSalesChannelBrowser();
        $browser->request('POST', '/store-api/account/customer');
        $expectedStatus = $browser->getResponse()->getStatusCode();
        static::assertSame(Response::HTTP_FORBIDDEN, $expectedStatus);

        $browser->request('QUERY', '/store-api/account/customer');

        static::assertSame($expectedStatus, $browser->getResponse()->getStatusCode());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(RoutingException::CUSTOMER_NOT_LOGGED_IN_CODE, $data['errors'][0]['code']);
    }

    #[DataProvider('adminReadRoutes')]
    public function testAdminQueryReadsCriteriaFromJson(string $path): void
    {
        $browser = $this->getBrowser();
        $browser->request('QUERY', $path, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'ids' => [Defaults::LANGUAGE_SYSTEM],
            'limit' => 1,
            'total-count-mode' => 1,
        ], \JSON_THROW_ON_ERROR));

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertCount(1, $data['data']);
        static::assertSame(Defaults::LANGUAGE_SYSTEM, $data['data'][0]['id']);
    }

    public function testAdminQuerySearchIdsAndAggregation(): void
    {
        $browser = $this->getBrowser();
        $criteria = ['ids' => [Defaults::LANGUAGE_SYSTEM]];
        $browser->request('QUERY', '/api/search-ids/language', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($criteria, \JSON_THROW_ON_ERROR));
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame([Defaults::LANGUAGE_SYSTEM], $data['data']);

        $criteria['aggregations'] = [['name' => 'languages', 'type' => 'count', 'field' => 'id']];
        $browser->request('QUERY', '/api/aggregate/language', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($criteria, \JSON_THROW_ON_ERROR));
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(1, $data['aggregations']['languages']['count']);
    }

    public function testAdminDetailQueryAcceptsAssociations(): void
    {
        $browser = $this->getBrowser();
        $browser->setServerParameter('HTTP_ACCEPT', 'application/json');
        $browser->request('QUERY', '/api/language/' . Defaults::LANGUAGE_SYSTEM, server: ['CONTENT_TYPE' => 'application/json'], content: '{"associations":{"locale":{}}}');

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(Defaults::LANGUAGE_SYSTEM, $data['data']['id']);
        static::assertIsArray($data['data']['locale']);
    }

    public function testAdminQueryRetainsEntityReadAcl(): void
    {
        $browser = $this->getBrowser(permissions: []);
        $browser->request('QUERY', '/api/search/product', server: ['CONTENT_TYPE' => 'application/json'], content: '{"limit":1}');

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
    }

    public static function adminReadRoutes(): \Generator
    {
        yield 'entity collection' => ['/api/language'];
        yield 'entity search' => ['/api/search/language'];
    }

    public static function customEntityReadRoutes(): \Generator
    {
        foreach (['custom-entity-' => 'custom_entity_entity', 'ce-' => 'ce_entity'] as $prefix => $routePrefix) {
            yield $prefix . 'detail' => ['/api/' . $prefix . 'example/' . Defaults::LANGUAGE_SYSTEM, 'api.' . $routePrefix . '.detail'];
            yield $prefix . 'list' => ['/api/' . $prefix . 'example', 'api.' . $routePrefix . '.list'];
            foreach (['search', 'search-ids', 'aggregate'] as $operation) {
                yield $prefix . $operation => ['/api/' . $operation . '/' . $prefix . 'example', 'api.' . $routePrefix . '.' . $operation];
            }
        }
    }

    public static function unsafeRoutes(): \Generator
    {
        yield 'order lookup can also log a guest in' => ['/store-api/order'];
        yield 'cart loading calculates and persists a cart' => ['/store-api/checkout/cart'];
        yield 'checkout gateway can run commands' => ['/store-api/checkout/gateway'];
        yield 'login authenticates a customer' => ['/store-api/account/login'];
        yield 'contact form sends mail' => ['/store-api/contact-form'];
        yield 'scripts can perform writes' => ['/store-api/script/example'];
        yield 'sync writes entities' => ['/api/_action/sync'];
    }

    public static function storeReadRoutes(): \Generator
    {
        yield 'store-api.product.search' => ['/product', 'store-api.product.search'];
        yield 'store-api.product.detail' => ['/product/{productId}', 'store-api.product.detail'];
        yield 'store-api.search' => ['/search', 'store-api.search'];
        yield 'store-api.search.suggest' => ['/search-suggest', 'store-api.search.suggest'];
        yield 'store-api.product.listing' => ['/product-listing/{categoryId}', 'store-api.product.listing'];
        yield 'store-api.product.cross-selling' => ['/product/{productId}/cross-selling', 'store-api.product.cross-selling'];
        yield 'store-api.product.find-variant' => ['/product/{productId}/find-variant', 'store-api.product.find-variant'];
        yield 'store-api.product-review.list' => ['/product/{productId}/reviews', 'store-api.product-review.list'];
        yield 'store-api.product.documents' => ['/product/{productId}/documents', 'store-api.product.documents'];
        yield 'store-api.product.purchase-limit' => ['/product/purchase-limit', 'store-api.product.purchase-limit'];
        yield 'store-api.category.detail' => ['/category/{navigationId}', 'store-api.category.detail'];
        yield 'store-api.category.search' => ['/category', 'store-api.category.search'];
        yield 'store-api.navigation' => ['/navigation/{activeId}/{rootId}', 'store-api.navigation'];
        yield 'store-api.cms.detail' => ['/cms/{id}', 'store-api.cms.detail'];
        yield 'store-api.landing-page.detail' => ['/landing-page/{landingPageId}', 'store-api.landing-page.detail'];
        yield 'store-api.media.detail' => ['/media', 'store-api.media.detail'];
        yield 'store-api.seo.url' => ['/seo-url', 'store-api.seo.url'];
        yield 'store-api.breadcrumb' => ['/breadcrumb/{id}', 'store-api.breadcrumb'];
        yield 'store-api.country' => ['/country', 'store-api.country'];
        yield 'store-api.country.state' => ['/country-state/{countryId}', 'store-api.country.state'];
        yield 'store-api.currency' => ['/currency', 'store-api.currency'];
        yield 'store-api.language' => ['/language', 'store-api.language'];
        yield 'store-api.salutation' => ['/salutation', 'store-api.salutation'];
        yield 'store-api.shipping.method' => ['/shipping-method', 'store-api.shipping.method'];
        yield 'store-api.payment.method' => ['/payment-method', 'store-api.payment.method'];
        yield 'store-api.account.customer' => ['/account/customer', 'store-api.account.customer'];
        yield 'store-api.account.address.list.get' => ['/account/list-address', 'store-api.account.address.list.get'];
        yield 'store-api.customer.wishlist.load' => ['/customer/wishlist', 'store-api.customer.wishlist.load'];
        yield 'store-api.newsletter.recipient' => ['/account/newsletter-recipient', 'store-api.newsletter.recipient'];
        yield 'store-api.account.customer.recovery.is.expired' => ['/account/customer-recovery-is-expired', 'store-api.account.customer.recovery.is.expired'];
        yield 'store-api.snippet' => ['/snippet', 'store-api.snippet'];
    }
}

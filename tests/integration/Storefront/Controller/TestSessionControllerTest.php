<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\Seo\StorefrontSalesChannelTestHelper;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives a test session through the real kernel, from the start route to the stored orders.
 * The test session storage reports every session as started, so this does not cover session timing.
 *
 * @internal
 */
#[Package('checkout')]
class TestSessionControllerTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StorefrontSalesChannelTestHelper;

    private const CUSTOMER_EMAIL = 'foo@foo.de';

    public function testOrdersOfATestSessionAreTestOrdersUntilItEnds(): void
    {
        $browser = $this->getBrowserWithLoggedInCustomer();
        $salesChannelId = (string) $browser->getServerParameter('test-sales-channel-id');
        $productId = $this->createVisibleProduct($salesChannelId);
        $token = static::getContainer()->get(TestSessionTokenGenerator::class)->create($salesChannelId)['token'];

        $browser->request('POST', $_SERVER['APP_URL'] . '/test-session/start', ['token' => $token]);
        static::assertSame(Response::HTTP_FOUND, $browser->getResponse()->getStatusCode());
        static::assertSame('set', $this->markerCookie($browser->getResponse()));

        static::assertSame(1, $this->placeOrder($browser, $productId), 'an order of the test session is a test order');

        $browser->request('POST', $_SERVER['APP_URL'] . '/test-session/end');
        static::assertSame(Response::HTTP_FOUND, $browser->getResponse()->getStatusCode());
        static::assertSame('expired', $this->markerCookie($browser->getResponse()));

        static::assertSame(0, $this->placeOrder($browser, $productId), 'after the end, orders are live again');
    }

    public function testAnInvalidTokenStartsNoTestSession(): void
    {
        $browser = $this->getBrowserWithLoggedInCustomer();
        $salesChannelId = (string) $browser->getServerParameter('test-sales-channel-id');
        $productId = $this->createVisibleProduct($salesChannelId);

        $browser->request('POST', $_SERVER['APP_URL'] . '/test-session/start', ['token' => 'not-a-token']);
        static::assertSame(Response::HTTP_FOUND, $browser->getResponse()->getStatusCode());
        static::assertNull($this->markerCookie($browser->getResponse()));

        static::assertSame(0, $this->placeOrder($browser, $productId));
    }

    public function testTheStartTakesTheTokenOnlyFromAPost(): void
    {
        $browser = $this->getBrowserWithLoggedInCustomer();

        $browser->request('GET', $_SERVER['APP_URL'] . '/test-session/start');

        static::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $browser->getResponse()->getStatusCode());
    }

    /**
     * Maintenance mode answers a request from an IP address that is not allowlisted with a 307 to the maintenance page.
     * A browser repeats a POST on a 307, and the maintenance page only answers GET, so the start would loop.
     */
    public function testTheStartIsReachableInMaintenanceMode(): void
    {
        $salesChannelId = $this->putTheStorefrontIntoMaintenanceMode();
        $token = static::getContainer()->get(TestSessionTokenGenerator::class)->create($salesChannelId)['token'];

        $browser = KernelLifecycleManager::createBrowser($this->getKernel());
        $browser->followRedirects(false);
        $browser->request('POST', $_SERVER['APP_URL'] . '/test-session/start', ['token' => $token]);

        static::assertSame(Response::HTTP_FOUND, $browser->getResponse()->getStatusCode());
        static::assertSame('set', $this->markerCookie($browser->getResponse()));

        $browser->request('POST', $_SERVER['APP_URL'] . '/test-session/end');

        static::assertSame(Response::HTTP_FOUND, $browser->getResponse()->getStatusCode());
        static::assertSame('expired', $this->markerCookie($browser->getResponse()));
    }

    /**
     * @return int|null the stored is_test of the order the checkout placed, null if it placed none
     */
    private function placeOrder(KernelBrowser $browser, string $productId): ?int
    {
        $ordersBefore = $this->customerOrderFlags();

        $browser->request('POST', $_SERVER['APP_URL'] . '/checkout/line-item/add', [
            'lineItems' => [$productId => ['id' => $productId, 'referencedId' => $productId, 'type' => 'product', 'quantity' => 1]],
        ]);
        $browser->request('POST', $_SERVER['APP_URL'] . '/checkout/order', ['tos' => 'on']);

        $ordersAfter = $this->customerOrderFlags();

        return \count($ordersAfter) > \count($ordersBefore) ? (int) end($ordersAfter) : null;
    }

    /**
     * @return list<mixed>
     */
    private function customerOrderFlags(): array
    {
        return static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT `order`.is_test
             FROM `order`
             INNER JOIN order_customer ON order_customer.order_id = `order`.id AND order_customer.order_version_id = `order`.version_id
             WHERE order_customer.email = :email AND `order`.version_id = :version
             ORDER BY `order`.auto_increment',
            ['email' => self::CUSTOMER_EMAIL, 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
    }

    private function markerCookie(Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'sw-test-session') {
                return $cookie->isCleared() ? 'expired' : 'set';
            }
        }

        return null;
    }

    private function putTheStorefrontIntoMaintenanceMode(): string
    {
        $repository = static::getContainer()->get('sales_channel.repository');

        $salesChannelId = $repository->searchIds(
            (new Criteria())->addFilter(
                new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT),
                new EqualsFilter('domains.url', $_SERVER['APP_URL']),
            ),
            Context::createDefaultContext(),
        )->firstId();
        static::assertIsString($salesChannelId);

        $repository->update([[
            'id' => $salesChannelId,
            'active' => true,
            'maintenance' => true,
            'maintenanceIpAllowlist' => ['10.253.0.1'],
        ]], Context::createDefaultContext());

        return $salesChannelId;
    }

    private function createVisibleProduct(string $salesChannelId): string
    {
        $productId = Uuid::randomHex();

        static::getContainer()->get('product.repository')->create([[
            'id' => $productId,
            'name' => 'Test session product',
            'productNumber' => Uuid::randomHex(),
            'stock' => 10,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false]],
            'tax' => ['name' => 'test session', 'taxRate' => 15],
            'visibilities' => [['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], Context::createDefaultContext());

        return $productId;
    }
}

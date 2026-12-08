<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\TestOrder\Api;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class TestSessionControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use SalesChannelApiTestBehaviour;

    public function testIssuesATokenOfTheSalesChannelWithAStartLinkPerDomain(): void
    {
        $salesChannelId = $this->createSalesChannelWithDomains(Defaults::SALES_CHANNEL_TYPE_STOREFRONT, [
            'https://test-session.example/en',
            'https://test-session.example/de/',
        ]);

        $this->getBrowser()->request('POST', '/api/_action/test-session/' . $salesChannelId);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame($salesChannelId, $body['salesChannelId']);
        static::assertSame(
            [
                ['url' => 'https://test-session.example/de/', 'startUrl' => 'https://test-session.example/de/test-session/start'],
                ['url' => 'https://test-session.example/en', 'startUrl' => 'https://test-session.example/en/test-session/start'],
            ],
            array_map(static fn (array $domain): array => ['url' => $domain['url'], 'startUrl' => $domain['startUrl']], $body['domains']),
        );

        $token = static::getContainer()->get(TestSessionTokenGenerator::class)->verify($body['token'], $salesChannelId);
        static::assertSame($salesChannelId, $token->salesChannelId);
    }

    public function testRequiresThePrivilegeToCreateTestOrders(): void
    {
        $salesChannelId = $this->createSalesChannelWithDomains(Defaults::SALES_CHANNEL_TYPE_STOREFRONT, ['https://test-session.example']);

        $browser = $this->createClient(permissions: ['order:create']);
        $browser->request('POST', '/api/_action/test-session/' . $salesChannelId);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $this->errorCode($browser->getResponse()));

        $browser = $this->createClient(permissions: ['order:create:test']);
        $browser->request('POST', '/api/_action/test-session/' . $salesChannelId);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
    }

    public function testAHeadlessSalesChannelGetsATokenWithoutStartLinks(): void
    {
        $salesChannelId = $this->createSalesChannelWithDomains(Defaults::SALES_CHANNEL_TYPE_API, ['https://headless.test-session.example']);

        $this->getBrowser()->request('POST', '/api/_action/test-session/' . $salesChannelId);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([], $body['domains']);
        static::assertSame($salesChannelId, static::getContainer()->get(TestSessionTokenGenerator::class)->verify($body['token'], $salesChannelId)->salesChannelId);
    }

    public function testASalesChannelWithoutCheckoutGetsNoTestSession(): void
    {
        $salesChannelId = $this->createSalesChannelWithDomains(Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON, []);

        $this->getBrowser()->request('POST', '/api/_action/test-session/' . $salesChannelId);

        static::assertSame(Response::HTTP_BAD_REQUEST, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame(TestOrderException::TEST_SESSION_SALES_CHANNEL_WITHOUT_CHECKOUT, $this->errorCode($this->getBrowser()->getResponse()));
    }

    public function testAnUnknownSalesChannelIsNotFound(): void
    {
        $this->getBrowser()->request('POST', '/api/_action/test-session/' . Uuid::randomHex());

        static::assertSame(Response::HTTP_NOT_FOUND, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame(TestOrderException::TEST_SESSION_SALES_CHANNEL_NOT_FOUND, $this->errorCode($this->getBrowser()->getResponse()));
    }

    /**
     * @param list<string> $urls
     */
    private function createSalesChannelWithDomains(string $typeId, array $urls): string
    {
        $domains = array_map(fn (string $url): array => [
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
            'url' => $url,
        ], $urls);

        $salesChannel = $this->createSalesChannel(['typeId' => $typeId, 'domains' => $domains]);
        static::assertIsString($salesChannel['id']);

        return $salesChannel['id'];
    }

    private function errorCode(Response $response): mixed
    {
        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0]['code'] ?? null;
    }
}

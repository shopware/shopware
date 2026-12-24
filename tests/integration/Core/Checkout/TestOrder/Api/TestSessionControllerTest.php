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
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class TestSessionControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use SalesChannelApiTestBehaviour;

    public function testIssuesATokenOfTheSalesChannel(): void
    {
        $salesChannelId = $this->createStorefront();

        $this->getBrowser()->request('POST', '/api/_action/test-session/' . $salesChannelId);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::getContainer()->get(TestSessionTokenGenerator::class)->verify($body['token'], $salesChannelId);
    }

    public function testAnInactiveSalesChannelGetsNoToken(): void
    {
        $this->getBrowser()->request('POST', '/api/_action/test-session/' . $this->createStorefront(active: false));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(TestOrderException::TEST_SESSION_SALES_CHANNEL_NOT_FOUND, $this->errorCode($response));
    }

    public function testRequiresThePrivilegeToCreateTestOrders(): void
    {
        $salesChannelId = $this->createStorefront();

        $browser = $this->createClient(permissions: ['order:create']);
        $browser->request('POST', '/api/_action/test-session/' . $salesChannelId);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $this->errorCode($browser->getResponse()));

        $browser = $this->createClient(permissions: ['order:create:test']);
        $browser->request('POST', '/api/_action/test-session/' . $salesChannelId);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
    }

    private function createStorefront(bool $active = true): string
    {
        $salesChannel = $this->createSalesChannel([
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'active' => $active,
            'domains' => [[
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'https://test-session.example',
            ]],
        ]);
        static::assertIsString($salesChannel['id']);

        return $salesChannel['id'];
    }

    private function errorCode(Response $response): mixed
    {
        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0]['code'] ?? null;
    }
}

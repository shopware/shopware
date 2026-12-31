<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Newsletter\SalesChannel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('after-sales')]
#[Group('store-api')]
class NewsletterConfirmRouteTest extends TestCase
{
    use ClockSensitiveTrait;
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private KernelBrowser $browser;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
        ]);
    }

    public function testEmptyRequest(): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/newsletter/confirm',
                [
                ]
            );

        $response = $this->browser->getResponse();
        $responseBody = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame('CONTENT__NEWSLETTER_RECIPIENT_NOT_FOUND', $responseBody['errors'][0]['code']);
    }

    public function testWithInvalidHash(): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/newsletter/confirm',
                [
                    'email' => 'test@test.de',
                    'hash' => 'foooo',
                ]
            );

        $response = $this->browser->getResponse();
        $responseBody = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame('CONTENT__NEWSLETTER_RECIPIENT_NOT_FOUND', $responseBody['errors'][0]['code']);
    }

    public function testWithInvalidMail(): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/newsletter/confirm',
                [
                    'email' => 'xxxxx@test.de',
                    'hash' => 'foooo',
                ]
            );

        $response = $this->browser->getResponse();
        $responseBody = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        static::assertSame('CONTENT__NEWSLETTER_RECIPIENT_NOT_FOUND', $responseBody['errors'][0]['code']);
    }

    public function testConfirm(): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/newsletter/subscribe',
                [
                    'email' => 'test@test.de',
                    'option' => 'subscribe',
                    'storefrontUrl' => 'http://localhost',
                ]
            );

        $count = (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM newsletter_recipient WHERE email = "test@test.de"');
        static::assertSame(1, $count);
        $hash = static::getContainer()->get(Connection::class)->fetchOne('SELECT hash FROM newsletter_recipient WHERE email = "test@test.de"');

        $this->browser
            ->request(
                'POST',
                '/store-api/newsletter/confirm',
                [
                    'email' => 'test@test.de',
                    'hash' => $hash,
                ]
            );

        $response = $this->browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $status = static::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM newsletter_recipient WHERE email = "test@test.de"');
        static::assertSame('optIn', $status);
    }

    public function testRepeatedConfirmationReturnsSuccessAndPreservesConfirmationTime(): void
    {
        $email = 'subscriber@example.com';
        $hash = $this->ids->create('hash');
        static::getContainer()->get('newsletter_recipient.repository')->create([[
            'email' => $email,
            'hash' => $hash,
            'status' => NewsletterSubscribeRoute::STATUS_NOT_SET,
            'salesChannelId' => $this->ids->get('sales-channel'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
        ]], Context::createDefaultContext());

        $clock = static::mockTime();
        $params = ['hash' => $hash, 'em' => Hasher::hash($email, 'sha1')];
        $this->browser->request('POST', '/store-api/newsletter/confirm', $params);
        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());

        $connection = static::getContainer()->get(Connection::class);
        $query = 'SELECT confirmed_at FROM newsletter_recipient WHERE hash = ?';
        $confirmedAt = $connection->fetchOne($query, [$hash]);
        static::assertIsString($confirmedAt);

        $clock->sleep(60);
        $this->browser->request('POST', '/store-api/newsletter/confirm', $params);

        $response = $this->browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertTrue($responseBody['success']);
        static::assertSame($confirmedAt, $connection->fetchOne($query, [$hash]));
    }
}

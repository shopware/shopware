<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Service\GuestAuthenticator;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Checkout\Document\Service\AbstractDocumentTypeRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Service\PdfRenderer;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentDefinition;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Extension\DocumentRouteExtension;
use Shopware\Core\Checkout\DocumentV2\Renderer\DocumentRendererRegistry;
use Shopware\Core\Checkout\DocumentV2\SalesChannel\DocumentRoute;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentFileResolver;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentMediaGuard;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentReader;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentRoute::class)]
class DocumentRouteTest extends TestCase
{
    private const DUMMY_DOCUMENT_ID = 'documentId';

    private const ACCEPT_WILDCARD = '*/*';

    private const CUSTOM_MIME_TYPE = 'application/custom-type';

    private const INVALID_FILE_TYPE = 'invalid';

    private const ACCEPT_HEADER_VALUE_BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    private const SUPPORTED_FILE_FORMATS = [
        PdfRenderer::FILE_EXTENSION => PdfRenderer::FILE_CONTENT_TYPE,
        HtmlRenderer::FILE_EXTENSION => HtmlRenderer::FILE_CONTENT_TYPE,
        ZugferdRenderer::FILE_EXTENSION => ZugferdRenderer::FILE_CONTENT_TYPE,
    ];

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithDocumentNotFound(): void
    {
        $generator = static::createStub(DocumentGenerator::class);

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            static::createStub(EntityRepository::class),
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $this->expectExceptionObject(DocumentException::documentNotFound('documentId'));

        $route->download(self::DUMMY_DOCUMENT_ID, new Request(), static::createStub(SalesChannelContext::class));
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithOrderNotFound(): void
    {
        $generator = static::createStub(DocumentGenerator::class);

        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setOrderId('test');

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $this->expectExceptionObject(DocumentException::orderNotFound('test'));

        $route->download(self::DUMMY_DOCUMENT_ID, new Request(), static::createStub(SalesChannelContext::class));
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithoutOrderCustomer(): void
    {
        $generator = static::createStub(DocumentGenerator::class);

        $order = new OrderEntity();
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $this->expectExceptionObject(DocumentException::customerNotLoggedIn());

        $route->download(self::DUMMY_DOCUMENT_ID, new Request(), static::createStub(SalesChannelContext::class));
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithoutCustomerIdOnTheOrderCustomer(): void
    {
        $generator = static::createStub(DocumentGenerator::class);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);

        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request();
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->expectExceptionObject(DocumentException::customerNotLoggedIn());

        $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);
    }

    #[DataProvider('provideWrongGuestCredentials')]
    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testThrowExceptionWrongCredentialsForGuestAuthentication(Request $request): void
    {
        $this->assertWrongGuestCredentials($request);
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with DocumentRoute::checkGuestAuth()
     */
    #[DataProvider('provideWrongGuestCredentials')]
    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK', 'v6.8.0.0'])]
    public function testThrowExceptionWrongCredentialsForGuestAuthenticationWithoutGuestAuthenticator(Request $request): void
    {
        $this->assertWrongGuestCredentials($request);
    }

    /**
     * @return iterable<string, array{Request}>
     */
    public static function provideWrongGuestCredentials(): iterable
    {
        yield 'not matching zipcode' => [new Request(['email' => 'email', 'zipcode' => 'not matching'])];
        yield 'int zipcode in body' => [new Request([], ['email' => 'email', 'zipcode' => 12345])];
        yield 'array zipcode in query' => [new Request(['email' => 'email', 'zipcode' => ['zipcode']])];
        yield 'bool email in body' => [new Request([], ['email' => true, 'zipcode' => 'zipcode'])];
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testThrowExceptionGuestNotAuthenticated(): void
    {
        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setCustomerId($customerId);
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);

        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request();

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->expectExceptionObject(CustomerException::guestNotAuthenticated());

        $route->download($document->getId(), $request, $context, 'deepLinkCode');
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testThrowExceptionForGuestWithoutDeepLinkCode(): void
    {
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId(Uuid::randomHex());
        $billingAddress->setZipcode('zipcode');

        $customer = $this->createCustomer(Uuid::randomHex(), true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request([
            'email' => 'email',
            'zipcode' => 'zipcode',
        ]);
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $this->expectExceptionObject(DocumentException::customerNotLoggedIn());

        $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testGuestCanDownload(): void
    {
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId(Uuid::randomHex());
        $billingAddress->setZipcode('zipcode');

        $customer = $this->createCustomer(Uuid::randomHex(), true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setCustomerId($customer->getId());
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request([
            'email' => 'email',
            'zipcode' => 'zipcode',
        ]);
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        if (Feature::isActive('v6.8.0.0')) {
            $this->expectExceptionObject(
                DocumentException::documentFileTypeUnavailable(
                    self::DUMMY_DOCUMENT_ID,
                    [PdfRenderer::FILE_EXTENSION],
                )
            );
        }

        $response = $route->download(self::DUMMY_DOCUMENT_ID, $request, $context, 'deepLinkCode');

        if (!Feature::isActive('v6.8.0.0')) {
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        }
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testAnonymousGuestCanDownload(): void
    {
        $this->assertAnonymousGuestCanDownload('email', 'email');
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with DocumentRoute::checkGuestAuth()
     */
    #[DataProvider('provideInternationalizedGuestEmails')]
    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK', 'v6.8.0.0'])]
    public function testAnonymousGuestWithInternationalizedEmailCanDownload(string $storedEmail, string $submittedEmail): void
    {
        $this->assertAnonymousGuestCanDownload($storedEmail, $submittedEmail);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInternationalizedGuestEmails(): iterable
    {
        yield 'Unicode domain matches stored ASCII domain' => ['test@xn--exmple-cua.com', 'test@exämple.com'];
        yield 'ASCII domain matches stored Unicode domain' => ['test@exämple.com', 'test@xn--exmple-cua.com'];
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testGuestAuthenticationIsThrottled(): void
    {
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId(Uuid::randomHex());
        $billingAddress->setZipcode('zipcode');

        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setCustomerId($customerId);
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $document = $this->createDocument($order);

        $documentRepository = new StaticEntityRepository([
            new DocumentCollection([$document]),
        ]);

        $fileRenderers = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $rateLimitExceededException = static::createStub(RateLimitExceededException::class);
        $rateLimitExceededException->method('getWaitTime')->willReturn(60);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::GUEST_LOGIN, $document->getId() . '-127.0.0.1')
            ->willThrowException($rateLimitExceededException);
        $rateLimiter->expects($this->never())->method('reset');

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            $rateLimiter,
            new GuestAuthenticator(),
            $fileRenderers,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request([
            'email' => 'email',
            'zipcode' => 'zipcode',
        ], [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        static::expectExceptionObject(
            DocumentException::documentAuthThrottledException($rateLimitExceededException->getWaitTime())
        );

        $route->download($document->getId(), $request, $context, 'deepLinkCode');
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testRateLimiterFiresBeforeDeepLinkValidation(): void
    {
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId(Uuid::randomHex());
        $billingAddress->setZipcode('zipcode');

        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setCustomerId($customerId);
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $document = $this->createDocument($order);

        $documentRepository = new StaticEntityRepository([
            new DocumentCollection([$document]),
        ]);

        $fileRenderers = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::GUEST_LOGIN, $document->getId() . '-127.0.0.1');
        $rateLimiter->expects($this->never())->method('reset');

        $guestAuthenticator = $this->createMock(GuestAuthenticator::class);
        $guestAuthenticator->expects($this->never())->method('validate');

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            $rateLimiter,
            $guestAuthenticator,
            $fileRenderers,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request([
            'email' => 'invalid',
            'zipcode' => 'invalid',
        ], [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->expectExceptionObject(DocumentException::documentNotFound($document->getId()));

        $route->download($document->getId(), $request, $context, 'invalidDeepLinkCode');
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    #[DataProvider('provideGuestContexts')]
    #[TestDox('download() rejects $_dataName for an order that was not placed by a guest')]
    public function testThrowExceptionForNotGuestOrderForGuest(bool $loggedInAsGuest): void
    {
        $customerId = Uuid::randomHex();

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($this->createCustomer($customerId, false));
        $orderCustomer->setCustomerId($customerId);
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);

        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        // the order is rejected before a guest login attempt is counted
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('ensureAccepted');

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            $rateLimiter,
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request([
            'email' => 'email',
            'zipcode' => 'zipcode',
        ]);
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($loggedInAsGuest ? $this->createCustomer(Uuid::randomHex(), true) : null);

        if (Feature::isActive('v6.8.0.0')) {
            $this->expectExceptionObject(CustomerException::customerNotLoggedIn());
        } else {
            $this->expectExceptionObject(DocumentException::customerNotLoggedIn());
        }

        $route->download($document->getId(), $request, $context, 'deepLinkCode');
    }

    /**
     * @return \Generator<string, array{loggedInAsGuest: bool}>
     */
    public static function provideGuestContexts(): \Generator
    {
        yield 'an anonymous request' => ['loggedInAsGuest' => false];
        yield 'a logged-in guest' => ['loggedInAsGuest' => true];
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testThrowExceptionForNotMatchingCustomer(): void
    {
        $customer = $this->createCustomer(Uuid::randomHex(), false);
        $order = $this->createOrder(Uuid::randomHex());
        $document = $this->createDocument($order);

        $generator = static::createStub(DocumentGenerator::class);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request();
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        if (Feature::isActive('v6.8.0.0')) {
            $this->expectExceptionObject(CustomerException::customerNotLoggedIn());
        } else {
            $this->expectExceptionObject(DocumentException::customerNotLoggedIn());
        }

        $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testMatchingCustomerCanDownload(): void
    {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $generator = static::createStub(DocumentGenerator::class);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher())
        );

        $request = new Request();
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        if (Feature::isActive('v6.8.0.0')) {
            $this->expectExceptionObject(
                DocumentException::documentFileTypeUnavailable(
                    self::DUMMY_DOCUMENT_ID,
                    [PdfRenderer::FILE_EXTENSION],
                )
            );
        }

        $response = $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);

        if (!Feature::isActive('v6.8.0.0')) {
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        }
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadShouldThrowExceptionWhenDocumentIsNotFound(): void
    {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $generatorMock = static::createStub(DocumentGenerator::class);
        $pdfFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);
        $htmlFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => $pdfFileRendererMock,
            HtmlRenderer::FILE_EXTENSION => $htmlFileRendererMock,
        ]);

        $pdfFileRendererMock->method('getContentType')->willReturn(PdfRenderer::FILE_CONTENT_TYPE);
        $htmlFileRendererMock->method('getContentType')->willReturn(HtmlRenderer::FILE_CONTENT_TYPE);

        $route = new DocumentRoute(
            $generatorMock,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request();
        $request->headers->set('Accept', PdfRenderer::FILE_CONTENT_TYPE);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        if (Feature::isActive('v6.8.0.0')) {
            $this->expectExceptionObject(
                DocumentException::documentFileTypeUnavailable(
                    self::DUMMY_DOCUMENT_ID,
                    [PdfRenderer::FILE_EXTENSION]
                )
            );
        }

        $response = $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);

        if (!Feature::isActive('v6.8.0.0')) {
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        }
    }

    #[DataProvider('provideAcceptHeaderThatFallbacksToDefaultFileType')]
    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadShouldFallbackToDefaultFileType(
        ?string $acceptHeader
    ): void {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $generator = $this->createMock(DocumentGenerator::class);
        $pdfFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);

        $fileRenderers = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => $pdfFileRendererMock,
        ]);

        $pdfFileRendererMock->method('getContentType')->willReturn(PdfRenderer::FILE_CONTENT_TYPE);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderers,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $request = new Request();
        if ($acceptHeader) {
            $request->headers->set('Accept', $acceptHeader);
        }

        $generator->expects($this->once())
            ->method('readDocument')
            ->with(
                self::DUMMY_DOCUMENT_ID,
                $context->getContext(),
                '',
                PdfRenderer::FILE_EXTENSION,
            )
            ->willReturn(new RenderedDocument());

        $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);
    }

    public static function provideAcceptHeaderThatFallbacksToDefaultFileType(): \Generator
    {
        yield 'Accept header with wildcart: ' . self::ACCEPT_WILDCARD => [
            'acceptHeader' => self::ACCEPT_WILDCARD,
        ];
        yield 'Accept header not set should use default fileType' => [
            'acceptHeader' => null,
        ];
    }

    #[DataProvider('provideAcceptHeaderValues')]
    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithAcceptHeaderMimeTypes(
        string $acceptHeader,
        string $expectedFileExtension
    ): void {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $generator = $this->createMock(DocumentGenerator::class);
        $pdfFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);
        $htmlFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => $pdfFileRendererMock,
            HtmlRenderer::FILE_EXTENSION => $htmlFileRendererMock,
        ]);

        $pdfFileRendererMock->method('getContentType')->willReturn(PdfRenderer::FILE_CONTENT_TYPE);
        $htmlFileRendererMock->method('getContentType')->willReturn(HtmlRenderer::FILE_CONTENT_TYPE);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher())
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $request = new Request();
        $request->headers->set('Accept', $acceptHeader);

        $generator->expects($this->once())
            ->method('readDocument')
            ->with(
                self::DUMMY_DOCUMENT_ID,
                $context->getContext(),
                '',
                $expectedFileExtension,
            )
            ->willReturn(new RenderedDocument());

        $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);
    }

    public static function provideAcceptHeaderValues(): \Generator
    {
        yield 'accept header ' . ZugferdRenderer::FILE_CONTENT_TYPE . '" requests xml document' => [
            'acceptHeader' => ZugferdRenderer::FILE_CONTENT_TYPE,
            'expectedFileExtension' => ZugferdRenderer::FILE_EXTENSION,
        ];

        yield 'accept header "' . HtmlRenderer::FILE_CONTENT_TYPE . '" requests html document' => [
            'acceptHeader' => HtmlRenderer::FILE_CONTENT_TYPE,
            'expectedFileExtension' => HtmlRenderer::FILE_EXTENSION,
        ];

        yield 'accept header "application/pdf;q=0.4,text/html;q=0.8,application/xml;q=0.2" requests html document' => [
            'acceptHeader' => 'application/pdf;q=0.4,text/html;q=0.8,application/xml;q=0.2',
            'expectedFileExtension' => HtmlRenderer::FILE_EXTENSION,
        ];
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithUnsupportedMimeTypeShouldNotCallReadDocumentAndThrowException(): void
    {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $generator = $this->createMock(DocumentGenerator::class);
        $pdfFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);
        $htmlFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => $pdfFileRendererMock,
            HtmlRenderer::FILE_EXTENSION => $htmlFileRendererMock,
        ]);

        $pdfFileRendererMock->method('getContentType')->willReturn(PdfRenderer::FILE_CONTENT_TYPE);
        $htmlFileRendererMock->method('getContentType')->willReturn(HtmlRenderer::FILE_CONTENT_TYPE);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher())
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $request = new Request();
        $request->headers->set('Accept', self::CUSTOM_MIME_TYPE);

        $generator->expects($this->never())->method('readDocument');

        $this->expectExceptionObject(
            DocumentException::documentAcceptHeaderMimeTypesNotSupported(
                [self::CUSTOM_MIME_TYPE],
                array_values(self::SUPPORTED_FILE_FORMATS),
            )
        );

        $route->download(self::DUMMY_DOCUMENT_ID, $request, $context);
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDownloadWithInvalidFileTypeParameterShouldNotCallReadDocumentAndThrowException(): void
    {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $generator = $this->createMock(DocumentGenerator::class);
        $pdfFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);
        $htmlFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => $pdfFileRendererMock,
            HtmlRenderer::FILE_EXTENSION => $htmlFileRendererMock,
        ]);

        $pdfFileRendererMock->method('getContentType')->willReturn(PdfRenderer::FILE_CONTENT_TYPE);
        $htmlFileRendererMock->method('getContentType')->willReturn(HtmlRenderer::FILE_CONTENT_TYPE);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher())
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $request = new Request();
        $request->headers->set('Accept', self::ACCEPT_HEADER_VALUE_BROWSER);

        $generator->expects($this->never())->method('readDocument');

        $this->expectExceptionObject(
            DocumentException::documentFileTypeNotSupported(self::INVALID_FILE_TYPE)
        );

        $route->download(
            self::DUMMY_DOCUMENT_ID,
            $request,
            $context,
            '',
            self::INVALID_FILE_TYPE
        );
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK', 'v6.8.0.0'])]
    public function testDownloadWithInvalidFileTypeParameterCallsReadDocumentAndReturnsJustCodeInResponse(): void
    {
        $customerID = Uuid::randomHex();
        $customer = $this->createCustomer($customerID, false);
        $order = $this->createOrder($customerID);
        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $generator = $this->createMock(DocumentGenerator::class);
        $pdfFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);
        $htmlFileRendererMock = static::createStub(AbstractDocumentTypeRenderer::class);

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => $pdfFileRendererMock,
            HtmlRenderer::FILE_EXTENSION => $htmlFileRendererMock,
        ]);

        $pdfFileRendererMock->method('getContentType')->willReturn(PdfRenderer::FILE_CONTENT_TYPE);
        $htmlFileRendererMock->method('getContentType')->willReturn(HtmlRenderer::FILE_CONTENT_TYPE);

        $route = new DocumentRoute(
            $generator,
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher())
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $request = new Request();
        $request->headers->set('Accept', self::ACCEPT_HEADER_VALUE_BROWSER);

        $generator->expects($this->once())
            ->method('readDocument')
            ->with(
                self::DUMMY_DOCUMENT_ID,
                $context->getContext(),
                '',
                self::INVALID_FILE_TYPE,
            );

        $response = $route->download(
            self::DUMMY_DOCUMENT_ID,
            $request,
            $context,
            '',
            self::INVALID_FILE_TYPE
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testDownloadResolvesTheGivenFormatForADocumentV2Document(): void
    {
        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, false);
        $order = $this->createOrder($customerId);
        $document = $this->createDocument($order);

        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setFileName('invoice');
        $media->setFileExtension('pdf');
        $media->setMimeType('application/pdf');

        // pdf and zugferd_embedded_pdf are both ".pdf" - the format name alone, not a file
        // extension or mime type, is what picks the exact one, with nothing left to disambiguate.
        $documentFile = new DocumentFileEntity();
        $documentFile->setId(Uuid::randomHex());
        $documentFile->setDocumentFormat(DocumentFormat::ZUGFERD_EMBEDDED_PDF->value);
        $documentFile->setMediaId($media->getId());
        $documentFile->setMedia($media);

        $document->setDocumentFiles(new DocumentFileCollection([$documentFile]));

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]), // DocumentRoute::loadDocument()
            new DocumentCollection([$document]), // DocumentReader::read()
        ], new DocumentDefinition());

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturn('content');

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            new DocumentReader($documentRepository, $mediaService, new DocumentRendererRegistry([]), new DocumentFileResolver(), new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[]]))),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            new \ArrayIterator([]),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        $response = $route->download(
            $document->getId(),
            new Request(),
            $context,
            '',
            null,
            DocumentFormat::ZUGFERD_EMBEDDED_PDF->value,
        );

        static::assertSame('content', $response->getContent());
    }

    public function testDownloadDefaultsToPdfForADocumentV2DocumentWhenNoFormatIsRequested(): void
    {
        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, false);
        $order = $this->createOrder($customerId);
        $document = $this->createDocument($order);

        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setFileName('invoice');
        $media->setFileExtension('html');
        $media->setMimeType('text/html');

        // The document has no "pdf" format at all.
        $documentFile = new DocumentFileEntity();
        $documentFile->setId(Uuid::randomHex());
        $documentFile->setDocumentFormat(DocumentFormat::HTML->value);
        $documentFile->setMediaId($media->getId());
        $documentFile->setMedia($media);

        $document->setDocumentFiles(new DocumentFileCollection([$documentFile]));

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]), // DocumentRoute::loadDocument()
            new DocumentCollection([$document]), // DocumentReader::read()
        ], new DocumentDefinition());

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturn('content');

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            new DocumentReader($documentRepository, $mediaService, new DocumentRendererRegistry([]), new DocumentFileResolver(), new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[]]))),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            new \ArrayIterator([]),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        $this->expectExceptionObject(DocumentV2Exception::documentFormatUnavailable($document->getId(), 'default'));

        $route->download(
            $document->getId(),
            new Request(),
            $context,
            '',
            DocumentFormat::HTML->value,
            null,
        );
    }

    public function testDownloadThrowsForAnUnsupportedFormatForADocumentV2Document(): void
    {
        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, false);
        $order = $this->createOrder($customerId);
        $document = $this->createDocument($order);

        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setFileName('invoice');
        $media->setFileExtension('pdf');
        $media->setMimeType('application/pdf');

        $documentFile = new DocumentFileEntity();
        $documentFile->setId(Uuid::randomHex());
        $documentFile->setDocumentFormat(DocumentFormat::PDF->value);
        $documentFile->setMediaId($media->getId());
        $documentFile->setMedia($media);

        $document->setDocumentFiles(new DocumentFileCollection([$documentFile]));

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]), // DocumentRoute::loadDocument()
            new DocumentCollection([$document]), // DocumentReader::read()
        ], new DocumentDefinition());

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            new DocumentReader($documentRepository, static::createStub(MediaService::class), new DocumentRendererRegistry([]), new DocumentFileResolver(), new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[]]))),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            new \ArrayIterator([]),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        $this->expectExceptionObject(
            DocumentV2Exception::documentFormatUnavailable($document->getId(), DocumentFormat::ZUGFERD_XML->value)
        );

        $route->download(
            $document->getId(),
            new Request(),
            $context,
            '',
            null,
            DocumentFormat::ZUGFERD_XML->value,
        );
    }

    public function testPublishesExtension(): void
    {
        $documentId = Uuid::randomHex();
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $deepLinkCode = Random::getAlphanumericString(32);
        $fileType = PdfRenderer::FILE_EXTENSION;
        $format = DocumentFormat::PDF->value;
        $response = new Response();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('document-route.download.pre', static function (DocumentRouteExtension $extension) use ($documentId, $request, $context, $deepLinkCode, $fileType, $format, $response): void {
            static::assertSame([
                'documentId' => $documentId,
                'request' => $request,
                'context' => $context,
                'deepLinkCode' => $deepLinkCode,
                'fileType' => $fileType,
                'format' => $format,
            ], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            static::createStub(EntityRepository::class),
            static::createStub(RateLimiter::class),
            static::createStub(GuestAuthenticator::class),
            [],
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->download($documentId, $request, $context, $deepLinkCode, $fileType, $format));
    }

    private function assertAnonymousGuestCanDownload(string $storedEmail, string $submittedEmail): void
    {
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId(Uuid::randomHex());
        $billingAddress->setZipcode('zipcode');

        $customer = $this->createCustomer(Uuid::randomHex(), true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setCustomerId($customer->getId());
        $orderCustomer->setEmail($storedEmail);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $document = $this->createDocument($order);

        $documentRepository = new StaticEntityRepository([
            new DocumentCollection([$document]),
        ]);

        $fileRenderers = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())
            ->method('ensureAccepted')
            ->with(RateLimiter::GUEST_LOGIN, \strtolower(self::DUMMY_DOCUMENT_ID) . '-127.0.0.1');
        $rateLimiter->expects($this->once())
            ->method('reset')
            ->with(RateLimiter::GUEST_LOGIN, \strtolower(self::DUMMY_DOCUMENT_ID) . '-127.0.0.1');

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            $rateLimiter,
            new GuestAuthenticator(),
            $fileRenderers,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $request = new Request([
            'email' => $submittedEmail,
            'zipcode' => 'zipcode',
        ], [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        if (Feature::isActive('v6.8.0.0')) {
            $this->expectExceptionObject(
                DocumentException::documentFileTypeUnavailable(
                    self::DUMMY_DOCUMENT_ID,
                    [PdfRenderer::FILE_EXTENSION],
                )
            );
        }

        $response = $route->download(self::DUMMY_DOCUMENT_ID, $request, $context, 'deepLinkCode');

        if (!Feature::isActive('v6.8.0.0')) {
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        }
    }

    private function assertWrongGuestCredentials(Request $request): void
    {
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId(Uuid::randomHex());
        $billingAddress->setZipcode('zipcode');

        $customerId = Uuid::randomHex();
        $customer = $this->createCustomer($customerId, true);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomer($customer);
        $orderCustomer->setCustomerId($customerId);
        $orderCustomer->setEmail('email');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $document = $this->createDocument($order);

        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            new DocumentCollection([$document]),
        ], new DocumentDefinition());

        $fileRenderersMock = new \ArrayIterator([
            PdfRenderer::FILE_EXTENSION => static::createStub(AbstractDocumentTypeRenderer::class),
        ]);

        $route = new DocumentRoute(
            static::createStub(DocumentGenerator::class),
            $this->createDocumentReaderStub(),
            $documentRepository,
            static::createStub(RateLimiter::class),
            new GuestAuthenticator(),
            $fileRenderersMock,
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->expectExceptionObject(CustomerException::wrongGuestCredentials());

        $route->download($document->getId(), $request, $context, 'deepLinkCode');
    }

    private function createCustomer(string $customerId, bool $isGuest): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId($customerId);
        $customer->setGuest($isGuest);

        return $customer;
    }

    private function createOrder(string $customerId): OrderEntity
    {
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setCustomerId($customerId);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderCustomer($orderCustomer);

        return $order;
    }

    private function createDocument(OrderEntity $order, string $deepLinkCode = 'deepLinkCode'): DocumentEntity
    {
        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setDeepLinkCode($deepLinkCode);
        $document->setOrder($order);
        $document->setConfig([]);

        return $document;
    }

    private function createDocumentReaderStub(): DocumentReader
    {
        return new DocumentReader(
            static::createStub(EntityRepository::class),
            static::createStub(MediaService::class),
            new DocumentRendererRegistry([]),
            new DocumentFileResolver(),
            new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[]])),
        );
    }
}

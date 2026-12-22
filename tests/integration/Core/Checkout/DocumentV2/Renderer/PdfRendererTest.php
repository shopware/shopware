<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\DocumentV2\Renderer;

use Dompdf\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileEntity;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentCompanyInfo;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfig;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentDisplayOptions;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequest;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerator;
use Shopware\Core\Checkout\DocumentV2\Provider\DocumentMetaProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\RenderData\DocumentMetaRenderData;
use Shopware\Core\Checkout\DocumentV2\Renderer\PdfRenderer;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderInput;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderResult;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderState;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\DocumentV2\DocumentV2Trait;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('after-sales')]
class PdfRendererTest extends TestCase
{
    use DocumentV2Trait;

    private DocumentGenerator $documentGenerator;

    /**
     * @var EntityRepository<DocumentFileCollection>
     */
    private EntityRepository $documentFileRepository;

    private MediaService $mediaService;

    private string $fontDir;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();

        $shippingAddressId = Uuid::randomHex();

        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [
                SalesChannelContextService::CUSTOMER_ID => $this->createCustomer(
                    ['defaultShippingAddressId' => $shippingAddressId],
                    $this->buildDemoShippingAddress($shippingAddressId),
                ),
            ],
        );

        $this->documentGenerator = static::getContainer()->get(DocumentGenerator::class);
        $this->documentFileRepository = static::getContainer()->get('document_file.repository');
        $this->mediaService = static::getContainer()->get(MediaService::class);
        $this->fontDir = sys_get_temp_dir() . '/' . Uuid::randomHex() . '/fonts';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(\dirname($this->fontDir));

        parent::tearDown();
    }

    #[DataProvider('providePdfDocumentTypes')]
    public function testGeneratesPdf(DocumentType $documentType): void
    {
        $this->seedDemoBaseConfig($documentType->value);

        $cart = $this->generateDemoCartWithTaxes([19, 7]);
        $cart = $this->applyTenPercentPromotion($cart);
        $orderId = $this->persistCart($cart);
        $this->enrichOrderForRendering($orderId);

        $request = new DocumentGenerationRequest(
            orderId: $orderId,
            documentType: $documentType,
            requestedFormats: [DocumentFormat::PDF],
            deliveryDate: '2026-05-08T09:30:00+00:00',
        );

        $document = $this->documentGenerator->generate($request, $this->context);

        $files = $this->loadDocumentFiles($document->getId());

        $formats = array_values($files->map(static fn (DocumentFileEntity $file): string => $file->getDocumentFormat()));
        sort($formats);
        static::assertSame([DocumentFormat::HTML->value, DocumentFormat::PDF->value], $formats);

        $pdfFile = $files->filter(static fn (DocumentFileEntity $file): bool => $file->getDocumentFormat() === DocumentFormat::PDF->value)->first();
        static::assertInstanceOf(DocumentFileEntity::class, $pdfFile);

        $bytes = $this->mediaService->loadFile($pdfFile->getMediaId(), $this->context);
        static::assertNotSame('', $bytes);
        static::assertStringStartsWith('%PDF-', $bytes);
    }

    /**
     * @return iterable<string, array{DocumentType}>
     */
    public static function providePdfDocumentTypes(): iterable
    {
        yield 'invoice' => [DocumentType::INVOICE];
        yield 'delivery_note' => [DocumentType::DELIVERY_NOTE];
    }

    public function testPreviewsPdfWithoutPersistingDocumentFile(): void
    {
        $this->seedDemoBaseConfig(DocumentType::INVOICE->value);

        $cart = $this->generateDemoCartWithTaxes([19, 7]);
        $cart = $this->applyTenPercentPromotion($cart);
        $orderId = $this->persistCart($cart);
        $this->enrichOrderForRendering($orderId);

        $documentFileCount = $this->documentFileRepository->search(new Criteria(), $this->context)->getEntities()->count();

        $request = new DocumentGenerationRequest(
            orderId: $orderId,
            documentType: DocumentType::INVOICE,
            requestedFormats: [DocumentFormat::PDF],
        );

        $preview = $this->documentGenerator->preview($request, $this->context);

        static::assertSame('application/pdf', $preview->getContentType());
        static::assertSame(DocumentFormat::PDF->fileExtension(), $preview->getFileExtension());
        static::assertStringEndsWith('.pdf', $preview->getName());
        static::assertNotSame('', $preview->getContent());
        static::assertStringStartsWith('%PDF-', $preview->getContent());
        static::assertSame('application/pdf', (new \finfo(\FILEINFO_MIME_TYPE))->buffer($preview->getContent()));
        static::assertCount(
            $documentFileCount,
            $this->documentFileRepository->search(new Criteria(), $this->context)->getEntities(),
        );
    }

    public function testGeneratesCancellationInvoicePdf(): void
    {
        $this->seedDemoBaseConfig('storno');

        $cart = $this->applyTenPercentPromotion($this->generateDemoCartWithTaxes([19, 7]));
        $orderId = $this->persistCart($cart);
        $this->enrichOrderForRendering($orderId);
        $this->seedReferenceInvoice($orderId, '1000');

        $request = new DocumentGenerationRequest(
            orderId: $orderId,
            documentType: DocumentType::CANCELLATION_INVOICE,
            requestedFormats: [DocumentFormat::PDF],
        );

        $document = $this->documentGenerator->generate($request, $this->context);

        $files = $this->loadDocumentFiles($document->getId());

        $formats = array_values($files->map(static fn (DocumentFileEntity $file): string => $file->getDocumentFormat()));
        sort($formats);
        static::assertSame([DocumentFormat::HTML->value, DocumentFormat::PDF->value], $formats);

        $pdfFile = $files->filter(static fn (DocumentFileEntity $file): bool => $file->getDocumentFormat() === DocumentFormat::PDF->value)->first();
        static::assertInstanceOf(DocumentFileEntity::class, $pdfFile);

        $bytes = $this->mediaService->loadFile($pdfFile->getMediaId(), $this->context);
        static::assertNotSame('', $bytes);
        static::assertStringStartsWith('%PDF-', $bytes);
    }

    public function testSecondRenderReadsTheFontCacheWithoutWriting(): void
    {
        $renderer = new PdfRenderer(['fontDir' => $this->fontDir], new Filesystem(), '/default/fonts');

        $renderer->renderToString($this->createFontCacheInput(), $this->createFontCacheState(), $this->context);
        $cachedFiles = glob($this->fontDir . '/*') ?: [];
        static::assertCount(4, $cachedFiles, 'The first render creates the fontDir and caches the font as .ttf, .ufm, .ufm.json plus installed-fonts.json');

        (new Filesystem())->touch($cachedFiles, time() - 3600);
        $cacheBeforeSecondRender = $this->readFontDirState();

        $renderer->renderToString($this->createFontCacheInput(), $this->createFontCacheState(), $this->context);

        static::assertSame(
            $cacheBeforeSecondRender,
            $this->readFontDirState(),
            'A warm font cache is read, so the second render neither rewrites nor adds files',
        );
    }

    private function loadDocumentFiles(string $documentId): DocumentFileCollection
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('documentId', $documentId));

        return $this->documentFileRepository->search($criteria, $this->context)->getEntities();
    }

    private function createFontCacheState(): RenderState
    {
        $fontFile = (new Options())->getRootDir() . '/lib/fonts/DejaVuSerif.ttf';

        $state = new RenderState();
        $state->add(new RenderResult(
            format: DocumentFormat::HTML->value,
            content: \sprintf(
                '<html><head><style>@font-face { font-family: "Font Cache Test"; src: url("file://%s"); } body { font-family: "Font Cache Test"; }</style></head><body>invoice</body></html>',
                $fontFile,
            ),
            fileName: 'invoice_1001',
            fileExtension: DocumentFormat::HTML->fileExtension(),
            mimeType: DocumentFormat::HTML->mimeType(),
        ));

        return $state;
    }

    private function createFontCacheInput(): RenderInput
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $order->setLanguageId(Defaults::LANGUAGE_SYSTEM);

        $meta = new DocumentMetaRenderData(
            config: new DocumentConfig(pageSize: 'a4', pageOrientation: 'portrait', itemsPerPage: 10),
            company: new DocumentCompanyInfo('company', 'street', '12345', 'city', new CountryEntity()),
            display: new DocumentDisplayOptions(),
            documentDate: '2026-12-21',
            documentNumber: '1001',
            documentComment: null,
        );

        return new RenderInput(DocumentType::INVOICE->value, '1001', $order, [DocumentMetaProvider::KEY => $meta]);
    }

    /**
     * @return array<string, int|false>
     */
    private function readFontDirState(): array
    {
        clearstatcache();

        $state = [];
        foreach (glob($this->fontDir . '/*') ?: [] as $file) {
            $state[basename($file)] = filemtime($file);
        }

        return $state;
    }
}

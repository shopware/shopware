<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Service;

use Dompdf\Options;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\DocumentConfiguration;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\DeliveryNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\Document\Service\PdfRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\Document\Twig\DocumentTemplateRenderer;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\Document\DocumentTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('after-sales')]
class PdfRendererTest extends TestCase
{
    use DocumentTrait;

    private SalesChannelContext $salesChannelContext;

    private Context $context;

    private DeliveryNoteRenderer $deliveryNoteRenderer;

    private DocumentGenerator $documentGenerator;

    private PdfRenderer $pdfRenderer;

    private string $fontDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = Context::createDefaultContext();
        $priceRuleId = Uuid::randomHex();

        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [
                SalesChannelContextService::CUSTOMER_ID => $this->createCustomer(),
            ]
        );

        $this->salesChannelContext->setRuleIds([$priceRuleId]);
        $this->deliveryNoteRenderer = static::getContainer()->get(DeliveryNoteRenderer::class);
        $this->documentGenerator = static::getContainer()->get(DocumentGenerator::class);
        $this->pdfRenderer = static::getContainer()->get(PdfRenderer::class);
        $this->fontDir = sys_get_temp_dir() . '/' . Uuid::randomHex() . '/fonts';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(\dirname($this->fontDir));

        parent::tearDown();
    }

    public function testRender(): void
    {
        // generates one line item for each tax
        $cart = $this->generateDemoCart(3);

        // generates credit items for each price
        $orderId = $this->persistCart($cart);

        $invoiceConfig = new DocumentConfiguration();
        $invoiceConfig->setDocumentNumber('1001');

        $operationInvoice = new DocumentGenerateOperation($orderId, FileTypes::PDF, $invoiceConfig->jsonSerialize());

        $invoice = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$orderId => $operationInvoice], $this->context)->getSuccess()->first();
        static::assertNotNull($invoice);
        $invoiceId = $invoice->getId();

        $operation = new DocumentGenerateOperation(
            $orderId,
            FileTypes::PDF,
            [
                'displayLineItems' => true,
                'itemsPerPage' => 10,
                'displayFooter' => true,
                'displayHeader' => true,
            ],
            $invoiceId
        );

        $processedTemplate = $this->deliveryNoteRenderer->render(
            [$orderId => $operation],
            $this->context,
            new DocumentRendererConfig()
        );

        static::assertArrayHasKey($orderId, $processedTemplate->getSuccess());

        $rendered = $processedTemplate->getSuccess()[$orderId];

        $generatorOutput = $this->pdfRenderer->render($rendered);
        static::assertNotSame('', $generatorOutput);

        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        static::assertSame('application/pdf', $finfo->buffer($generatorOutput));
    }

    public function testSecondRenderReadsTheFontCacheWithoutWriting(): void
    {
        $renderer = $this->createFontCacheRenderer();

        $renderer->render($this->createFontCacheDocument());
        $cachedFiles = glob($this->fontDir . '/*') ?: [];
        static::assertCount(4, $cachedFiles, 'The first render creates the fontDir and caches the font as .ttf, .ufm, .ufm.json plus installed-fonts.json');

        (new Filesystem())->touch($cachedFiles, time() - 3600);
        $cacheBeforeSecondRender = $this->readFontDirState();

        $renderer->render($this->createFontCacheDocument());

        static::assertSame(
            $cacheBeforeSecondRender,
            $this->readFontDirState(),
            'A warm font cache is read, so the second render neither rewrites nor adds files',
        );
    }

    private function createFontCacheRenderer(): PdfRenderer
    {
        $fontFile = (new Options())->getRootDir() . '/lib/fonts/DejaVuSerif.ttf';

        $templateRenderer = static::createStub(DocumentTemplateRenderer::class);
        $templateRenderer->method('render')->willReturn(\sprintf(
            '<html><head><style>@font-face { font-family: "Font Cache Test"; src: url("file://%s"); } body { font-family: "Font Cache Test"; }</style></head><body>invoice</body></html>',
            $fontFile,
        ));

        return new PdfRenderer(
            ['fontDir' => $this->fontDir],
            $templateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            new Filesystem(),
            '/default/fonts',
        );
    }

    private function createFontCacheDocument(): RenderedDocument
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);
        $order->setLanguageId(Defaults::LANGUAGE_SYSTEM);

        $document = new RenderedDocument('1001', InvoiceRenderer::TYPE);
        $document->setOrder($order);
        $document->setContext(Context::createDefaultContext());

        return $document;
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

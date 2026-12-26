<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Extension\PdfRendererExtension;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Service\PdfRenderer;
use Shopware\Core\Checkout\Document\Twig\DocumentTemplateRenderer;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;
use Smalot\PdfParser\Parser;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(PdfRenderer::class)]
class PdfRendererTest extends TestCase
{
    public function testGetContentType(): void
    {
        $pdfRenderer = new PdfRenderer(
            [],
            static::createStub(DocumentTemplateRenderer::class),
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            new InMemoryUtilFilesystem(),
            '/default/fonts',
        );

        static::assertSame('application/pdf', $pdfRenderer->getContentType());
    }

    public function testExtensionIsDispatched(): void
    {
        $dispatcher = new EventDispatcher();
        $renderer = new PdfRenderer(
            [],
            static::createStub(DocumentTemplateRenderer::class),
            '',
            new ExtensionDispatcher($dispatcher),
            new InMemoryUtilFilesystem(),
            '/default/fonts',
        );

        $rendered = new RenderedDocument('', '1001', InvoiceRenderer::TYPE);
        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $pre = $this->createMock(CallableClass::class);
        $pre->expects($this->once())->method('__invoke');
        $dispatcher->addListener(PdfRendererExtension::NAME . '.pre', $pre);

        $post = $this->createMock(CallableClass::class);
        $post->expects($this->once())->method('__invoke');
        $dispatcher->addListener(PdfRendererExtension::NAME . '.post', $post);

        $renderer->render($rendered);
    }

    public function testRenderWithoutHtml(): void
    {
        $rendered = new RenderedDocument(
            '1001',
            InvoiceRenderer::TYPE,
        );

        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $documentTemplateRenderer = $this->createMock(DocumentTemplateRenderer::class);
        $documentTemplateRenderer->expects($this->once())
            ->method('render')
            ->willReturn('html');

        $pdfRenderer = new PdfRenderer(
            [
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true,
            ],
            $documentTemplateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            new InMemoryUtilFilesystem(),
            '/default/fonts',
        );

        $generatorOutput = $pdfRenderer->render($rendered);
        static::assertNotSame('', $generatorOutput);

        static::assertSame($rendered->getFileExtension(), PdfRenderer::FILE_EXTENSION);
        static::assertSame($rendered->getContentType(), PdfRenderer::FILE_CONTENT_TYPE);

        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        static::assertSame('application/pdf', $finfo->buffer($generatorOutput));
    }

    public function testRenderReadsCachedFontsFromFontDir(): void
    {
        $rendered = new RenderedDocument('1001', InvoiceRenderer::TYPE);
        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $documentTemplateRenderer = static::createStub(DocumentTemplateRenderer::class);
        $documentTemplateRenderer->method('render')->willReturn('<html><body style="font-family: \'Document V1 Cached Font\'">x</body></html>');

        $pdfRenderer = new PdfRenderer(
            ['fontDir' => __DIR__ . '/../../DocumentV2/Renderer/_fixtures/fonts', 'fontCache' => '/in-memory/font-cache'],
            $documentTemplateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            new InMemoryUtilFilesystem(),
            '/default/fonts',
        );

        static::assertStringContainsString('/BaseFont /Courier', $pdfRenderer->render($rendered), 'The font is only known through installed-fonts.json in the fontDir');
    }

    public function testRenderCreatesFontDirectories(): void
    {
        $rendered = new RenderedDocument('1001', InvoiceRenderer::TYPE);
        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $documentTemplateRenderer = static::createStub(DocumentTemplateRenderer::class);
        $documentTemplateRenderer->method('render')->willReturn('<html><body>invoice</body></html>');

        $filesystem = new InMemoryUtilFilesystem();
        $pdfRenderer = new PdfRenderer(
            ['fontDir' => '/var/dompdf/fonts', 'fontCache' => '/var/dompdf/font-cache'],
            $documentTemplateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            $filesystem,
            '/default/fonts',
        );

        $pdfRenderer->render($rendered);

        static::assertTrue($filesystem->exists('/var/dompdf/fonts'), 'dompdf does not create a missing fontDir itself');
        static::assertTrue($filesystem->exists('/var/dompdf/font-cache'), 'dompdf does not create a missing fontCache itself');
    }

    public function testRenderUsesDefaultFontDirWhenNoneIsConfigured(): void
    {
        $rendered = new RenderedDocument('1001', InvoiceRenderer::TYPE);
        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $documentTemplateRenderer = static::createStub(DocumentTemplateRenderer::class);
        $documentTemplateRenderer->method('render')->willReturn('<html><body>invoice</body></html>');

        $filesystem = new InMemoryUtilFilesystem();
        $pdfRenderer = new PdfRenderer(
            [],
            $documentTemplateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            $filesystem,
            '/default/fonts',
        );

        $pdfRenderer->render($rendered);

        static::assertTrue($filesystem->exists('/default/fonts'));
    }

    public function testRenderWorksWhenFontDirectoriesCannotBeCreated(): void
    {
        $rendered = new RenderedDocument('1001', InvoiceRenderer::TYPE);
        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $documentTemplateRenderer = static::createStub(DocumentTemplateRenderer::class);
        $documentTemplateRenderer->method('render')->willReturn('<html><body>invoice</body></html>');

        $filesystem = static::createStub(Filesystem::class);
        $filesystem->method('mkdir')->willThrowException(new IOException('Failed to create "/var/dompdf/fonts"'));

        $pdfRenderer = new PdfRenderer(
            ['fontDir' => '/var/dompdf/fonts', 'fontCache' => '/var/dompdf/fonts'],
            $documentTemplateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            $filesystem,
            '/default/fonts',
        );

        static::assertStringStartsWith('%PDF-', $pdfRenderer->render($rendered), 'A document without @font-face does not need the font cache');
    }

    public function testRenderThrowException(): void
    {
        $this->expectException(DocumentException::class);

        $rendered = new RenderedDocument(
            '1001',
            InvoiceRenderer::TYPE,
        );

        $htmlRenderer = new PdfRenderer(
            [],
            static::createStub(DocumentTemplateRenderer::class),
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            new InMemoryUtilFilesystem(),
            '/default/fonts',
        );

        $htmlRenderer->render($rendered);
    }

    #[DataProvider('provideFontFamiliesForPageCountInjection')]
    public function testPageCountInjected(string $fontFamily): void
    {
        $rendered = new RenderedDocument(
            '1001',
            InvoiceRenderer::TYPE,
        );

        $rendered->setContext(Context::createDefaultContext());
        $rendered->setOrder($this->getOrder());

        $raw = <<<HTML
            <html><head><style>body { font-family: {$fontFamily}; }</style></head><body>
                <p>Page 1 / DOMPDF_PAGE_COUNT_PLACEHOLDER</p>
            </body></html>
            HTML;

        $documentTemplateRenderer = $this->createMock(DocumentTemplateRenderer::class);
        $documentTemplateRenderer->expects($this->once())
            ->method('render')
            ->willReturn($raw);

        $pdfRenderer = new PdfRenderer(
            [
                'isRemoteEnabled' => false,
                'isHtml5ParserEnabled' => true,
            ],
            $documentTemplateRenderer,
            '',
            new ExtensionDispatcher(new EventDispatcher()),
            new InMemoryUtilFilesystem(),
            '/default/fonts',
        );

        $generatorOutput = $pdfRenderer->render($rendered);
        static::assertNotSame('', $generatorOutput);

        $text = (new Parser())->parseContent($generatorOutput)->getText();

        static::assertStringNotContainsString('DOMPDF_PAGE_COUNT_PLACEHOLDER', $text);
        static::assertStringContainsString('Page 1 / 1', $text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFontFamiliesForPageCountInjection(): iterable
    {
        yield 'unicode TrueType font (UTF-16BE)' => ['DejaVu Sans'];
        yield 'standard core AFM font (8-bit ANSI)' => ['Helvetica'];
        yield 'generic sans-serif fallback (8-bit ANSI)' => ['sans-serif'];
    }

    private function getOrder(): OrderEntity
    {
        $locale = new LocaleEntity();
        $locale->setId(Uuid::randomHex());
        $locale->setCode('en-GB');

        $language = new LanguageEntity();
        $language->setId(Uuid::randomHex());
        $language->setLocale($locale);

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setLanguageId($language->getId());
        $order->setLanguage($language);

        return $order;
    }
}

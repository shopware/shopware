<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\File;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\File\SvgContentValidator;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SvgContentValidator::class)]
class SvgContentValidatorTest extends TestCase
{
    private SvgContentValidator $validator;

    protected function setUp(): void
    {
        $this->validator = $this->createValidatorWithDefaultAllowlist();
    }

    public function testGetDecoratedThrowsException(): void
    {
        static::expectException(DecorationPatternException::class);

        $this->validator->getDecorated();
    }

    #[DataProvider('safeSvgProvider')]
    public function testSafeSvgPassesValidation(string $fixture): void
    {
        $file = $this->loadSvgFile($fixture);

        $this->validator->validate($file);

        static::assertSame('svg', $file->getFileExtension());
    }

    public static function safeSvgProvider(): \Generator
    {
        yield 'valid svg' => ['valid-svg-passes-validation'];
        yield 'svg with allowed xlink reference' => ['svg-with-allowed-xlink-reference-passes-validation'];
        yield 'svg with safe style element' => ['svg-with-safe-style-element-passes-validation'];
        yield 'svg with safe style attribute' => ['svg-with-safe-style-attribute-passes-validation'];
        yield 'svg with local url reference in attribute' => ['svg-with-local-url-reference-in-attribute-passes-validation'];
        yield 'svg with local url reference in style element' => ['svg-with-local-url-reference-in-style-element-passes-validation'];
        yield 'svg with additional namespaces' => ['svg-with-additional-namespaces-passes-validation'];
        yield 'svg with known public doctype' => ['svg-with-known-public-doctype-passes-validation'];
        yield 'svg with passive metadata data attributes and filters' => ['svg-with-passive-metadata-data-attributes-and-filters-passes-validation'];
        yield 'svg with inline font' => ['svg-with-inline-font-passes-validation'];
        yield 'svg with additional passive attributes' => ['svg-with-additional-passive-attributes-passes-validation'];
        yield 'editor specific attributes with known namespaces' => ['editor-specific-attributes-with-known-namespaces-pass-validation'];
        yield 'svg with xmp metadata' => ['svg-with-xmp-metadata-passes-validation'];
        yield 'svg with embedded raster image' => ['svg-with-embedded-raster-image-passes-validation'];
        yield 'svg with json metadata' => ['svg-with-json-metadata-passes-validation'];
        yield 'svg with safe animations' => ['svg-with-safe-animations-passes-validation'];
        yield 'svg with symbol and marker' => ['svg-with-symbol-and-marker-passes-validation'];
        yield 'svg with image referencing local fragment' => ['svg-with-image-referencing-local-fragment-passes-validation'];
        yield 'svg with anchor and lang attributes' => ['svg-with-anchor-and-lang-attributes-passes-validation'];
        yield 'svg with aria attributes' => ['svg-with-aria-attributes-passes-validation'];
        yield 'svg with presentation attributes' => ['svg-with-presentation-attributes-passes-validation'];
    }

    public function testSupportsSvg(): void
    {
        $file = $this->loadSvgFile('supports-svg');

        static::assertTrue($this->validator->supports($file));
    }

    public function testSupportsReturnsFalseForNonSvgFiles(): void
    {
        $file = $this->loadFixtureFile('plain.txt', 'text/plain', 'txt');

        static::assertFalse($this->validator->supports($file));
    }

    public function testValidateIgnoresUnsupportedFileTypes(): void
    {
        $file = $this->loadFixtureFile('plain.txt', 'text/plain', 'txt');

        $this->validator->validate($file);

        static::assertSame('txt', $file->getFileExtension());
    }

    #[DataProvider('unsafeSvgProvider')]
    public function testUnsafeSvgIsRejected(string $fixture, string $messageAppendix): void
    {
        $file = $this->loadSvgFile($fixture);

        $this->expectExceptionObject(MediaException::invalidFile('SVG files with active content are not allowed.' . \PHP_EOL . $messageAppendix));

        $this->validator->validate($file);
    }

    #[DataProvider('invalidSvgDocumentProvider')]
    public function testInvalidSvgDocumentIsRejected(string $fixture): void
    {
        $file = $this->loadSvgFile($fixture);

        $this->expectExceptionObject(MediaException::invalidFile('The file is not a valid SVG document.'));

        $this->validator->validate($file);
    }

    public static function invalidSvgDocumentProvider(): \Generator
    {
        yield 'invalid svg root' => ['invalid-svg-root-is-rejected'];
        yield 'malformed svg' => ['malformed-svg-is-rejected'];
        yield 'svg with invalid namespace' => ['svg-with-invalid-namespace-is-rejected'];
    }

    public static function unsafeSvgProvider(): \Generator
    {
        yield 'event handler attribute' => [
            'event-handler-attribute',
            'Event handler attributes not allowed: onload' . \PHP_EOL . 'Attributes not allowed: onload',
        ];

        yield 'script element' => [
            'script-element',
            'Elements not allowed: script',
        ];

        yield 'script element with passive metadata prefix bound to svg namespace' => [
            'script-element-with-passive-metadata-prefix-bound-to-svg-namespace',
            'Elements not allowed: script',
        ];

        yield 'event handler with passive metadata prefix bound to svg namespace' => [
            'event-handler-with-passive-metadata-prefix-bound-to-svg-namespace',
            'Attributes not allowed: cc:onload',
        ];

        yield 'script element after metadata' => [
            'script-element-after-metadata',
            'Elements not allowed: script',
        ];

        yield 'script element inside metadata' => [
            'script-element-inside-metadata',
            'Elements not allowed: script',
        ];

        yield 'style element with url reference' => [
            'style-element-with-url-reference',
            'External style references not allowed: style',
        ];

        yield 'foreign object element' => [
            'foreign-object-element',
            'Elements not allowed: foreignobject, body',
        ];

        yield 'external href' => [
            'external-href',
            'External references not allowed: href',
        ];

        yield 'xlink href with data uri' => [
            'xlink-href-with-data-uri',
            'External references not allowed: xlink:href',
        ];

        yield 'image with svg data uri' => [
            'image-with-svg-data-uri',
            'External references not allowed: href',
        ];

        yield 'fill with external url' => [
            'fill-with-external-url',
            'External style references not allowed: fill',
        ];

        yield 'stroke with data url' => [
            'stroke-with-data-url',
            'External style references not allowed: stroke',
        ];

        yield 'mask with external url' => [
            'mask-with-external-url',
            'External style references not allowed: mask',
        ];

        yield 'clip-path with external url' => [
            'clip-path-with-external-url',
            'External style references not allowed: clip-path',
        ];

        yield 'style element with @import rule' => [
            'style-element-with-import-rule',
            'External style references not allowed: style',
        ];

        yield 'style attribute with @import rule' => [
            'style-attribute-with-import-rule',
            'External style references not allowed: style',
        ];

        yield 'animation mutating href' => [
            'animation-mutating-href',
            'Animated attributes not allowed: href',
        ];

        yield 'processing instruction' => [
            'processing-instruction',
            'Node types not allowed: xml-stylesheet',
        ];

        yield 'doctype' => [
            'doctype',
            'Node types not allowed: svg',
        ];

        yield 'svg doctype with internal subset' => [
            'svg-doctype-with-internal-subset-is-rejected',
            'Node types not allowed: svg',
        ];

        yield 'editor specific attributes with unknown namespaces' => [
            'editor-specific-attributes-with-unknown-namespaces-are-rejected',
            'Attributes not allowed: bx:origin, sketch:type',
        ];

        yield 'svg json outside metadata' => [
            'svg-json-outside-metadata-is-rejected',
            'Elements not allowed: json',
        ];

        yield 'svg font source with external reference' => [
            'svg-font-source-with-external-reference-is-rejected',
            'Elements not allowed: font-face-src, font-face-uri' . \PHP_EOL . 'External references not allowed: xlink:href',
        ];

        yield 'svg animation cannot mutate references' => [
            'svg-animation-cannot-mutate-references',
            'Animated attributes not allowed: href',
        ];
    }

    /**
     * Regression coverage for real-world plugin payment icons (Apple Pay, card,
     * PUI, SEPA) that previously broke after the strict SVG allowlist landed.
     */
    public function testRealWorldPaymentIconsPassValidation(): void
    {
        $applePay = $this->loadSvgFile('real-world-payment-icons-pass-validation-apple-pay');

        $card = $this->loadSvgFile('real-world-payment-icons-pass-validation-card');

        $this->validator->validate($applePay);
        $this->validator->validate($card);

        static::assertSame('svg', $applePay->getFileExtension());
        static::assertSame('svg', $card->getFileExtension());
    }

    #[DataProvider('anchorElementBypassAttemptsProvider')]
    public function testAnchorElementDoesNotBypassReferenceChecks(string $fixture, string $messageAppendix): void
    {
        $file = $this->loadSvgFile($fixture);

        $this->expectExceptionObject(MediaException::invalidFile('SVG files with active content are not allowed.' . \PHP_EOL . $messageAppendix));

        $this->validator->validate($file);
    }

    public static function anchorElementBypassAttemptsProvider(): \Generator
    {
        yield 'anchor with external href' => [
            'anchor-with-external-href',
            'External references not allowed: href',
        ];

        yield 'anchor with javascript pseudo scheme' => [
            'anchor-with-javascript-pseudo-scheme',
            'External references not allowed: href',
        ];

        yield 'anchor with data uri' => [
            'anchor-with-data-uri',
            'External references not allowed: xlink:href',
        ];
    }

    /**
     * The expanded attribute allowlist must not weaken the universal value checks.
     * Even on freshly allowed attributes, external url() refs and event handlers
     * must still be rejected.
     */
    #[DataProvider('newlyAllowedAttributesDoNotBypassValueChecksProvider')]
    public function testNewlyAllowedAttributesDoNotBypassValueChecks(string $fixture, string $messageAppendix): void
    {
        $file = $this->loadSvgFile($fixture);

        $this->expectExceptionObject(MediaException::invalidFile('SVG files with active content are not allowed.' . \PHP_EOL . $messageAppendix));

        $this->validator->validate($file);
    }

    public static function newlyAllowedAttributesDoNotBypassValueChecksProvider(): \Generator
    {
        yield 'cursor with external url' => [
            'cursor-with-external-url',
            'External style references not allowed: cursor',
        ];

        yield 'filter with external url' => [
            'filter-with-external-url',
            'External style references not allowed: filter',
        ];

        yield 'marker-end with external url' => [
            'marker-end-with-external-url',
            'External style references not allowed: marker-end',
        ];

        yield 'event handler on newly allowlisted-capable element (image)' => [
            'event-handler-on-newly-allowlisted-capable-element-image',
            'Event handler attributes not allowed: onload' . \PHP_EOL . 'Attributes not allowed: onload',
        ];

        yield 'image element with external href' => [
            'image-element-with-external-href',
            'External references not allowed: href',
        ];

        yield 'passive text path attribute with external url' => [
            'passive-text-path-attribute-with-external-url',
            'External style references not allowed: path',
        ];
    }

    public function testMerchantCanExtendAllowlistViaConfiguration(): void
    {
        $validator = $this->createValidator(
            ['svg', 'image'],
            ['xmlns', 'href'],
            ['href'],
        );

        $file = $this->loadSvgFile('merchant-can-extend-allowlist-via-configuration');

        $validator->validate($file);

        static::assertSame('svg', $file->getFileExtension());
    }

    public function testMerchantConfigurationIsNormalizedToLowercase(): void
    {
        $validator = $this->createValidator(
            ['SVG', 'DEFS', 'PATH', 'USE'],
            ['XMLNS', 'XMLNS:XLINK', 'VIEWBOX', 'ID', 'D', 'XLINK:HREF'],
            ['XLINK:HREF'],
        );

        $file = $this->loadSvgFile('merchant-configuration-is-normalized-to-lowercase');

        $validator->validate($file);

        static::assertSame('svg', $file->getFileExtension());
    }

    private function loadSvgFile(string $fixture): MediaFile
    {
        return $this->loadFixtureFile('svg/' . $fixture . '.svg', 'image/svg+xml', 'svg');
    }

    private function loadFixtureFile(string $fixture, string $mimeType, string $extension): MediaFile
    {
        $path = __DIR__ . '/_fixtures/' . $fixture;
        $size = filesize($path);
        static::assertIsInt($size);

        return new MediaFile($path, $mimeType, $extension, $size);
    }

    private function createValidatorWithDefaultAllowlist(): SvgContentValidator
    {
        return SvgValidatorTestDefaults::createValidator();
    }

    /**
     * @param list<string> $allowedElements
     * @param list<string> $allowedAttributes
     * @param list<string> $allowedReferenceAttributes
     */
    private function createValidator(
        array $allowedElements,
        array $allowedAttributes,
        array $allowedReferenceAttributes,
    ): SvgContentValidator {
        return new SvgContentValidator($allowedElements, $allowedAttributes, $allowedReferenceAttributes);
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Resources\views\components\Sw\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Resources\views\components\Sw\Content\Heading;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Heading::class)]
class HeadingTest extends TestCase
{
    private Heading $heading;

    protected function setUp(): void
    {
        $this->heading = new Heading();
        $this->heading->text = 'Summer sale';
        // The scenarios below look at one setting each, so the default font size and weight stay out of their markup.
        $this->heading->fontSize = null;
        $this->heading->fontWeight = null;
    }

    public function testDefaultsRenderAStartAlignedSecondLevelHeadingInTheH2FontSize(): void
    {
        $heading = new Heading();
        $heading->text = 'Summer sale';

        static::assertSame(
            [
                'tag' => 'h2',
                'attributes' => ['class' => 'sw-heading text-start fw-bold has-heading-font-size', 'style' => '--sw-heading-font-size: 28px; '],
            ],
            $heading->getPresentation(),
        );
    }

    #[DataProvider('blankTextProvider')]
    public function testRendersNothingWithoutText(?string $text): void
    {
        $this->heading->text = $text;

        static::assertNull($this->heading->getPresentation());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function blankTextProvider(): iterable
    {
        yield 'a mapping that resolved to null' => [null];
        yield 'an empty string' => [''];
        yield 'only whitespace' => ['  '];
    }

    #[DataProvider('semanticProvider')]
    public function testRendersOnlyAnAllowedElement(?string $semantic, string $expectedTag): void
    {
        $this->heading->semantic = $semantic;

        static::assertSame($expectedTag, $this->heading->getPresentation()['tag'] ?? null);
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function semanticProvider(): iterable
    {
        yield 'a heading level is kept' => ['h1', 'h1'];
        yield 'the lowest heading level is kept' => ['h6', 'h6'];
        yield 'a paragraph is kept' => ['p', 'p'];
        yield 'an element outside the enum falls back to h2' => ['script', 'h2'];
        yield 'markup smuggled into the element name falls back to h2' => ['img src=x onerror=alert(1)', 'h2'];
        yield 'an upper-case level is not normalized' => ['H1', 'h2'];
        yield 'an authored null falls back to h2' => [null, 'h2'];
    }

    public function testFontSizeAndAlignmentApplyIndependentlyOfTheElement(): void
    {
        $this->heading->semantic = 'p';
        $this->heading->fontSize = 40;
        $this->heading->textAlign = 'center';

        static::assertSame(
            [
                'tag' => 'p',
                'attributes' => ['class' => 'sw-heading text-center has-heading-font-size', 'style' => '--sw-heading-font-size: 40px; '],
            ],
            $this->heading->getPresentation(),
        );
    }

    public function testAnExplicitNullFontSizeLeavesTheSizeToTheElement(): void
    {
        $this->heading->fontSize = null;

        static::assertSame(['class' => 'sw-heading text-start'], $this->heading->getPresentation()['attributes'] ?? null);
    }

    #[DataProvider('sizeBelowOnePixelProvider')]
    public function testAFontSizeBelowOnePixelTakesTheDefaultSize(int $fontSize): void
    {
        $this->heading->fontSize = $fontSize;

        static::assertSame(
            ['class' => 'sw-heading text-start has-heading-font-size', 'style' => '--sw-heading-font-size: 28px; '],
            $this->heading->getPresentation()['attributes'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function sizeBelowOnePixelProvider(): iterable
    {
        yield 'zero pixels' => [0];
        yield 'a negative size' => [-12];
    }

    /**
     * @param array<string, int|null> $fontSize
     */
    #[DataProvider('responsiveFontSizeProvider')]
    public function testResolvesEveryBreakpointOfAResponsiveFontSize(array $fontSize, string $expectedStyle): void
    {
        $this->heading->fontSize = $fontSize;

        static::assertSame(
            ['class' => 'sw-heading text-start has-heading-font-size', 'style' => $expectedStyle],
            $this->heading->getPresentation()['attributes'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{array<string, int|null>, string}>
     */
    public static function responsiveFontSizeProvider(): iterable
    {
        yield 'XS inherits from SM and XXL keeps its own size' => [
            ['lg' => 28, 'sm' => 20, 'xxl' => 36],
            '--sw-heading-font-size-xs: 20px; --sw-heading-font-size-sm: 20px; --sw-heading-font-size-md: 28px; '
            . '--sw-heading-font-size-lg: 28px; --sw-heading-font-size-xl: 28px; --sw-heading-font-size-xxl: 36px; ',
        ];
        yield 'a breakpoint without a usable size takes the default size' => [
            ['sm' => 20, 'md' => 0, 'lg' => null],
            '--sw-heading-font-size-xs: 20px; --sw-heading-font-size-sm: 20px; --sw-heading-font-size-md: 28px; '
            . '--sw-heading-font-size-lg: 28px; --sw-heading-font-size-xl: 28px; --sw-heading-font-size-xxl: 28px; ',
        ];
    }

    #[DataProvider('fontWeightProvider')]
    public function testFontWeightAppliesIndependentlyOfTheElement(string $semantic, ?string $fontWeight, string $expectedClass): void
    {
        $this->heading->semantic = $semantic;
        $this->heading->fontWeight = $fontWeight;

        static::assertSame($expectedClass, $this->heading->getPresentation()['attributes']['class'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function fontWeightProvider(): iterable
    {
        yield 'a normal heading' => ['h1', 'normal', 'sw-heading text-start fw-normal'];
        yield 'a bold paragraph' => ['p', 'bold', 'sw-heading text-start fw-bold'];
        yield 'an unknown weight keeps the weight of the element' => ['h2', '900', 'sw-heading text-start'];
    }

    public function testUnknownAlignmentAddsNoClass(): void
    {
        $this->heading->textAlign = 'justify';

        static::assertSame('sw-heading', $this->heading->getPresentation()['attributes']['class'] ?? null);
    }

    public function testTextColorIsExposedAsCustomProperty(): void
    {
        $this->heading->textColor = 'rgba(24, 149, 255, 0.5)';

        static::assertSame(
            ['class' => 'sw-heading text-start has-heading-color', 'style' => '--sw-heading-color: rgba(24, 149, 255, 0.5); '],
            $this->heading->getPresentation()['attributes'] ?? null,
        );
    }

    #[DataProvider('unsafeCssValueProvider')]
    public function testDropsColorAndMarginThatCouldLeaveTheirDeclaration(string $value): void
    {
        $this->heading->textColor = $value;
        $this->heading->margin = ['lg' => $value];

        static::assertSame(['class' => 'sw-heading text-start'], $this->heading->getPresentation()['attributes'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeCssValueProvider(): iterable
    {
        yield 'a semicolon starting another declaration' => ['red; background: blue'];
        yield 'a quote closing the attribute' => ['red" onclick="alert(1)'];
        yield 'an absolute URL' => ['url(https://example.com/track.png)'];
        yield 'a protocol-relative URL' => ['url(//example.com/track.png)'];
        yield 'an escape sequence' => ['\\3b'];
        yield 'a blank value' => ['   '];
    }

    public function testResolvesEveryBreakpointOfAResponsiveMargin(): void
    {
        $this->heading->margin = ['lg' => '0 0 16px 0', 'sm' => '8px 0', 'xl' => null];

        static::assertSame(
            '--sw-heading-margin-xs: 8px 0; --sw-heading-margin-sm: 8px 0; --sw-heading-margin-md: 0 0 16px 0; '
            . '--sw-heading-margin-lg: 0 0 16px 0; --sw-heading-margin-xl: 0 0 16px 0; --sw-heading-margin-xxl: 0 0 16px 0; ',
            $this->heading->getPresentation()['attributes']['style'] ?? null,
        );
    }

    public function testAppliesAPlainMarginToAllBreakpoints(): void
    {
        $this->heading->margin = 'calc(1rem + 2px) auto';

        static::assertSame(
            '--sw-heading-margin: calc(1rem + 2px) auto; ',
            $this->heading->getPresentation()['attributes']['style'] ?? null,
        );
    }

    public function testKeepsTheStyleAttributeOfTheCaller(): void
    {
        $this->heading->fontSize = 32;

        static::assertSame(
            '--sw-heading-font-size: 32px; outline: 1px solid red;',
            $this->heading->getPresentation('outline: 1px solid red;')['attributes']['style'] ?? null,
        );
    }
}

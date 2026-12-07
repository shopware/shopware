<?php declare(strict_types=1);

namespace Shopware\Storefront\Resources\views\components\Sw\Content;

use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Breakpoint;
use Shopware\Core\Framework\Log\Package;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Renders a plain-text heading whose HTML element is chosen independently of its look.
 *
 * Stored element values are not checked against the declared enums, so every value that reaches markup is
 * checked here: an unknown element falls back to h2, an unknown alignment or font weight adds no class, a breakpoint
 * without a font size of at least one pixel takes the default size, and a color or margin that could leave its CSS
 * declaration is dropped.
 * Only an explicit null font size leaves the size to the semantic element.
 *
 * @internal
 */
#[Package('framework')]
#[AsTwigComponent]
class Heading
{
    private const DEFAULT_SEMANTIC = 'h2';

    // The default matches $h2-font-size of the Shopware default theme.
    // SYNC-WITH: fontSize.properties.lg.default in src/Core/Framework/ContentSystem/Layout/Type/Definitions/content/heading.yaml.
    private const DEFAULT_FONT_SIZE = 28;

    private const SEMANTICS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p'];

    private const TEXT_ALIGN_CLASSES = [
        'start' => 'text-start',
        'center' => 'text-center',
        'end' => 'text-end',
    ];

    private const FONT_WEIGHT_CLASSES = [
        'normal' => 'fw-normal',
        'bold' => 'fw-bold',
    ];

    // WHY: A value inside a style attribute must neither end its declaration nor name another origin.
    private const CSS_VALUE_PATTERN = '/^[#%(),.+\w -]+\z/';

    public ?string $text = null;

    public ?string $semantic = self::DEFAULT_SEMANTIC;

    /**
     * @var array<string, int|null>|int|null
     */
    public array|int|null $fontSize = self::DEFAULT_FONT_SIZE;

    public ?string $fontWeight = 'bold';

    public ?string $textColor = null;

    public ?string $textAlign = 'start';

    /**
     * @var array<string, string|null>|string|null
     */
    public array|string|null $margin = null;

    /**
     * @return array{tag: string, attributes: array{class: string, style?: string}}|null
     */
    public function getPresentation(string $style = ''): ?array
    {
        if ($this->text === null || trim($this->text) === '') {
            return null;
        }

        $classes = [
            'sw-heading',
            self::TEXT_ALIGN_CLASSES[$this->textAlign ?? ''] ?? null,
            self::FONT_WEIGHT_CLASSES[$this->fontWeight ?? ''] ?? null,
        ];

        $variables = $this->marginVariables();
        if ($this->fontSize !== null) {
            $classes[] = 'has-heading-font-size';
            $variables = [...$variables, ...$this->fontSizeVariables($this->fontSize)];
        }

        $color = $this->cssValue($this->textColor);
        if ($color !== null) {
            $classes[] = 'has-heading-color';
            $variables['--sw-heading-color'] = $color;
        }

        $declarations = '';
        foreach ($variables as $name => $value) {
            $declarations .= $name . ': ' . $value . '; ';
        }

        $attributes = ['class' => implode(' ', array_filter($classes))];
        if ($declarations !== '' || $style !== '') {
            $attributes['style'] = $declarations . $style;
        }

        return [
            'tag' => \in_array($this->semantic, self::SEMANTICS, true) ? $this->semantic : self::DEFAULT_SEMANTIC,
            'attributes' => $attributes,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function marginVariables(): array
    {
        if (!\is_array($this->margin)) {
            $margin = $this->cssValue($this->margin);

            return $margin === null ? [] : ['--sw-heading-margin' => $margin];
        }

        $variables = [];
        foreach (Breakpoint::cases() as $breakpoint) {
            $resolved = $breakpoint->resolve($this->margin);
            $margin = \is_string($resolved) ? $this->cssValue($resolved) : null;
            if ($margin !== null) {
                $variables['--sw-heading-margin-' . $breakpoint->value] = $margin;
            }
        }

        return $variables;
    }

    /**
     * @param array<string, int|null>|int $fontSize
     *
     * @return array<string, string>
     */
    private function fontSizeVariables(array|int $fontSize): array
    {
        if (!\is_array($fontSize)) {
            return ['--sw-heading-font-size' => $this->pixels($fontSize)];
        }

        $variables = [];
        foreach (Breakpoint::cases() as $breakpoint) {
            $resolved = $breakpoint->resolve($fontSize);
            $variables['--sw-heading-font-size-' . $breakpoint->value] = $this->pixels(\is_int($resolved) ? $resolved : null);
        }

        return $variables;
    }

    private function pixels(?int $size): string
    {
        return ($size !== null && $size > 0 ? $size : self::DEFAULT_FONT_SIZE) . 'px';
    }

    private function cssValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match(self::CSS_VALUE_PATTERN, $value) === 1 ? $value : null;
    }
}

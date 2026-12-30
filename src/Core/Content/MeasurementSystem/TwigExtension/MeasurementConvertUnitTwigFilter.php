<?php declare(strict_types=1);

namespace Shopware\Core\Content\MeasurementSystem\TwigExtension;

use Shopware\Core\Content\MeasurementSystem\Unit\AbstractMeasurementUnitConverter;
use Shopware\Core\Content\MeasurementSystem\Unit\AbstractMeasurementUnitProvider;
use Shopware\Core\Framework\Adapter\Twig\TwigContextHelper;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

#[Package('inventory')]
class MeasurementConvertUnitTwigFilter extends AbstractExtension
{
    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractMeasurementUnitProvider $unitProvider,
        private readonly AbstractMeasurementUnitConverter $unitConverter
    ) {
    }

    /**
     * @return list<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('sw_convert_unit', $this->convert(...), [
                'is_safe' => ['html'],
                'needs_context' => true,
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $twigContext
     */
    public function convert(array $twigContext, float|string|null $value, string $from = 'mm', ?string $to = null, ?int $precision = null): ?string
    {
        if (!\is_numeric($value)) {
            return $value === null ? null : $value;
        }

        // if the `to` unit is not set, automatically set it to the sales channel configured measurement unit
        $context = TwigContextHelper::getSalesChannelContext($twigContext);
        if ($to === null && $context instanceof SalesChannelContext) {
            $type = $this->unitProvider->getUnitInfo($from)->type;

            $to = $context->getMeasurementSystem()->getUnit($type);
        }

        if ($to === null) {
            return \sprintf('%s %s', $value, $from);
        }

        $value = (float) $value;

        $converted = $this->unitConverter->convert($value, $from, $to, $precision);

        if (!$context instanceof SalesChannelContext) {
            return \sprintf('%s %s', $converted->value, $converted->unit);
        }

        if ($precision === null && $from !== $to) {
            $precision = $this->unitProvider->getUnitInfo($to)->precision;
        }

        return \sprintf('%s %s', $this->formatNumber($converted->value, $context, $precision), $converted->unit);
    }

    private function formatNumber(float $value, SalesChannelContext $context, ?int $precision): string
    {
        try {
            $formatter = new \NumberFormatter($context->getLanguageInfo()->localeCode, \NumberFormatter::DECIMAL);
        } catch (\ValueError) {
            return (string) $value;
        }

        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $precision === null ? \PHP_FLOAT_DIG : max(0, $precision));

        $formatted = $formatter->format($value);

        return $formatted === false ? (string) $value : $formatted;
    }
}

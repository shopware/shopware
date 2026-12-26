<?php declare(strict_types=1);

namespace Shopware\Storefront\Theme;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Theme\Event\ThemeCompilerEnrichScssVariablesEvent;
use Shopware\Storefront\Theme\Validator\SCSSValidator;
use Symfony\Component\Asset\Package as AssetPackage;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Builds the SCSS variables of a theme from its config.
 *
 * The theme compilation prepends them to the styles in memory. `theme:dump` writes them to
 * `var/theme-variables.scss` and `var/theme-variables/<themeId>.scss`, where the Storefront hot mode reads them.
 * Until 6.8, and afterwards in debug mode, the theme compilation writes them there as well.
 *
 * @internal
 */
#[Package('discovery')]
class ThemeScssVariablesDumper
{
    /**
     * @var array<string, AssetPackage>
     */
    private readonly array $packages;

    /**
     * @param iterable<string, AssetPackage> $packages
     * @param array<int, string> $customAllowedRegex
     */
    public function __construct(
        private readonly FilesystemOperator $tempFilesystem,
        private readonly AbstractScssCompiler $scssCompiler,
        private readonly EventDispatcherInterface $eventDispatcher,
        iterable $packages,
        private readonly array $customAllowedRegex = [],
        private readonly bool $validate = false,
    ) {
        $this->packages = \is_array($packages) ? $packages : iterator_to_array($packages);
    }

    /**
     * @param array{
     *     fields?: array<string, array{
     *         value?: array<mixed>|bool|float|int|string|null,
     *         scss?: bool|null,
     *         type?: string|null,
     *         ...<string, mixed>
     *     }>,
     *     ...<string, mixed>
     * } $config
     */
    public function build(array $config, string $themeId, string $salesChannelId, Context $context): string
    {
        $variables = [
            'theme-id' => $themeId,
        ];

        foreach ($config['fields'] ?? [] as $key => $data) {
            if (
                !\is_array($data)
                || (\array_key_exists('scss', $data) && $data['scss'] === false)
                || !isset($data['type'])
            ) {
                continue;
            }

            if ($this->validate) {
                $data['value'] = SCSSValidator::validate($this->scssCompiler, $data, $this->customAllowedRegex, true);
            }

            if (!\array_key_exists('value', $data)) {
                // If a variable does not exist, it should still be written with a null value.
                $variables[$key] = null;
                continue;
            }

            if (
                \in_array($data['type'], ['media', 'textarea', 'url'], true)
                && \is_string($data['value'])
                && !\str_starts_with($data['value'], '\'')
                && !\str_ends_with($data['value'], '\'')
            ) {
                $variables[$key] = '\'' . $data['value'] . '\'';
            } elseif ($data['type'] === 'switch' || $data['type'] === 'checkbox') {
                $variables[$key] = (int) $data['value'];
            } elseif (!\is_array($data['value'])) {
                $variables[$key] = (string) $data['value'];
            }
        }

        foreach ($this->packages as $key => $package) {
            $variables[\sprintf('sw-asset-%s-url', $key)] = \sprintf('\'%s\'', $package->getUrl(''));
        }

        $themeVariablesEvent = new ThemeCompilerEnrichScssVariablesEvent(
            $variables,
            $salesChannelId,
            $context
        );

        $this->eventDispatcher->dispatch($themeVariablesEvent);

        return str_replace(
            ['#class#', '#variables#'],
            [self::class, implode(\PHP_EOL, $this->formatVariables($themeVariablesEvent->getVariables()))],
            $this->getVariableDumpTemplate()
        );
    }

    /**
     * Writes the variables to the files the Storefront hot mode reads.
     *
     * @param array{
     *     fields?: array<string, array{
     *         value?: array<mixed>|bool|float|int|string|null,
     *         scss?: bool|null,
     *         type?: string|null,
     *         ...<string, mixed>
     *     }>,
     *     ...<string, mixed>
     * } $config
     *
     * @throws FilesystemException
     */
    public function dump(array $config, string $themeId, string $salesChannelId, Context $context): string
    {
        return $this->write($themeId, $this->build($config, $themeId, $salesChannelId, $context));
    }

    /**
     * Writes variables built by `build()` to the files the Storefront hot mode reads.
     *
     * @throws FilesystemException
     */
    public function write(string $themeId, string $variables): string
    {
        $path = 'theme-variables/' . $themeId . '.scss';
        $this->tempFilesystem->write($path, $variables);
        // Fallback the hot mode uses when no file exists for its theme
        $this->tempFilesystem->write('theme-variables.scss', $variables);

        return $path;
    }

    /**
     * Creates the strings that will be written to the SCSS file.
     * If variables have no or nullish value they will be written as "null" in SCSS.
     *
     * @param array<string, string|int|null> $variables
     *
     * @return array<string>
     */
    private function formatVariables(array $variables): array
    {
        return array_map(static fn ($value, $key): string => \sprintf(
            '$%s: %s;',
            $key,
            isset($value) && $value !== '' ? $value : 'null'
        ), $variables, array_keys($variables));
    }

    private function getVariableDumpTemplate(): string
    {
        return <<<PHP_EOL
// ATTENTION! This file is auto generated by the #class# and should not be edited.

#variables#

PHP_EOL;
    }
}

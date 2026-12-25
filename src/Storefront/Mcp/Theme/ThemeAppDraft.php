<?php declare(strict_types=1);

namespace Shopware\Storefront\Mcp\Theme;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Util\Json;

/**
 * @internal
 */
#[Package('discovery')]
final readonly class ThemeAppDraft
{
    /**
     * @param array<mixed> $templates
     */
    public function __construct(
        public string $label,
        public string $stylesheet,
        public array $templates,
        public string $primaryColor = '',
        public string $version = '1.0.0',
    ) {
    }

    public function error(): ?string
    {
        if (!mb_check_encoding($this->label, 'UTF-8') || trim($this->label) === '' || mb_strlen($this->label) > 80 || preg_match('/[[:cntrl:]]/u', $this->label)) {
            return 'Use a single-line theme name of 1 to 80 characters.';
        }

        if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}$/D', $this->version)) {
            return 'Use a numeric major.minor.patch version.';
        }

        if (!mb_check_encoding($this->stylesheet, 'UTF-8')) {
            return 'Use UTF-8 for the stylesheet.';
        }

        if ($this->primaryColor !== '' && !preg_match('/^#[a-f0-9]{6}$/iD', $this->primaryColor)) {
            return 'Enter a six-digit hex brand color, for example #12685b.';
        }

        if ($this->stylesheet === '' && $this->templates === [] && $this->primaryColor === '') {
            return 'Supply a stylesheet, a template or a brand color.';
        }

        if (!array_is_list($this->templates) || \count($this->templates) > 32) {
            return 'Supply a list of up to 32 Storefront templates.';
        }

        $paths = [];
        $size = \strlen($this->stylesheet);
        foreach ($this->templates as $template) {
            if (!\is_array($template)) {
                return 'Each template must contain a path and source.';
            }

            $path = $template['path'] ?? null;
            $source = $template['source'] ?? null;
            if (!\is_string($path) || \strlen($path) > 240 || !preg_match('~^storefront/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.html\.twig$~D', $path)) {
                return 'Use a relative path such as storefront/layout/header/header.html.twig for each template.';
            }
            if (!\is_string($source) || !mb_check_encoding($source, 'UTF-8') || trim($source) === '' || isset($paths[strtolower($path)])) {
                return 'Each template needs source text and a unique path: ' . $path;
            }
            if ($this->stylesheet !== '' && strtolower($path) === 'storefront/layout/meta.html.twig') {
                return 'The supplied stylesheet uses storefront/layout/meta.html.twig. Include your own stylesheet link when overriding that template.';
            }
            $paths[strtolower($path)] = true;
            $size += \strlen($source);
        }
        if ($size > 262144) {
            return 'The combined Twig and CSS source exceeds 256 KiB.';
        }

        return null;
    }

    public function technicalName(): string
    {
        return 'McpTheme' . substr(Hasher::hash($this->label, 'sha256'), 0, 24);
    }

    /**
     * @return array<string, string>
     */
    public function files(): array
    {
        $name = $this->technicalName();
        $label = htmlspecialchars($this->label, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');

        $theme = [
            'name' => $this->label,
            'author' => 'Shopware merchant',
            'views' => ['@Storefront', '@Plugins', '@' . $name],
            'style' => ['@Storefront'],
            'script' => ['@Storefront'],
            'asset' => ['@Storefront'],
            'configInheritance' => ['@Storefront'],
        ];
        if ($this->primaryColor !== '') {
            $theme['config'] = ['fields' => ['sw-color-brand-primary' => ['value' => $this->primaryColor]]];
        }
        $files = [
            'manifest.xml' => <<<XML
                <?xml version="1.0" encoding="UTF-8"?>
                <manifest xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="https://raw.githubusercontent.com/shopware/shopware/trunk/src/Core/Framework/App/Manifest/Schema/manifest-3.0.xsd">
                    <meta>
                        <name>{$name}</name>
                        <label>{$label}</label>
                        <description>{$label}</description>
                        <author>Shopware merchant</author>
                        <version>{$this->version}</version>
                        <copyright>Shopware merchant</copyright>
                        <license>proprietary</license>
                    </meta>
                </manifest>
                XML,
        ];
        if ($this->stylesheet !== '') {
            $theme['asset'][] = 'app/storefront/src/assets';
            $files['Resources/app/storefront/src/assets/theme-design.css'] = $this->stylesheet;
            // The query string refreshes cached styles. A hashed file name would break cached pages, because theme compilation deletes the previous file.
            $fingerprint = Hasher::hash($this->stylesheet);
            $files['Resources/views/storefront/layout/meta.html.twig'] = <<<TWIG
                {% sw_extends '@Storefront/storefront/layout/meta.html.twig' %}
                {% block layout_head_stylesheet %}
                    {{ parent() }}
                    <link rel="stylesheet" href="{{ asset('assets/theme-design.css?v={$fingerprint}', 'theme') }}">
                {% endblock %}
                TWIG;
        }
        $files['Resources/theme.json'] = Json::encode($theme);
        foreach ($this->templates as $template) {
            $files['Resources/views/' . $template['path']] = $template['source'];
        }
        ksort($files);

        return $files;
    }
}

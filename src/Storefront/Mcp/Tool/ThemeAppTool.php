<?php declare(strict_types=1);

namespace Shopware\Storefront\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
#[McpTool(name: 'shopware-theme-app', description: 'Export a private Storefront theme ZIP as base64 for human review and upload in Administration. Include the downloadable ZIP in your response. The app contains trusted Storefront code. Review all files before installation. Keep the same label and increment the version for updates.', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
#[McpToolGroup('theme')]
#[McpToolRequires('theme:read')]
final class ThemeAppTool extends McpToolResponse
{
    public function __construct(
        private readonly McpContextProvider $contextProvider,
        private readonly Filesystem $filesystem,
    ) {
    }

    /**
     * @param array<mixed> $templates
     */
    public function __invoke(
        #[Schema(description: 'Display name of the new theme.')]
        string $label,
        #[Schema(description: 'Browser CSS served as a static asset after the standard styles. Supply CSS nesting or media queries for responsive layouts.')]
        string $stylesheet = '',
        #[Schema(description: 'Storefront Twig overrides or new partials. Extend existing templates using sw_extends. Use relative storefront/ paths.', type: 'array', items: ['type' => 'object', 'properties' => ['path' => ['type' => 'string'], 'source' => ['type' => 'string']], 'required' => ['path', 'source'], 'additionalProperties' => false], maxItems: 32)]
        array $templates = [],
        #[Schema(description: 'Optional six-digit hex brand color including #.')]
        string $primaryColor = '',
        #[Schema(description: 'App version in major.minor.patch format. Increment it when uploading an update.')]
        string $version = '1.0.0',
    ): McpToolResult {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), 'theme:read')) {
            return $error;
        }

        $draft = new ThemeAppDraft($label, $stylesheet, $templates, strtolower($primaryColor), $version);
        if (($message = $draft->error()) !== null) {
            return $this->errorResult($message, McpToolError::INVALID_ARGUMENTS);
        }

        $name = $draft->technicalName();
        $files = $draft->files();
        $temporary = $this->filesystem->tempnam(sys_get_temp_dir(), 'theme-export-');
        try {
            $zip = new \ZipArchive();
            if ($zip->open($temporary, \ZipArchive::OVERWRITE) !== true) {
                return $this->errorResult('Could not create the theme archive.');
            }
            foreach ($files as $path => $contents) {
                if (!$zip->addFromString($name . '/' . $path, $contents)) {
                    $zip->close();

                    return $this->errorResult('Could not add a file to the theme archive.');
                }
            }
            if (!$zip->close()) {
                return $this->errorResult('Could not finish the theme archive.');
            }

            return $this->successResult([
                'filename' => $name . '-' . $version . '.zip',
                'mimeType' => 'application/zip',
                'files' => array_keys($files),
                'base64' => base64_encode($this->filesystem->readFile($temporary)),
            ]);
        } finally {
            $this->filesystem->remove($temporary);
        }
    }
}

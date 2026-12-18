<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Content\Media\Upload\MediaUploadParameters;
use Shopware\Core\Content\Media\Upload\MediaUploadService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-media-upload',
    title: 'Media Upload',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: true),
    description: 'Upload any image or file — including product cover images — to Shopware\'s media library from a URL. url is the only required parameter; productId, fileName, and mediaFolderId are all optional. Call this tool immediately with just the URL whenever the user asks to upload, import, or add an image. Returns the new mediaId.'
)]
#[McpToolGroup('media', description: 'Upload images and other files from a URL into the media library, for example a product cover image. Enable it when a task adds or imports a file.')]
#[McpToolRequires('media:create')]
#[McpToolRequires('product:update')]
class MediaUploadTool extends McpToolResponse
{
    /**
     * @internal
     */
    public function __construct(
        private readonly MediaUploadService $mediaUploadService,
        private readonly McpContextProvider $contextProvider,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpToolErrorMapper $errorMapper,
    ) {
    }

    public function __invoke(
        string $url,
        string $fileName = '',
        string $mediaFolderId = '',
        string $productId = '',
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        $requiredPrivileges = ['media:create'];
        if ($productId !== '') {
            $requiredPrivileges[] = 'product:update';
        }

        if ($error = $this->requirePrivilegeResult($context, ...$requiredPrivileges)) {
            return $error;
        }

        $params = new MediaUploadParameters(
            mediaFolderId: $mediaFolderId !== '' ? $mediaFolderId : null,
            fileName: $fileName !== '' ? $fileName : null,
        );

        try {
            $mediaId = $this->mediaUploadService->uploadFromURL($url, $context, $params);
        } catch (\Throwable $e) {
            return $this->failure('Upload failed: ', $e);
        }

        $result = ['mediaId' => $mediaId];

        if ($productId !== '') {
            try {
                $this->assignToProduct($mediaId, $productId, $context);
                $result['productId'] = $productId;
                $result['assignedAsCover'] = true;
            } catch (\Throwable $e) {
                return $this->failure('Media uploaded (ID: ' . $mediaId . ') but product assignment failed: ', $e);
            }
        }

        return $this->successResult($result);
    }

    /**
     * The coded error of the exception, with the step that failed in front of its message. The raw message
     * of the exception is not sent, see {@see McpToolErrorMapper}.
     */
    private function failure(string $step, \Throwable $e): McpToolResult
    {
        $error = $this->errorMapper->map($e, 'shopware-media-upload');

        return new McpToolResult(error: new McpToolError($step . $error->message, $error->code, $error->details, $error->pointer, $error->recordIndex));
    }

    private function assignToProduct(string $mediaId, string $productId, Context $context): void
    {
        $productMediaId = Uuid::randomHex();

        $this->registry->getRepository('product')->upsert([
            [
                'id' => $productId,
                'media' => [
                    [
                        'id' => $productMediaId,
                        'mediaId' => $mediaId,
                    ],
                ],
                'coverId' => $productMediaId,
            ],
        ], $context);
    }
}

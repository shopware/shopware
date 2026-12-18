<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Media\Upload\MediaUploadService;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Tool\MediaUploadTool;
use Shopware\Core\Framework\ShopwareHttpException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MediaUploadTool::class)]
class MediaUploadToolTest extends TestCase
{
    public function testUploadFromUrlReturnsMediaId(): void
    {
        $mediaId = 'generated-media-id';

        $uploadService = $this->createMock(MediaUploadService::class);
        $uploadService->expects($this->once())
            ->method('uploadFromURL')
            ->willReturn($mediaId);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['media:create']));

        $registry = static::createStub(DefinitionInstanceRegistry::class);

        $tool = new MediaUploadTool($uploadService, $contextProvider, $registry, new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class)));
        $output = $tool('https://example.com/image.jpg');

        static::assertFalse($output->isError());
        static::assertSame($mediaId, $output->data['mediaId']);
    }

    public function testUploadWithProductAssignment(): void
    {
        $mediaId = 'generated-media-id';
        $productId = 'product-id';

        $uploadService = static::createStub(MediaUploadService::class);
        $uploadService->method('uploadFromURL')->willReturn($mediaId);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['media:create', 'product:update']));

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert');

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        $tool = new MediaUploadTool($uploadService, $contextProvider, $registry, new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class)));
        $output = $tool('https://example.com/image.jpg', productId: $productId);

        static::assertFalse($output->isError());
        static::assertSame($mediaId, $output->data['mediaId']);
        static::assertSame($productId, $output->data['productId']);
        static::assertTrue($output->data['assignedAsCover']);
    }

    public function testUploadExceptionReturnsError(): void
    {
        $uploadService = static::createStub(MediaUploadService::class);
        $uploadService->method('uploadFromURL')->willThrowException(new class('Download failed') extends ShopwareHttpException {
            public function getErrorCode(): string
            {
                return 'TEST__DOWNLOAD_FAILED';
            }

            public function getStatusCode(): int
            {
                return Response::HTTP_BAD_REQUEST;
            }
        });

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['media:create']));

        $tool = new MediaUploadTool($uploadService, $contextProvider, static::createStub(DefinitionInstanceRegistry::class), new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class)));
        $output = $tool('https://example.com/broken.jpg');

        static::assertTrue($output->isError());
        static::assertStringContainsString('Upload failed', $output->error->message);
        static::assertStringContainsString('Download failed', $output->error->message);
        static::assertSame(McpToolError::TOOL_ERROR, $output->error->code);
    }

    public function testAnUnexpectedUploadExceptionKeepsTheStepButNotTheMessage(): void
    {
        $uploadService = static::createStub(MediaUploadService::class);
        $uploadService->method('uploadFromURL')->willThrowException(new \RuntimeException('SQLSTATE[HY000]: secret'));

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['media:create']));

        $tool = new MediaUploadTool($uploadService, $contextProvider, static::createStub(DefinitionInstanceRegistry::class), new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class)));
        $output = $tool('https://example.com/broken.jpg');

        static::assertTrue($output->isError());
        static::assertSame(McpToolError::INTERNAL_ERROR, $output->error->code);
        static::assertStringStartsWith('Upload failed: ', $output->error->message);
        static::assertStringNotContainsString('secret', $output->error->message);
    }

    public function testProductAssignmentExceptionReturnsError(): void
    {
        $mediaId = 'generated-media-id';

        $uploadService = static::createStub(MediaUploadService::class);
        $uploadService->method('uploadFromURL')->willReturn($mediaId);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['media:create', 'product:update']));

        $repository = static::createStub(EntityRepository::class);
        $repository->method('upsert')->willThrowException(new \RuntimeException('SQL: product not found'));

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        $tool = new MediaUploadTool($uploadService, $contextProvider, $registry, new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class)));
        $output = $tool('https://example.com/image.jpg', productId: 'bad-product');

        static::assertTrue($output->isError());
        static::assertStringContainsString('product assignment failed', $output->error->message);
        static::assertStringContainsString($mediaId, $output->error->message);
        static::assertSame(McpToolError::INTERNAL_ERROR, $output->error->code);
        static::assertStringNotContainsString('SQL', $output->error->message);
    }

    public function testMissingAclReturnsError(): void
    {
        $uploadService = static::createStub(MediaUploadService::class);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext([]));

        $registry = static::createStub(DefinitionInstanceRegistry::class);

        $tool = new MediaUploadTool($uploadService, $contextProvider, $registry, new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class)));
        $output = $tool('https://example.com/image.jpg');

        static::assertTrue($output->isError());
    }

    /**
     * @param list<string> $privileges
     */
    private function createAdminContext(array $privileges): Context
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions($privileges);

        return new Context($source);
    }
}

<?php declare(strict_types=1);

namespace Shopware\Storefront\Controller;

use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves caption files of videos from the shop's own origin.
 * Browsers skip a caption track from another origin, like a CDN, unless the video opts into CORS.
 *
 * @internal
 */
#[Package('discovery')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class VideoCaptionController extends StorefrontController
{
    /**
     * @internal
     */
    public function __construct(
        private readonly VideoCaptionService $videoCaptionService,
        private readonly MediaService $mediaService,
    ) {
    }

    #[Route(
        path: '/video-caption/{videoId}/{mediaId}',
        name: 'frontend.video.caption',
        requirements: ['videoId' => '[0-9a-f]{32}', 'mediaId' => '[0-9a-f]{32}'],
        options: ['seo' => false],
        methods: [Request::METHOD_GET]
    )]
    public function captionFile(string $videoId, string $mediaId, Request $request, Context $context): Response
    {
        $file = $this->videoCaptionService->getLinkedCaptionFile($videoId, $mediaId, $context);

        $response = new Response(null, Response::HTTP_OK, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
        $response->setEtag(Hasher::hash([
            $file->getId(),
            $file->getPath(),
            $file->getFileSize(),
            $file->getUploadedAt()?->getTimestamp(),
        ]));

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setContent($context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $scopedContext): string => $this->mediaService->loadFile($mediaId, $scopedContext),
        ));
    }
}

<?php declare(strict_types=1);

namespace Shopware\Storefront\Controller;

use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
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
        path: '/video-caption/{mediaId}',
        name: 'frontend.video.caption',
        requirements: ['mediaId' => '[0-9a-f]{32}'],
        options: ['seo' => false],
        methods: [Request::METHOD_GET]
    )]
    public function captionFile(string $mediaId, Context $context): Response
    {
        $this->videoCaptionService->assertLinkedCaptionFile($mediaId, $context);

        $text = $context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $scopedContext): string => $this->mediaService->loadFile($mediaId, $scopedContext),
        );

        return new Response($text, Response::HTTP_OK, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}

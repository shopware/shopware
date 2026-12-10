<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Api;

use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Service\VideoCaptionFileConverter;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('discovery')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class MediaVideoCaptionController extends AbstractController
{
    private const PARAMETER = 'captions';

    private const LANGUAGE_PATTERN = '/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/D';

    private const MAX_LABEL_LENGTH = 255;

    public function __construct(
        private readonly VideoCaptionService $videoCaptionService,
        private readonly MediaService $mediaService,
        private readonly VideoCaptionFileConverter $captionFileConverter,
    ) {
    }

    #[Route(
        path: '/api/_action/media/{mediaId}/convert-caption-file',
        name: 'api.action.media.convert_caption_file',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['media:read', 'media:create']],
        methods: [Request::METHOD_POST]
    )]
    public function convertCaptionFile(string $mediaId, Context $context): JsonResponse
    {
        return new JsonResponse(['mediaId' => $this->captionFileConverter->convertToWebVtt($mediaId, $context)]);
    }

    /**
     * Serves the text of a caption file from the API origin, so the Administration can read it even when media is
     * delivered from another origin without CORS headers.
     */
    #[Route(
        path: '/api/_action/media/{mediaId}/video-caption-file',
        name: 'api.action.media.get_video_caption_file',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['media:read']],
        methods: [Request::METHOD_GET]
    )]
    public function getVideoCaptionFile(string $mediaId, Context $context): Response
    {
        $this->videoCaptionService->assertReadableCaptionFile($mediaId, $context);

        return new Response(
            $this->mediaService->loadFile($mediaId, $context),
            Response::HTTP_OK,
            ['Content-Type' => 'text/vtt; charset=utf-8', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    #[Route(
        path: '/api/_action/media/{mediaId}/video-captions',
        name: 'api.action.media.set_video_captions',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['media.editor']],
        methods: [Request::METHOD_POST]
    )]
    public function assignVideoCaptions(string $mediaId, Request $request, Context $context): JsonResponse
    {
        if (!$request->request->has(self::PARAMETER)) {
            throw MediaException::invalidRequestParameter(self::PARAMETER);
        }

        try {
            $payload = $request->request->all(self::PARAMETER);
        } catch (BadRequestException) {
            throw MediaException::invalidRequestParameter(self::PARAMETER);
        }

        $captions = new VideoCaptionCollection();

        foreach ($payload as $caption) {
            $captions->add($this->createCaption($caption));
        }

        $this->videoCaptionService->assignCaptionsToVideo($mediaId, $captions, $context);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    private function createCaption(mixed $caption): VideoCaption
    {
        if (!\is_array($caption)) {
            throw MediaException::invalidRequestParameter(self::PARAMETER);
        }

        $captionMediaId = $caption['mediaId'] ?? null;
        $language = $caption['language'] ?? null;
        $label = $caption['label'] ?? null;
        $default = $caption['default'] ?? false;

        if (!\is_string($captionMediaId) || !Uuid::isValid($captionMediaId)) {
            throw MediaException::invalidRequestParameter(self::PARAMETER . '.mediaId');
        }

        if (!\is_string($language) || preg_match(self::LANGUAGE_PATTERN, $language) !== 1) {
            throw MediaException::invalidRequestParameter(self::PARAMETER . '.language');
        }

        if ($label !== null && (!\is_string($label) || mb_strlen($label) > self::MAX_LABEL_LENGTH)) {
            throw MediaException::invalidRequestParameter(self::PARAMETER . '.label');
        }

        if (!\is_bool($default)) {
            throw MediaException::invalidRequestParameter(self::PARAMETER . '.default');
        }

        $label = $label === null ? '' : trim($label);

        return new VideoCaption(
            mediaId: $captionMediaId,
            language: $language,
            label: $label === '' ? null : $label,
            default: $default,
        );
    }
}

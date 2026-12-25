<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media;

use Shopware\Core\Content\Media\Exception\IllegalFileNameException;
use Shopware\Core\Content\Media\Util\PathHelper;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Symfony\Component\HttpFoundation\Response;

#[Package('discovery')]
class MediaException extends HttpException
{
    public const MEDIA_INVALID_CONTENT_LENGTH = 'CONTENT__MEDIA_INVALID_CONTENT_LENGTH';
    public const MEDIA_INVALID_URL = 'CONTENT__MEDIA_INVALID_URL';
    public const MEDIA_INVALID_URL_GENERATOR_PARAMETER = 'CONTENT__MEDIA_INVALID_URL_GENERATOR_PARAMETER';
    public const MEDIA_ILLEGAL_URL = 'CONTENT__MEDIA_ILLEGAL_URL';
    public const MEDIA_DISABLE_URL_UPLOAD_FEATURE = 'CONTENT__MEDIA_DISABLE_URL_UPLOAD_FEATURE';
    public const MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_READ = 'CONTENT__MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_READ';
    public const MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_WRITE = 'CONTENT__MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_WRITE';
    public const MEDIA_CANNOT_COPY_MEDIA = 'CONTENT__MEDIA_CANNOT_COPY_MEDIA';
    public const MEDIA_FILE_SIZE_LIMIT_EXCEEDED = 'CONTENT__MEDIA_FILE_SIZE_LIMIT_EXCEEDED';
    public const MEDIA_MISSING_FILE_EXTENSION = 'CONTENT__MEDIA_MISSING_FILE_EXTENSION';
    public const MEDIA_ILLEGAL_FILE_NAME = 'CONTENT__MEDIA_ILLEGAL_FILE_NAME';
    public const MEDIA_EMPTY_FILE = 'CONTENT__MEDIA_EMPTY_FILE';
    public const MEDIA_INVALID_FILE = 'CONTENT__MEDIA_INVALID_FILE';
    public const MEDIA_EMPTY_FILE_NAME = 'CONTENT__MEDIA_EMPTY_FILE_NAME';
    public const MEDIA_EMPTY_PATH = 'CONTENT__MEDIA_EMPTY_PATH';
    public const MEDIA_ILLEGAL_PATH = 'CONTENT__MEDIA_ILLEGAL_PATH';
    public const MEDIA_INVALID_THUMBNAIL_ID = 'CONTENT__MEDIA_INVALID_THUMBNAIL_ID';
    public const MEDIA_INVALID_THUMBNAIL_DATA = 'CONTENT__MEDIA_INVALID_THUMBNAIL_DATA';
    public const MEDIA_INVALID_DIMENSION = 'CONTENT__MEDIA_INVALID_DIMENSION';
    public const MEDIA_EXTERNAL_MEDIA_REQUIRED = 'CONTENT__MEDIA_EXTERNAL_MEDIA_REQUIRED';
    /**
     * @internal tag:v6.8.0 - Will be removed once $context is required in event constructors
     */
    public const INVALID_EVENT_DATA = 'CONTENT__MEDIA_INVALID_EVENT_DATA';

    public const MEDIA_FOLDER_NOT_FOUND = 'CONTENT__MEDIA_FOLDER_NOT_FOUND';
    public const MEDIA_FOLDER_NAME_NOT_FOUND = 'CONTENT__MEDIA_FOLDER_NAME_NOT_FOUND';
    public const MEDIA_DEFAULT_FOLDER_ENTITY_NOT_FOUND = 'CONTENT__MEDIA_DEFAULT_FOLDER_ENTITY_NOT_FOUND';
    public const MEDIA_FILE_TYPE_NOT_SUPPORTED = 'CONTENT__MEDIA_FILE_TYPE_NOT_SUPPORTED';
    public const MEDIA_COULD_NOT_RENAME_FILE = 'CONTENT__MEDIA_COULD_NOT_RENAME_FILE';
    public const MEDIA_EMPTY_ID = 'CONTENT__MEDIA_EMPTY_ID';
    public const MEDIA_INVALID_BATCH_SIZE = 'CONTENT__MEDIA_INVALID_BATCH_SIZE';
    public const MEDIA_THUMBNAIL_ASSOCIATION_NOT_LOADED = 'CONTENT__MEDIA_THUMBNAIL_ASSOCIATION_NOT_LOADED';
    public const MEDIA_TYPE_NOT_LOADED = 'CONTENT__MEDIA_TYPE_NOT_LOADED';
    public const MEDIA_FILE_NOT_SUPPORTED_FOR_THUMBNAIL = 'CONTENT__MEDIA_FILE_NOT_SUPPORTED_FOR_THUMBNAIL';
    public const MEDIA_THUMBNAIL_NOT_SAVED = 'CONTENT__MEDIA_THUMBNAIL_NOT_SAVED';
    public const MEDIA_CANNOT_CREATE_IMAGE_HANDLE = 'CONTENT__MEDIA_CANNOT_CREATE_IMAGE_HANDLE';
    public const MEDIA_CONTAINS_NO_THUMBNAILS = 'CONTENT__MEDIA_CONTAINS_NO_THUMBNAILS';
    public const MEDIA_STRATEGY_NOT_FOUND = 'CONTENT__MEDIA_STRATEGY_NOT_FOUND';
    public const MEDIA_INVALID_FILE_SYSTEM_VISIBILITY = 'CONTENT__MEDIA_INVALID_FILE_SYSTEM_VISIBILITY';
    public const MEDIA_FILE_IS_NOT_INSTANCE_OF_FILE_SYSTEM = 'CONTENT__MEDIA_FILE_IS_NOT_INSTANCE_OF_FILE_SYSTEM';
    public const MEDIA_MISSING_URL_PARAMETER = 'CONTENT__MEDIA_MISSING_URL_PARAMETER';
    public const MEDIA_CANNOT_CREATE_TEMP_FILE = 'CONTENT__MEDIA_CANNOT_CREATE_TEMP_FILE';
    public const MEDIA_FILE_NOT_FOUND = 'CONTENT__MEDIA_FILE_NOT_FOUND';
    public const MEDIA_MISSING_FILE = 'CONTENT__MEDIA_MISSING_FILE';
    public const MEDIA_NOT_FOUND = 'CONTENT__MEDIA_NOT_FOUND';
    public const MEDIA_DUPLICATED_FILE_NAME = 'CONTENT__MEDIA_DUPLICATED_FILE_NAME';

    public const MEDIA_FILE_NAME_IS_TOO_LONG = 'CONTENT__MEDIA_FILE_NAME_IS_TOO_LONG';
    public const MEDIA_REVERSE_PROXY_CANNOT_BAN_URL = 'MEDIA_REVERSE_PROXY__CANNOT_BAN_URL';
    public const MEDIA_INVALID_MIME_TYPE = 'CONTENT__MEDIA_INVALID_MIME_TYPE';

    public const MEDIA_THUMBNAIL_GENERATION_DISABLED = 'CONTENT__MEDIA_THUMBNAIL_GENERATION_DISABLED';
    public const MEDIA_UNKNOWN_LOCATION_TYPE = 'CONTENT__MEDIA_UNKNOWN_LOCATION_TYPE';
    public const CONTENT_MEDIA_NO_FORM_DATA_FIELD_PROVIDED = 'CONTENT__MEDIA_NO_FORM_DATA_FIELD_PROVIDED';
    public const CONTENT_MEDIA_NO_MIME_TYPE_PROVIDED = 'CONTENT__MEDIA_NO_MIME_TYPE_PROVIDED';
    public const MEDIA_INVALID_REQUEST_PARAMETER = 'CONTENT__MEDIA_INVALID_REQUEST_PARAMETER';
    public const MEDIA_PRESIGNED_UPLOAD_DISABLED = 'CONTENT__MEDIA_PRESIGNED_UPLOAD_DISABLED';
    public const MEDIA_PRESIGNED_UPLOAD_NOT_SUPPORTED = 'CONTENT__MEDIA_PRESIGNED_UPLOAD_NOT_SUPPORTED';
    public const MEDIA_PRESIGNED_UPLOAD_INVALID_CONFIGURATION = 'CONTENT__MEDIA_PRESIGNED_UPLOAD_INVALID_CONFIGURATION';
    public const MEDIA_PRESIGNED_UPLOAD_FAILED = 'CONTENT__MEDIA_PRESIGNED_UPLOAD_FAILED';
    public const MEDIA_PRESIGNED_UPLOAD_FINALIZE_FAILED = 'CONTENT__MEDIA_PRESIGNED_UPLOAD_FINALIZE_FAILED';
    public const MEDIA_VIDEO_CAPTION_ALREADY_LINKED = 'CONTENT__MEDIA_VIDEO_CAPTION_ALREADY_LINKED';
    public const MEDIA_VIDEO_CAPTION_DUPLICATE_LANGUAGE = 'CONTENT__MEDIA_VIDEO_CAPTION_DUPLICATE_LANGUAGE';
    public const MEDIA_INVALID_GENERATED_FILE_NAME = 'CONTENT__MEDIA_INVALID_GENERATED_FILE_NAME';

    /**
     * @internal tag:v6.8.0 - Will be removed once $context is required in event constructors
     */
    public static function invalidEventData(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_EVENT_DATA,
            $message
        );
    }

    public static function cannotBanRequest(string $url, string $error, ?\Throwable $e = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_REVERSE_PROXY_CANNOT_BAN_URL,
            'BAN request failed to {{ url }} failed with error: {{ error }}',
            ['url' => $url, 'error' => $error],
            $e
        );
    }

    public static function invalidContentLength(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_CONTENT_LENGTH,
            'Expected content-length did not match actual size.'
        );
    }

    public static function invalidUrl(string $url): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_URL,
            'Provided URL "{{ url }}" is invalid.',
            ['url' => PathHelper::stripCredentials($url)]
        );
    }

    public static function illegalUrl(string $url): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_ILLEGAL_URL,
            'Provided URL "{{ url }}" is not allowed.',
            ['url' => PathHelper::stripCredentials($url)]
        );
    }

    public static function disableUrlUploadFeature(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_DISABLE_URL_UPLOAD_FEATURE,
            'The feature to upload a media via URL is disabled.'
        );
    }

    public static function cannotOpenSourceStreamToRead(string $url): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_READ,
            'Cannot open source stream to read from {{ url }}.',
            ['url' => PathHelper::stripCredentials($url)]
        );
    }

    public static function cannotOpenSourceStreamToWrite(string $fileName): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_WRITE,
            'Cannot open source stream to write upload data: {{ fileName }}.',
            ['fileName' => $fileName]
        );
    }

    public static function cannotCopyMedia(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_CANNOT_COPY_MEDIA,
            'Error while copying media from source.'
        );
    }

    public static function fileSizeLimitExceeded(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_FILE_SIZE_LIMIT_EXCEEDED,
            'Source file exceeds maximum file size limit.'
        );
    }

    public static function missingFileExtension(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_MISSING_FILE_EXTENSION,
            'No file extension provided. Please use the "extension" query parameter to specify the extension of the uploaded file.'
        );
    }

    public static function illegalFileName(string $filename, string $cause): self
    {
        return new IllegalFileNameException($filename, $cause);
    }

    public static function mediaNotFound(string $mediaId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'media', 'field' => 'id', 'value' => $mediaId]
        );
    }

    public static function emptyFile(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_EMPTY_FILE,
            'Provided file is empty.'
        );
    }

    public static function invalidFile(string $cause): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_FILE,
            'Provided file is invalid: {{ cause }}.',
            ['cause' => $cause]
        );
    }

    public static function emptyMediaFilename(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_EMPTY_FILE_NAME,
            'A valid filename must be provided.'
        );
    }

    public static function emptyMediaPath(string $mediaId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_EMPTY_PATH,
            self::$couldNotFindMessage,
            ['entity' => 'path', 'field' => 'entity', 'value' => $mediaId]
        );
    }

    public static function illegalPath(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_ILLEGAL_PATH,
            'The media path can only be set to an external http(s) URL.'
        );
    }

    public static function duplicatedMediaFileName(string $fileName, string $fileExtension): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_DUPLICATED_FILE_NAME,
            'A file with the name "{{ fileName }}.{{ fileExtension }}" already exists.',
            ['fileName' => $fileName, 'fileExtension' => $fileExtension]
        );
    }

    public static function missingFile(string $mediaId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_MISSING_FILE,
            self::$couldNotFindMessage,
            ['entity' => 'file for media', 'field' => 'id', 'value' => $mediaId]
        );
    }

    public static function mediaFolderIdNotFound(string $folderId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_FOLDER_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'media folder', 'field' => 'id', 'value' => $folderId]
        );
    }

    public static function mediaFolderNameNotFound(string $folderName): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_FOLDER_NAME_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'a folder', 'field' => 'name', 'value' => $folderName]
        );
    }

    public static function defaultMediaFolderWithEntityNotFound(string $entity): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_DEFAULT_FOLDER_ENTITY_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'a default folder', 'field' => 'entity', 'value' => $entity]
        );
    }

    public static function fileExtensionNotSupported(string $mediaId, string $extension): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_FILE_TYPE_NOT_SUPPORTED,
            'The file extension "{{ extension }}" for media object with id {{ mediaId }} is not supported.',
            ['mediaId' => $mediaId, 'extension' => $extension]
        );
    }

    public static function mediaFileTypeNotSupported(string $mediaId, string $expectedType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_FILE_TYPE_NOT_SUPPORTED,
            'Media with id {{ mediaId }} must be of type "{{ expectedType }}".',
            ['mediaId' => $mediaId, 'expectedType' => $expectedType]
        );
    }

    public static function couldNotRenameFile(string $mediaId, string $oldFileName): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_COULD_NOT_RENAME_FILE,
            'Could not rename file for media with id: {{ mediaId }}. Rollback to filename: "{{ oldFileName }}"',
            ['mediaId' => $mediaId, 'oldFileName' => $oldFileName]
        );
    }

    public static function emptyMediaId(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_EMPTY_ID,
            'A media id must be provided.'
        );
    }

    public static function invalidBatchSize(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_BATCH_SIZE,
            'Provided batch size is invalid.'
        );
    }

    public static function thumbnailAssociationNotLoaded(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_THUMBNAIL_ASSOCIATION_NOT_LOADED,
            'Thumbnail association not loaded - please pre load media thumbnails.'
        );
    }

    public static function mediaTypeNotLoaded(string $mediaId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_TYPE_NOT_LOADED,
            'Media type, for id {{ mediaId }}, not loaded',
            ['mediaId' => $mediaId]
        );
    }

    public static function thumbnailNotSupported(string $mediaId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_FILE_NOT_SUPPORTED_FOR_THUMBNAIL,
            'The file for media object with id {{ mediaId }} is not supported for creating thumbnails.',
            ['mediaId' => $mediaId]
        );
    }

    public static function thumbnailCouldNotBeSaved(string $url): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_THUMBNAIL_NOT_SAVED,
            'Thumbnail could not be saved to location: {{ location }}.',
            ['location' => $url]
        );
    }

    public static function cannotCreateImage(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_CANNOT_CREATE_IMAGE_HANDLE,
            'Can not create image handle.'
        );
    }

    public static function mediaContainsNoThumbnails(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_CONTAINS_NO_THUMBNAILS,
            'Media contains no thumbnails.'
        );
    }

    public static function strategyNotFound(string $strategyName): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_STRATEGY_NOT_FOUND,
            'No Strategy with name "{{ strategyName }}" found.',
            ['strategyName' => $strategyName]
        );
    }

    public static function invalidFilesystemVisibility(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_INVALID_FILE_SYSTEM_VISIBILITY,
            'Invalid filesystem visibility.'
        );
    }

    public static function fileIsNotInstanceOfFileSystem(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_FILE_IS_NOT_INSTANCE_OF_FILE_SYSTEM,
            'File is not an instance of FileSystem'
        );
    }

    public static function missingUrlParameter(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_MISSING_URL_PARAMETER,
            'Parameter url is missing.'
        );
    }

    public static function cannotCreateTempFile(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_CANNOT_CREATE_TEMP_FILE,
            'Cannot create a temp file.'
        );
    }

    public static function fileNotFound(string $path): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_FILE_NOT_FOUND,
            'The file "{{ path }}" does not exist',
            ['path' => PathHelper::stripCredentials($path)]
        );
    }

    public static function invalidUrlGeneratorParameter(string|int $key): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_INVALID_URL,
            'The url generator parameter "{{ key }}" is invalid.',
            ['key' => $key]
        );
    }

    public static function fileNameTooLong(int $maxLength): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_FILE_NAME_IS_TOO_LONG,
            'The provided file name is too long, the maximum length is {{ maxLength }} characters.',
            ['maxLength' => $maxLength]
        );
    }

    public static function invalidMimeType(string $mimeType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_MIME_TYPE,
            'The mime type "{{ mimeType }}" is invalid.',
            ['mimeType' => $mimeType]
        );
    }

    public static function thumbnailGenerationDisabled(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_THUMBNAIL_GENERATION_DISABLED,
            'Remote thumbnails are enabled. Skipping thumbnail generation.'
        );
    }

    public static function unknownLocationType(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_UNKNOWN_LOCATION_TYPE,
            'Unknown location type'
        );
    }

    public static function fileNotProvided(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CONTENT_MEDIA_NO_FORM_DATA_FIELD_PROVIDED,
            'No file provided in request body'
        );
    }

    public static function mimeTypeNotProvided(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CONTENT_MEDIA_NO_MIME_TYPE_PROVIDED,
            'mimeType is not provided'
        );
    }

    public static function invalidRequestParameter(string $name): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_REQUEST_PARAMETER,
            'The parameter "{{ parameter }}" is invalid.',
            ['parameter' => $name]
        );
    }

    public static function invalidDimension(string $dimension, int $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_DIMENSION,
            'The {{ dimension }} "{{ value }}" is invalid. It must be a positive integer.',
            ['dimension' => $dimension, 'value' => $value]
        );
    }

    public static function externalMediaRequired(string $id): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_EXTERNAL_MEDIA_REQUIRED,
            'Media with id "{{ id }}" is not external media. Only external media can have external thumbnails.',
            ['id' => $id]
        );
    }

    public static function invalidThumbnailId(string $id): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::MEDIA_INVALID_THUMBNAIL_ID,
            'Thumbnail with id "{{ id }}" not found or does not belong to this media.',
            ['id' => $id]
        );
    }

    public static function invalidThumbnailData(string $message): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_INVALID_THUMBNAIL_DATA,
            'Invalid thumbnail data: {{ message }}',
            ['message' => $message]
        );
    }

    public static function presignedUploadDisabled(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_PRESIGNED_UPLOAD_DISABLED,
            'Presigned upload is disabled.'
        );
    }

    public static function presignedUploadNotSupported(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_PRESIGNED_UPLOAD_NOT_SUPPORTED,
            'Presigned upload is not supported. S3 filesystem must be configured.'
        );
    }

    public static function presignedUploadInvalidConfiguration(string $message, ?\Throwable $e = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_PRESIGNED_UPLOAD_INVALID_CONFIGURATION,
            'Invalid presigned upload configuration: {{ message }}',
            ['message' => $message],
            $e
        );
    }

    public static function presignedUploadFailed(\Throwable $e): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_PRESIGNED_UPLOAD_FAILED,
            'Failed to generate presigned URL: {{ message }}',
            ['message' => $e->getMessage()],
            $e
        );
    }

    public static function presignedUploadFinalizeFailed(string $mediaId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_PRESIGNED_UPLOAD_FINALIZE_FAILED,
            'Could not verify uploaded file for media with id "{{ mediaId }}".',
            ['mediaId' => $mediaId]
        );
    }

    public static function videoCaptionAlreadyLinked(string $captionMediaId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_VIDEO_CAPTION_ALREADY_LINKED,
            'The caption file with id {{ mediaId }} is already linked to a video.',
            ['mediaId' => $captionMediaId]
        );
    }

    public static function duplicateVideoCaptionLanguage(string $language): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MEDIA_VIDEO_CAPTION_DUPLICATE_LANGUAGE,
            'A video can only have one caption file per language, "{{ language }}" was given more than once.',
            ['language' => $language]
        );
    }

    public static function invalidGeneratedFileName(string $providerClass, string $fileName, string $originalFileName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MEDIA_INVALID_GENERATED_FILE_NAME,
            '"{{ providerClass }}::getNextFileName()" returned "{{ fileName }}". The name must start with "{{ originalFileName }}", for example "{{ originalFileName }}_(1)".',
            ['providerClass' => $providerClass, 'fileName' => $fileName, 'originalFileName' => $originalFileName]
        );
    }

    /**
     * @param list<string> $permissions
     */
    public static function missingPrivileges(array $permissions): ShopwareHttpException
    {
        return new MissingPrivilegeException($permissions);
    }
}

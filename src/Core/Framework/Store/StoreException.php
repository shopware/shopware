<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Store;

use GuzzleHttp\Exception\ClientException;
use Shopware\Core\Framework\Api\Context\Exception\InvalidContextSourceUserException;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\PluginNotAZipFileException;
use Shopware\Core\Framework\Store\Exception\ExtensionNotFoundException;
use Shopware\Core\Framework\Store\Exception\ExtensionUpdateRequiresConsentAffirmationException;
use Shopware\Core\Framework\Store\Exception\ShopSecretInvalidException;
use Shopware\Core\Framework\Store\Exception\StoreApiException;
use Shopware\Core\Framework\Store\Exception\StoreInvalidCredentialsException;
use Shopware\Core\Framework\Store\Exception\StoreTokenMissingException;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class StoreException extends HttpException
{
    public const CANNOT_DELETE_COMPOSER_MANAGED = 'FRAMEWORK__STORE_CANNOT_DELETE_COMPOSER_MANAGED';
    public const EXTENSION_THEME_STILL_IN_USE = 'FRAMEWORK__EXTENSION_THEME_STILL_IN_USE';
    public const EXTENSION_INSTALL = 'FRAMEWORK__EXTENSION_INSTALL_EXCEPTION';
    public const EXTENSION_UPDATE_REQUIRES_CONSENT_AFFIRMATION = 'FRAMEWORK__EXTENSION_UPDATE_REQUIRES_CONSENT_AFFIRMATION';
    public const EXTENSION_NOT_FOUND = 'FRAMEWORK__EXTENSION_NOT_FOUND';
    public const CANNOT_UPLOAD_CORRECTLY = 'FRAMEWORK__EXTENSION_CANNOT_BE_UPLOADED_CORRECTLY';
    public const EXTENSION_RUNTIME_EXTENSION_MANAGEMENT_NOT_ALLOWED = 'FRAMEWORK__EXTENSION_RUNTIME_EXTENSION_MANAGEMENT_NOT_ALLOWED';
    public const INVALID_CONTEXT_SOURCE = 'FRAMEWORK__STORE_DATA_INVALID_CONTEXT_SOURCE';
    public const MISSING_INTEGRATION_IN_CONTEXT_SOURCE = 'FRAMEWORK__STORE_MISSING_INTEGRATION_IN_CONTEXT_SOURCE';
    public const MISSING_REQUEST_PARAMETER_CODE = 'FRAMEWORK__STORE_MISSING_REQUEST_PARAMETER';
    public const INVALID_TYPE = 'FRAMEWORK__STORE_INVALID_TYPE';
    public const INVALID_FILTER_TYPE = 'FRAMEWORK__STORE_INVALID_FILTER_TYPE';
    public const JWKS_KEY_NOT_FOUND = 'FRAMEWORK__STORE_JWKS_NOT_FOUND';
    public const PLUGIN_NOT_A_ZIP_FILE = 'FRAMEWORK__PLUGIN_NOT_A_ZIP_FILE';
    public const INVALID_CONTEXT_SOURCE_USER = 'FRAMEWORK__INVALID_CONTEXT_SOURCE_USER';
    public const STORE_LICENSE_DOMAIN_VALIDATION_FAILED = 'FRAMEWORK__STORE_LICENSE_DOMAIN_VALIDATION_FAILED';
    public const STORE_INVALID_CREDENTIALS = 'FRAMEWORK__STORE_INVALID_CREDENTIALS';
    public const STORE_SHOP_SECRET_INVALID = 'FRAMEWORK__STORE_SHOP_SECRET_INVALID';
    public const STORE_TOKEN_IS_MISSING = 'FRAMEWORK__STORE_TOKEN_IS_MISSING';

    public static function cannotDeleteManaged(string $pluginName): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CANNOT_DELETE_COMPOSER_MANAGED,
            'Extension {{ name }} is managed by Composer and cannot be deleted',
            ['name' => $pluginName]
        );
    }

    public static function extensionThemeStillInUse(string $extensionId): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::EXTENSION_THEME_STILL_IN_USE,
            'The extension with id "{{ extensionId }}" can not be removed because its theme is still assigned to a sales channel.',
            ['extensionId' => $extensionId]
        );
    }

    public static function extensionInstallException(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::EXTENSION_INSTALL,
            $message
        );
    }

    /**
     * @param array<string, array<string, mixed>> $deltas
     */
    public static function extensionUpdateRequiresConsentAffirmationException(string $appName, array $deltas): self
    {
        return new ExtensionUpdateRequiresConsentAffirmationException(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::EXTENSION_UPDATE_REQUIRES_CONSENT_AFFIRMATION,
            'Updating app "{{ appName }}" requires a renewed consent affirmation.',
            ['appName' => $appName, 'deltas' => $deltas]
        );
    }

    public static function extensionNotFoundFromId(string $id): self
    {
        return new ExtensionNotFoundException(
            Response::HTTP_NOT_FOUND,
            self::EXTENSION_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'extension', 'field' => 'id', 'value' => $id]
        );
    }

    public static function extensionNotFoundFromTechnicalName(string $technicalName): self
    {
        return new ExtensionNotFoundException(
            Response::HTTP_NOT_FOUND,
            self::EXTENSION_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'extension', 'field' => 'technical name', 'value' => $technicalName]
        );
    }

    public static function couldNotUploadExtensionCorrectly(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CANNOT_UPLOAD_CORRECTLY,
            'Extension could not be uploaded correctly.'
        );
    }

    public static function extensionRuntimeExtensionManagementNotAllowed(): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::EXTENSION_RUNTIME_EXTENSION_MANAGEMENT_NOT_ALLOWED,
            'Runtime extension management is disabled'
        );
    }

    public static function invalidContextSource(string $expectedContextSource, string $actualContextSource): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_CONTEXT_SOURCE,
            'Expected context source to be "{{ expectedContextSource }}" but got "{{ actualContextSource }}".',
            [
                'expectedContextSource' => $expectedContextSource,
                'actualContextSource' => $actualContextSource,
            ],
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function jwksNotFound(?\Throwable $e = null): self|AppException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return AppException::jwksNotFound($e);
        }

        return new self(
            statusCode: Response::HTTP_INTERNAL_SERVER_ERROR,
            errorCode: self::JWKS_KEY_NOT_FOUND,
            message: 'Unable to retrieve JWKS key',
            previous: $e
        );
    }

    public static function missingIntegrationInContextSource(string $actualContextSource): StoreException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MISSING_INTEGRATION_IN_CONTEXT_SOURCE,
            'No integration available in context source "{{ class }}"',
            ['class' => $actualContextSource],
        );
    }

    public static function missingRequestParameter(string $name, string $path = ''): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MISSING_REQUEST_PARAMETER_CODE,
            'Parameter "{{ parameterName }}" is missing.',
            ['parameterName' => $name, 'path' => $path]
        );
    }

    public static function invalidType(string $expected, string $actual): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_TYPE,
            \sprintf('Expected collection element of type %s got %s', $expected, $actual)
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function invalidFilterType(mixed $type): self|\InvalidArgumentException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new \InvalidArgumentException(\sprintf('Filter type %s not allowed', get_debug_type($type)));
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_FILTER_TYPE,
            \sprintf('Filter type %s not allowed', get_debug_type($type)),
        );
    }

    public static function storeError(ClientException $exception): self
    {
        return new StoreApiException($exception);
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function pluginNotAZipFile(string $mimeType): self|PluginNotAZipFileException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new PluginNotAZipFileException($mimeType);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PLUGIN_NOT_A_ZIP_FILE,
            'Extension is not a zip file. Got "{{ mimeType }}"',
            ['mimeType' => $mimeType]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function invalidContextSourceUser(string $contextSource): self|InvalidContextSourceUserException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new InvalidContextSourceUserException($contextSource);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_CONTEXT_SOURCE_USER,
            '{{ contextSource }} does not have a valid user ID',
            ['contextSource' => $contextSource]
        );
    }

    public static function licenseDomainVerificationFailure(string $domain): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::STORE_LICENSE_DOMAIN_VALIDATION_FAILED,
            'License host verification failed for domain "{{ domain }}.',
            ['domain' => $domain],
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function invalidCredentials(): self|StoreInvalidCredentialsException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new StoreInvalidCredentialsException();
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::STORE_INVALID_CREDENTIALS,
            'Invalid credentials'
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function shopSecretInvalid(): self|ShopSecretInvalidException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new ShopSecretInvalidException();
        }

        return new self(
            Response::HTTP_FORBIDDEN,
            self::STORE_SHOP_SECRET_INVALID,
            'Store shop secret is invalid'
        );
    }

    public static function storeTokenMissing(): self
    {
        return new StoreTokenMissingException();
    }
}

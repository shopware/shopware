<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter;

use Shopware\Core\Framework\Adapter\Asset\Exception\AssetDirectoryInUseException;
use Shopware\Core\Framework\Adapter\Asset\Exception\InvalidAssetDirectoryException;
use Shopware\Core\Framework\Adapter\Asset\Exception\InvalidAssetPathException;
use Shopware\Core\Framework\Adapter\Filesystem\Exception\AdapterFactoryNotFoundException;
use Shopware\Core\Framework\Adapter\Filesystem\Exception\DuplicateFilesystemFactoryException;
use Shopware\Core\Framework\Adapter\Twig\Exception\TwigMethodCallNotAllowedException;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Exception\UnsupportedOperatorException;
use Symfony\Component\Asset\Exception\InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Twig\Node\Expression\AbstractExpression;
use Twig\Source;

#[Package('checkout')]
class AdapterException extends HttpException
{
    /**
     * @internal
     */
    final public const SECRET_STORE_INVALID_KEY = 'FRAMEWORK__SECRET_STORE_INVALID_KEY';
    /**
     * @internal
     */
    final public const SECRET_STORE_AUTHENTICATION_FAILED = 'FRAMEWORK__SECRET_STORE_AUTHENTICATION_FAILED';
    /**
     * @internal
     */
    final public const SECRET_STORE_INVALID_IDENTIFIER = 'FRAMEWORK__SECRET_STORE_INVALID_IDENTIFIER';
    /**
     * @internal
     */
    final public const SECRET_STORE_ENCRYPTION_UNAVAILABLE = 'FRAMEWORK__SECRET_STORE_ENCRYPTION_UNAVAILABLE';
    public const UNEXPECTED_TWIG_EXPRESSION = 'FRAMEWORK__UNEXPECTED_TWIG_EXPRESSION';
    public const MISSING_EXTENDING_TWIG_TEMPLATE = 'FRAMEWORK__MISSING_EXTENDING_TWIG_TEMPLATE';
    public const TEMPLATE_SCOPE_DEFINITION_ERROR = 'FRAMEWORK__TEMPLATE_SCOPE_DEFINITION_ERROR';
    public const TEMPLATE_SW_USE_SYNTAX_ERROR = 'FRAMEWORK__TEMPLATE_SW_USE_SYNTAX_ERROR';
    public const MISSING_DEPENDENCY_ERROR_CODE = 'FRAMEWORK__FILESYSTEM_ADAPTER_DEPENDENCY_MISSING';
    public const INVALID_TEMPLATE_SYNTAX = 'FRAMEWORK__INVALID_TEMPLATE_SYNTAX';
    public const REDIS_UNKNOWN_CONNECTION = 'FRAMEWORK__REDIS_UNKNOWN_CONNECTION';
    public const INVALID_ASSET_URL = 'FRAMEWORK__INVALID_ASSET_URL';
    final public const INVALID_ARGUMENT = 'FRAMEWORK__INVALID_ARGUMENT_EXCEPTION';
    final public const STRING_TEMPLATE_RENDERING_FAILED = 'FRAMEWORK__STRING_TEMPLATE_RENDERING_FAILED';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major, as it is unused
     */
    final public const CURRENCY_FILTER_ERROR = 'FRAMEWORK__CURRENCY_FILTER_ERROR';
    final public const SECURITY_FUNCTION_NOT_ALLOWED = 'FRAMEWORK__SECURITY_FUNCTION_NOT_ALLOWED';
    final public const TWIG_METHOD_CALL_NOT_ALLOWED = 'FRAMEWORK__TWIG_METHOD_CALL_NOT_ALLOWED';
    final public const TWIG_CONTROLLER_NOT_ALLOWED = 'FRAMEWORK__TWIG_CONTROLLER_NOT_ALLOWED';
    final public const TWIG_FRAGMENT_URI_NOT_ALLOWED = 'FRAMEWORK__TWIG_FRAGMENT_URI_NOT_ALLOWED';
    final public const CACHE_COMPRESSION_ERROR = 'FRAMEWORK__CACHE_COMPRESSION_ERROR';
    final public const PCRE_FUNCTION_ERROR = 'FRAMEWORK__PCRE_FUNCTION_ERROR';
    final public const CACHE_DIRECTORY_ERROR = 'FRAMEWORK__CACHE_DIRECTORY_ERROR';
    final public const CURRENCY_FILTER_MISSING_CONTEXT = 'FRAMEWORK__CURRENCY_FILTER_MISSING_CONTEXT';
    final public const CURRENCY_FILTER_MISSING_ISO_CODE = 'FRAMEWORK__CURRENCY_FILTER_MISSING_ISO_CODE';
    final public const FILESYSTEM_FACTORY_NOT_FOUND = 'FRAMEWORK__FILESYSTEM_FACTORY_NOT_FOUND';
    final public const DUPLICATE_FILESYSTEM_FACTORY = 'FRAMEWORK__DUPLICATE_FILESYSTEM_FACTORY';
    final public const OPERATOR_NOT_SUPPORTED = 'FRAMEWORK__OPERATOR_NOT_SUPPORTED';
    final public const MISSING_REQUIRED_PARAMETER = 'FRAMEWORK__MISSING_REQUIRED_PARAMETER';
    final public const CIRCULAR_REFERENCE_ESI = 'FRAMEWORK__CIRCULAR_REFERENCE_ESI';
    final public const CACHE_CLEARER_LOCKED = 'FRAMEWORK__CACHE_CLEARER_LOCKED';
    final public const INVALID_CACHE_POLICY_CONFIGURATION = 'FRAMEWORK__INVALID_CACHE_POLICY_CONFIGURATION';
    final public const INVALID_ASSET_DIRECTORY = 'FRAMEWORK__INVALID_ASSET_DIRECTORY';
    final public const ASSET_DIRECTORY_IN_USE = 'FRAMEWORK__ASSET_DIRECTORY_IN_USE';
    final public const INVALID_ASSET_PATH = 'FRAMEWORK__INVALID_ASSET_PATH';

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function unsupportedOperator(string $operator, string $class): self|UnsupportedOperatorException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new UnsupportedOperatorException($operator, $class);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::OPERATOR_NOT_SUPPORTED,
            'Unsupported operator {{ operator }} in {{ class }}',
            ['operator' => $operator, 'class' => $class]
        );
    }

    public static function unexpectedTwigExpression(AbstractExpression $expression): self
    {
        return new self(
            Response::HTTP_NOT_ACCEPTABLE,
            self::UNEXPECTED_TWIG_EXPRESSION,
            'Unexpected Expression of type "{{ type }}".',
            [
                'type' => $expression::class,
            ]
        );
    }

    public static function missingExtendsTemplate(string $template): self
    {
        return new self(
            Response::HTTP_NOT_ACCEPTABLE,
            self::MISSING_EXTENDING_TWIG_TEMPLATE,
            'Template "{{ template }}" does not have an extending template.',
            [
                'template' => $template,
            ],
        );
    }

    public static function invalidTemplateScope(mixed $scope): self
    {
        return new self(
            Response::HTTP_NOT_ACCEPTABLE,
            self::TEMPLATE_SCOPE_DEFINITION_ERROR,
            'Template scope is wronly defined: {{ scope }}',
            [
                'scope' => $scope,
            ],
        );
    }

    public static function missingDependency(string $dependency): self
    {
        return new self(
            Response::HTTP_FAILED_DEPENDENCY,
            self::MISSING_DEPENDENCY_ERROR_CODE,
            'Missing dependency "{{ dependency }}". Check the suggested composer dependencies for version and install the package.',
            [
                'dependency' => $dependency,
            ],
        );
    }

    public static function invalidTemplateSyntax(string $message): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_TEMPLATE_SYNTAX,
            'Failed rendering Twig string template due syntax error: "{{ message }}"',
            ['message' => $message]
        );
    }

    public static function swUseSyntaxError(int $line, Source $context): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::TEMPLATE_SW_USE_SYNTAX_ERROR,
            'The template references in a "sw_use" statement must be a string.',
            ['line' => $line, 'context' => $context]
        );
    }

    public static function renderingTemplateFailed(string $message): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::STRING_TEMPLATE_RENDERING_FAILED,
            'Failed rendering string template using Twig: {{ message }}',
            ['message' => $message]
        );
    }

    public static function unknownRedisConnection(string $connectionName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REDIS_UNKNOWN_CONNECTION,
            'Can\'t provide connection "{{ connectionName }}", check if it\'s configured under shopware.redis.connections.',
            [
                'connectionName' => $connectionName,
            ],
        );
    }

    public static function invalidRedisConnectionDsn(string $connectionName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REDIS_UNKNOWN_CONNECTION,
            'shopware.redis.connections dsn of "%s" connection must be a string.',
            [
                'connectionName' => $connectionName,
            ],
        );
    }

    /**
     * @internal
     */
    public static function invalidSecretKey(): self
    {
        return new self(Response::HTTP_INTERNAL_SERVER_ERROR, self::SECRET_STORE_INVALID_KEY, 'Configure a base64-encoded 32-byte encryption key or a sufficiently long application secret.');
    }

    /**
     * @internal
     */
    public static function secretAuthenticationFailed(): self
    {
        return new self(Response::HTTP_INTERNAL_SERVER_ERROR, self::SECRET_STORE_AUTHENTICATION_FAILED, 'Secret store authentication failed. Check the configured keys and stored data.');
    }

    /**
     * @internal
     */
    public static function invalidSecretIdentifier(): self
    {
        return new self(Response::HTTP_INTERNAL_SERVER_ERROR, self::SECRET_STORE_INVALID_IDENTIFIER, 'Secret purpose and owner must each contain 1 to 128 ASCII letters, digits, dots, underscores, colons or hyphens.');
    }

    /**
     * @internal
     */
    public static function secretEncryptionUnavailable(): self
    {
        return new self(Response::HTTP_INTERNAL_SERVER_ERROR, self::SECRET_STORE_ENCRYPTION_UNAVAILABLE, 'The secret store requires the PHP sodium extension with XChaCha20-Poly1305 support.');
    }

    public static function invalidAssetUrl(InvalidArgumentException $previous): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_ASSET_URL,
            'Invalid asset URL. Check the "APP_URL" environment variable. Error message: {{ message }}',
            [
                'message' => $previous->getMessage(),
            ],
            $previous
        );
    }

    public static function invalidArgument(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_ARGUMENT,
            $message
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major, as it is unused
     */
    public static function currencyFilterError(string $message): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0')
        );

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CURRENCY_FILTER_ERROR,
            $message
        );
    }

    public static function securityFunctionNotAllowed(string $function): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::SECURITY_FUNCTION_NOT_ALLOWED,
            'Function "{{ function }}" is not allowed',
            ['function' => $function]
        );
    }

    public static function twigControllerNotAllowed(string $controller): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::TWIG_CONTROLLER_NOT_ALLOWED,
            'Twig controller "{{ controller }}" is not allowed',
            ['controller' => $controller]
        );
    }

    public static function twigFragmentUriNotAllowed(): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::TWIG_FRAGMENT_URI_NOT_ALLOWED,
            'Passing a fragment URL to a Twig render function is not allowed. Use controller() for an allowed action.',
        );
    }

    public static function twigMethodCallNotAllowed(string $class, string $method): TwigMethodCallNotAllowedException
    {
        return new TwigMethodCallNotAllowedException(
            Response::HTTP_FORBIDDEN,
            self::TWIG_METHOD_CALL_NOT_ALLOWED,
            'Calling "{{ class }}::{{ method }}()" from a template is not allowed',
            ['class' => $class, 'method' => $method]
        );
    }

    public static function cacheCompressionError(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CACHE_COMPRESSION_ERROR,
            'Error while processing cache compression. {{ message }}',
            ['message' => $message],
        );
    }

    public static function pcreFunctionError(string $function, string $error): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PCRE_FUNCTION_ERROR,
            'Error while processing Twig {{ function }} function. Error: {{ error }}',
            ['function' => $function, 'error' => $error]
        );
    }

    public static function cacheDirectoryError(string $directory): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CACHE_DIRECTORY_ERROR,
            'Unable to write in the "{{ directory }}" directory',
            ['directory' => $directory]
        );
    }

    public static function currencyFilterMissingContext(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CURRENCY_FILTER_MISSING_CONTEXT,
            'Error while processing Twig currency filter. No context or locale given.'
        );
    }

    public static function currencyFilterMissingIsoCode(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CURRENCY_FILTER_MISSING_ISO_CODE,
            'Error while processing Twig currency filter. Could not resolve currencyIsoCode.'
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function filesystemFactoryNotFound(string $type): AdapterFactoryNotFoundException|self
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new AdapterFactoryNotFoundException($type);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FILESYSTEM_FACTORY_NOT_FOUND,
            'Filesystem factory for type "{{ type }}" not found.',
            ['type' => $type]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function duplicateFilesystemFactory(string $type): DuplicateFilesystemFactoryException|self
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new DuplicateFilesystemFactoryException($type);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DUPLICATE_FILESYSTEM_FACTORY,
            'Filesystem factory for type "{{ type }}" already exists.',
            ['type' => $type]
        );
    }

    public static function missingRequiredParameter(string $parameter): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MISSING_REQUIRED_PARAMETER,
            'Parameter "{{ parameter }}" is required but not found in the container.',
            ['parameter' => $parameter],
        );
    }

    /**
     * @param array<string> $paths
     */
    public static function circularReferenceEsi(array $paths): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CIRCULAR_REFERENCE_ESI,
            'Circular ESI request detected: Request call stack: {{ paths }}',
            [
                'paths' => implode(', ', $paths),
            ]
        );
    }

    public static function cacheCleanerLocked(string $operation, string $key): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::CACHE_CLEARER_LOCKED,
            'Cache clearing operation "{{ operation }}" with key "{{ key }}" is already running. Please trigger cache clear later.',
            [
                'operation' => $operation,
                'key' => $key,
            ]
        );
    }

    public static function invalidCachePolicyConfiguration(string $error): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_CACHE_POLICY_CONFIGURATION,
            'Used cache policy configuration is invalid: {{ error }}',
            [
                'error' => $error,
            ]
        );
    }

    public static function invalidAssetDirectory(string $name): self
    {
        return new InvalidAssetDirectoryException(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_ASSET_DIRECTORY,
            'The name "{{ name }}" does not resolve to an asset directory of its own.',
            [
                'name' => $name,
            ]
        );
    }

    public static function assetDirectoryInUse(string $appName, string $bundleName): self
    {
        return new AssetDirectoryInUseException(
            Response::HTTP_BAD_REQUEST,
            self::ASSET_DIRECTORY_IN_USE,
            'The app "{{ appName }}" cannot publish its assets, because its asset directory belongs to "{{ bundleName }}".',
            [
                'appName' => $appName,
                'bundleName' => $bundleName,
            ]
        );
    }

    public static function invalidAssetPath(string $directory, string $path): self
    {
        return new InvalidAssetPathException(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_ASSET_PATH,
            'The asset "{{ path }}" lies outside of its asset directory "{{ directory }}".',
            [
                'directory' => $directory,
                'path' => $path,
            ]
        );
    }
}

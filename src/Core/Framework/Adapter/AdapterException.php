<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter;

use Shopware\Core\Framework\Adapter\Asset\Exception\AssetDirectoryInUseException;
use Shopware\Core\Framework\Adapter\Asset\Exception\InvalidAssetDirectoryException;
use Shopware\Core\Framework\Adapter\Asset\Exception\InvalidAssetPathException;
use Shopware\Core\Framework\Adapter\Twig\Exception\StringTemplateRenderingException;
use Shopware\Core\Framework\Adapter\Twig\Exception\TwigMethodCallNotAllowedException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Exception\UnsupportedOperatorException;
use Symfony\Component\Asset\Exception\InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Twig\Node\Expression\AbstractExpression;

#[Package('checkout')]
class AdapterException extends HttpException
{
    public const UNEXPECTED_TWIG_EXPRESSION = 'FRAMEWORK__UNEXPECTED_TWIG_EXPRESSION';
    public const MISSING_EXTENDING_TWIG_TEMPLATE = 'FRAMEWORK__MISSING_EXTENDING_TWIG_TEMPLATE';
    public const TEMPLATE_SCOPE_DEFINITION_ERROR = 'FRAMEWORK__TEMPLATE_SCOPE_DEFINITION_ERROR';
    public const MISSING_DEPENDENCY_ERROR_CODE = 'FRAMEWORK__FILESYSTEM_ADAPTER_DEPENDENCY_MISSING';
    public const INVALID_TEMPLATE_SYNTAX = 'FRAMEWORK__INVALID_TEMPLATE_SYNTAX';
    public const REDIS_UNKNOWN_CONNECTION = 'FRAMEWORK__REDIS_UNKNOWN_CONNECTION';
    /**
     * @deprecated tag:v6.7.0 - REDIS_INVALID_DSN will be removed with no replacement, as it is unused
     */
    public const REDIS_INVALID_DSN = 'FRAMEWORK__REDIS_INVALID_DSN';
    /**
     * @deprecated tag:v6.7.0 - REDIS_MISSING_CONNECTION_PARAMETER will be removed with no replacement
     *
     * @internal
     */
    public const REDIS_MISSING_CONNECTION_PARAMETER = 'FRAMEWORK__REDIS_MISSING_CONNECTION_PARAMETER';
    public const INVALID_ASSET_URL = 'FRAMEWORK__INVALID_ASSET_URL';
    final public const INVALID_ARGUMENT = 'FRAMEWORK__INVALID_ARGUMENT_EXCEPTION';
    public const OPERATOR_NOT_SUPPORTED = 'FRAMEWORK__OPERATOR_NOT_SUPPORTED';
    final public const TWIG_METHOD_CALL_NOT_ALLOWED = 'FRAMEWORK__TWIG_METHOD_CALL_NOT_ALLOWED';
    final public const TWIG_CONTROLLER_NOT_ALLOWED = 'FRAMEWORK__TWIG_CONTROLLER_NOT_ALLOWED';
    final public const TWIG_FRAGMENT_URI_NOT_ALLOWED = 'FRAMEWORK__TWIG_FRAGMENT_URI_NOT_ALLOWED';
    final public const CACHE_DIRECTORY_ERROR = 'FRAMEWORK__CACHE_DIRECTORY_ERROR';
    final public const INVALID_ASSET_DIRECTORY = 'FRAMEWORK__INVALID_ASSET_DIRECTORY';
    final public const ASSET_DIRECTORY_IN_USE = 'FRAMEWORK__ASSET_DIRECTORY_IN_USE';
    final public const INVALID_ASSET_PATH = 'FRAMEWORK__INVALID_ASSET_PATH';

    /**
     * @deprecated tag:v6.8.0 - reason:return-type-change - Will return self
     */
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

    public static function renderingTemplateFailed(string $message): self
    {
        if (!Feature::isActive('v6.7.0.0')) {
            return new StringTemplateRenderingException($message);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            'FRAMEWORK__STRING_TEMPLATE_RENDERING_FAILED',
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
     *
     * @deprecated tag:v6.7.0 reason:factory-for-deprecation - Will be removed with no replacement as using method getOrCreateFromDsn will be removed
     */
    public static function missingRedisConnectionParameter(?string $connectionName, ?string $dsn): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REDIS_MISSING_CONNECTION_PARAMETER,
            'Missing required $connectionName or $dsn parameters ({{ connectionName }}, {{ dsn }} provided).',
            [
                'connectionName' => json_encode($connectionName),
                'dsn' => json_encode($dsn),
            ],
        );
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

    /**
     * @deprecated tag:v6.7.0 - reason:return-type-change - Will only return `self` in the future
     */
    public static function invalidArgument(string $message): self|\InvalidArgumentException
    {
        if (!Feature::isActive('v6.7.0.0')) {
            return new \InvalidArgumentException($message);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_ARGUMENT,
            $message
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

    public static function invalidAssetDirectory(string $name): InvalidAssetDirectoryException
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

    public static function assetDirectoryInUse(string $appName, string $bundleName): AssetDirectoryInUseException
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

    public static function invalidAssetPath(string $directory, string $path): InvalidAssetPathException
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

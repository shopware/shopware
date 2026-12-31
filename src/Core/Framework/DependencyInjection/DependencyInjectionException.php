<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class DependencyInjectionException extends HttpException
{
    public const PROJECT_DIR_IS_NOT_A_STRING = 'FRAMEWORK__PROJECT_DIR_IS_NOT_A_STRING';
    public const BUNDLES_METADATA_IS_NOT_AN_ARRAY = 'FRAMEWORK__BUNDLES_METADATA_IS_NOT_AN_ARRAY';
    public const TAGGED_SERVICE_HAS_WRONG_TYPE = 'FRAMEWORK__TAGGED_SERVICE_HAS_WRONG_TYPE';
    public const PARAMETER_HAS_WRONG_TYPE = 'FRAMEWORK__PARAMETER_HAS_WRONG_TYPE';
    public const FEATURE_TAG_MISSING_FLAG = 'FRAMEWORK__FEATURE_TAG_MISSING_FLAG';
    public const TWIG_CONTROLLER_TAG_MISSING_CONTROLLER = 'FRAMEWORK__TWIG_CONTROLLER_TAG_MISSING_CONTROLLER';
    public const DUPLICATE_REVERSE_MANY_TO_MANY_ASSOCIATION = 'FRAMEWORK__DUPLICATE_REVERSE_MANY_TO_MANY_ASSOCIATION';
    final public const SCHEDULED_TASK_ATTRIBUTE_MISSING = 'FRAMEWORK__SCHEDULED_TASK_ATTRIBUTE_MISSING';
    final public const SCHEDULED_TASK_ATTRIBUTE_ON_TASK_MESSAGE = 'FRAMEWORK__SCHEDULED_TASK_ATTRIBUTE_ON_TASK_MESSAGE';
    final public const SCHEDULED_TASK_METHOD_NOT_CALLABLE = 'FRAMEWORK__SCHEDULED_TASK_METHOD_NOT_CALLABLE';
    final public const DUPLICATE_SCHEDULED_TASK_NAME = 'FRAMEWORK__DUPLICATE_SCHEDULED_TASK_NAME';
    private const MCP_DUPLICATE_TOOL_NAME = 'FRAMEWORK__MCP_DUPLICATE_TOOL_NAME';
    private const MCP_UNKNOWN_TOOL_DEPENDENCY = 'FRAMEWORK__MCP_UNKNOWN_TOOL_DEPENDENCY';
    private const MCP_UNKNOWN_TOOL_PRIVILEGE_ARGUMENT = 'FRAMEWORK__MCP_UNKNOWN_TOOL_PRIVILEGE_ARGUMENT';

    public static function projectDirNotInContainer(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PROJECT_DIR_IS_NOT_A_STRING,
            'Container parameter "kernel.project_dir" needs to be a string'
        );
    }

    public static function bundlesMetadataIsNotAnArray(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::BUNDLES_METADATA_IS_NOT_AN_ARRAY,
            'Container parameter "kernel.bundles_metadata" needs to be an array'
        );
    }

    public static function taggedServiceHasWrongType(string $service, string $tag, string $type): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TAGGED_SERVICE_HAS_WRONG_TYPE,
            \sprintf('Service "%s" is tagged as "%s" and must therefore be of type "%s".', $service, $tag, $type)
        );
    }

    public static function parameterHasWrongType(string $parameter, string $expectedType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PARAMETER_HAS_WRONG_TYPE,
            \sprintf('Parameter "%s" should be: "%s". Got: "%s"', $parameter, $expectedType, $actualType)
        );
    }

    public static function twigControllerTagMissingController(string $serviceId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TWIG_CONTROLLER_TAG_MISSING_CONTROLLER,
            'Service "{{ serviceId }}" is tagged as "shopware.twig.allowed_controller" without a "controller" attribute in the form "ClassName::method".',
            ['serviceId' => $serviceId],
        );
    }

    public static function featureTagMissingFlag(string $serviceId, string $tag): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FEATURE_TAG_MISSING_FLAG,
            'Service "{{ serviceId }}" has tag "{{ tag }}" without the required "flag" attribute.',
            ['serviceId' => $serviceId, 'tag' => $tag],
        );
    }

    public static function duplicateReverseManyToManyAssociation(string $propertyName, string $entityName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DUPLICATE_REVERSE_MANY_TO_MANY_ASSOCIATION,
            'Duplicate reverse many-to-many association "{{ propertyName }}" on entity "{{ entityName }}" with a different mapping. Each reversedBy property name can only be used once per target entity.',
            ['propertyName' => $propertyName, 'entityName' => $entityName],
        );
    }

    public static function scheduledTaskAttributeMissing(string $serviceId, string $tag): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::SCHEDULED_TASK_ATTRIBUTE_MISSING,
            'Service "{{ serviceId }}" is tagged as "{{ tag }}", but its class does not have the #[AsScheduledTask] attribute.',
            ['serviceId' => $serviceId, 'tag' => $tag]
        );
    }

    public static function scheduledTaskAttributeOnTaskMessage(string $serviceId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::SCHEDULED_TASK_ATTRIBUTE_ON_TASK_MESSAGE,
            'Service "{{ serviceId }}" uses the #[AsScheduledTask] attribute and extends ScheduledTask. Use only one of both: the attribute replaces the ScheduledTask and ScheduledTaskHandler classes.',
            ['serviceId' => $serviceId]
        );
    }

    public static function scheduledTaskMethodNotCallable(string $serviceId, string $method): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::SCHEDULED_TASK_METHOD_NOT_CALLABLE,
            'Scheduled task service "{{ serviceId }}" needs a public, non-static method "{{ method }}" without required parameters.',
            ['serviceId' => $serviceId, 'method' => $method]
        );
    }

    public static function duplicateScheduledTaskName(string $taskName, string $existingServiceId, string $newServiceId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DUPLICATE_SCHEDULED_TASK_NAME,
            'Scheduled task name "{{ taskName }}" is used by the services "{{ existingServiceId }}" and "{{ newServiceId }}". Task names must be unique.',
            ['taskName' => $taskName, 'existingServiceId' => $existingServiceId, 'newServiceId' => $newServiceId]
        );
    }

    public static function unknownMcpToolDependency(string $dependentTool, string $missingDependency): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MCP_UNKNOWN_TOOL_DEPENDENCY,
            'MCP tool "{{ dependentTool }}" declares a dependency on "{{ missingDependency }}" which is not registered. Check the tool name or register the missing tool.',
            ['dependentTool' => $dependentTool, 'missingDependency' => $missingDependency],
        );
    }

    public static function duplicateMcpToolName(string $toolName, string $existingServiceId, string $newServiceId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MCP_DUPLICATE_TOOL_NAME,
            'Duplicate MCP tool name "{{ toolName }}": services "{{ existingServiceId }}" and "{{ newServiceId }}" conflict. Use a unique namespace prefix (e.g. "your-plugin-tool-name").',
            ['toolName' => $toolName, 'existingServiceId' => $existingServiceId, 'newServiceId' => $newServiceId],
        );
    }

    public static function unknownMcpToolPrivilegeArgument(string $toolName, string $method, string $argument): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MCP_UNKNOWN_TOOL_PRIVILEGE_ARGUMENT,
            'A #[McpToolRequires] of MCP tool "{{ toolName }}" reads the argument "{{ argument }}", but "{{ method }}()" has no such parameter. Check the argument name of the attribute.',
            ['toolName' => $toolName, 'method' => $method, 'argument' => $argument],
        );
    }

    /**
     * @param class-string $inheritedFrom the ancestor that declares the attribute
     */
    public static function unknownInheritedMcpToolPrivilegeArgument(string $toolName, string $method, string $argument, string $inheritedFrom): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MCP_UNKNOWN_TOOL_PRIVILEGE_ARGUMENT,
            'MCP tool "{{ toolName }}" inherits a #[McpToolRequires] from "{{ inheritedFrom }}" that reads the argument "{{ argument }}", but "{{ method }}()" has no such parameter. Rename the parameter, or declare #[McpToolRequires] on the tool class itself.',
            ['toolName' => $toolName, 'method' => $method, 'argument' => $argument, 'inheritedFrom' => $inheritedFrom],
        );
    }
}

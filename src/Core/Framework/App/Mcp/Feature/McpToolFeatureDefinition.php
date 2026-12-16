<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Mcp\Feature;

use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Feature\AppFeatureConfig;
use Shopware\Core\Framework\App\Feature\AppFeatureDefinition;
use Shopware\Core\Framework\App\Feature\TranslatedString;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Manifest\XmlParserUtils;
use Shopware\Core\Framework\App\Validation\Error\McpToolAnnotationError;
use Shopware\Core\Framework\App\Validation\Error\MissingPermissionError;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;

/**
 * @internal
 *
 * @extends AppFeatureDefinition<McpToolConfig>
 *
 * @phpstan-import-type McpToolPayload from McpToolConfig
 */
#[Package('framework')]
class McpToolFeatureDefinition extends AppFeatureDefinition
{
    public const TYPE = 'mcp_tool';

    private const FILE = 'Resources/mcp.xml';

    private const XSD_FILE = __DIR__ . '/../Schema/mcp-1.0.xsd';

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getConfigClass(): string
    {
        return McpToolConfig::class;
    }

    public function fromApp(Manifest $manifest, Filesystem $appFilesystem, string $defaultLocale): array
    {
        if (!$appFilesystem->has(self::FILE)) {
            return [];
        }

        $doc = XmlParserUtils::loadFile($appFilesystem->path(self::FILE), self::XSD_FILE);

        $configs = [];
        foreach ($doc->getElementsByTagName('mcp-tool') as $element) {
            $configs[] = new McpToolConfig(
                $element->getAttribute('name'),
                $element->getAttribute('url'),
                self::parseRequiredPrivileges($element),
                self::parseInputSchema($element),
                new TranslatedString(XmlParserUtils::ensureTranslationForLocale(
                    XmlParserUtils::parseTranslations($element, 'label'),
                    $defaultLocale,
                )),
                new TranslatedString(XmlParserUtils::ensureTranslationForLocale(
                    XmlParserUtils::parseTranslations($element, 'description'),
                    $defaultLocale,
                )),
                self::parseBooleanAttribute($element, 'read-only'),
                self::parseBooleanAttribute($element, 'destructive'),
            );
        }

        return $configs;
    }

    /**
     * @return McpToolPayload
     */
    public function toPayload(AppFeatureConfig $declared, ?AppFeatureConfig $stored): array
    {
        return $declared->toArray();
    }

    /**
     * @param McpToolPayload $payload
     */
    public function fromPayload(array $payload): McpToolConfig
    {
        return new McpToolConfig(
            $payload['name'],
            $payload['url'],
            $payload['requiredPrivileges'] ?? [],
            $payload['inputSchema'] ?? null,
            new TranslatedString($payload['label'] ?? []),
            new TranslatedString($payload['description'] ?? []),
            $payload['readOnly'] ?? null,
            $payload['destructive'] ?? null,
        );
    }

    /**
     * Rejects the install or update when a tool declares required privileges that the
     * manifest does not grant in <permissions>, or when its annotations contradict each other
     * or its required privileges.
     *
     * A hint that says the tool is harmless while it needs a write privilege is wrong in the one
     * place clients rely on to skip a confirmation, so the manifest is rejected instead of the hint
     * being corrected silently or only reported.
     *
     * @param list<McpToolConfig> $configs
     */
    public function validate(array $configs, AppPersistContext $context): void
    {
        $appName = $context->manifest->getMetadata()->getName();
        $granted = $context->manifest->getPermissions()?->asParsedPrivileges() ?? [];

        foreach ($configs as $config) {
            $missing = array_values(array_diff($config->requiredPrivileges, $granted));

            if ($missing !== []) {
                throw AppException::invalidConfiguration(
                    $appName,
                    new MissingPermissionError(array_map(
                        static fn (string $p): string => \sprintf('Tool "%s" requires "%s" but it is not declared in <permissions>', $config->name, $p),
                        $missing,
                    )),
                );
            }

            $contradictions = self::annotationContradictions($config);

            if ($contradictions !== []) {
                throw AppException::invalidConfiguration($appName, new McpToolAnnotationError($contradictions, $appName));
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function annotationContradictions(McpToolConfig $config): array
    {
        $contradictions = $config->destructive === false ? self::deletePrivilegeContradictions($config) : [];

        if ($config->readOnly !== true) {
            return $contradictions;
        }

        if ($config->destructive === true) {
            $contradictions[] = \sprintf('Tool "%s" is marked read-only="true" and destructive="true".', $config->name);
        }

        $writePrivileges = array_values(array_filter(
            $config->requiredPrivileges,
            static fn (string $privilege): bool => !str_ends_with($privilege, ':read'),
        ));

        if ($writePrivileges !== []) {
            $contradictions[] = \sprintf(
                'Tool "%s" is marked read-only="true" but requires the non-read privilege(s) "%s".',
                $config->name,
                implode('", "', $writePrivileges),
            );
        }

        return $contradictions;
    }

    /**
     * A `:delete` privilege only serves to remove records, so a tool that needs one cannot be one that only adds data.
     * Other write privileges are not checked: `:update` or `:create` also serve additive changes, such as assigning a category.
     *
     * @return list<string>
     */
    private static function deletePrivilegeContradictions(McpToolConfig $config): array
    {
        $deletePrivileges = array_values(array_filter(
            $config->requiredPrivileges,
            static fn (string $privilege): bool => str_ends_with($privilege, ':delete'),
        ));

        if ($deletePrivileges === []) {
            return [];
        }

        return [\sprintf(
            'Tool "%s" is marked destructive="false" but requires the delete privilege(s) "%s".',
            $config->name,
            implode('", "', $deletePrivileges),
        )];
    }

    private static function parseBooleanAttribute(\DOMElement $tool, string $attribute): ?bool
    {
        if (!$tool->hasAttribute($attribute)) {
            return null;
        }

        return filter_var(trim($tool->getAttribute($attribute)), \FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return list<string>
     */
    private static function parseRequiredPrivileges(\DOMElement $tool): array
    {
        $privileges = [];
        foreach ($tool->getElementsByTagName('privilege') as $privilege) {
            $text = trim($privilege->textContent);
            if ($text !== '') {
                $privileges[] = $text;
            }
        }

        return $privileges;
    }

    /**
     * @return array<string, array{type: string, description?: string, required?: bool}>|null
     */
    private static function parseInputSchema(\DOMElement $tool): ?array
    {
        if ($tool->getElementsByTagName('input-schema')->length === 0) {
            return null;
        }

        $properties = [];
        foreach ($tool->getElementsByTagName('property') as $property) {
            $name = $property->getAttribute('name');
            if ($name === '') {
                continue;
            }

            $entry = ['type' => $property->getAttribute('type') ?: 'string'];

            if ($property->hasAttribute('description')) {
                $entry['description'] = $property->getAttribute('description');
            }

            if ($property->hasAttribute('required')) {
                $entry['required'] = $property->getAttribute('required') === 'true';
            }

            $properties[$name] = $entry;
        }

        return $properties;
    }
}

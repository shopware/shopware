<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Suggestion\McpNameSuggester;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Names the entity a caller most likely meant when the entity it passed does not exist.
 * Models tend to use the short name a merchant uses, like "manufacturer" for `product_manufacturer`, a plural,
 * or the name of a field, like "tax_rate" for the `taxRate` of `tax`, so those are matched before a plain typo.
 * The ranking is the one of {@see McpNameSuggester}, which field suggestions share.
 */
#[Package('framework')]
final class McpUnknownEntity
{
    private const MAX_NAME_LENGTH = 64;

    public static function message(string $entity, ?string $suggestion): string
    {
        return \sprintf(
            'Entity "%s" not found.%s Use the shopware://entities resource for available entity names.',
            $entity,
            $suggestion === null ? '' : \sprintf(' Did you mean "%s"?', $suggestion),
        );
    }

    public static function suggest(DefinitionInstanceRegistry $registry, string $entity): ?string
    {
        $needle = strtolower(str_replace(['-', ' '], '_', trim($entity)));

        // An entity name is a table name, which MySQL caps at 64 characters. Anything longer is no near miss, and
        // the distance of a long string to every entity name would only burn time.
        if ($needle === '' || \strlen($needle) > self::MAX_NAME_LENGTH) {
            return null;
        }

        $entities = [];
        $mappings = [];
        foreach ($registry->getDefinitions() as $definition) {
            // Translation entities are written through their parent, so they are no good guess.
            if ($definition instanceof EntityTranslationDefinition) {
                continue;
            }

            if ($definition instanceof MappingEntityDefinition) {
                $mappings[] = $definition->getEntityName();
            } else {
                $entities[] = $definition->getEntityName();
            }
        }
        sort($entities);
        sort($mappings);

        // A mapping entity such as `product_tag` is a guess only for its own name or a typo of it, as delete and sync
        // remove links through it. "tag" means the entity `tag`.
        return McpNameSuggester::suggest(
            $entity,
            $entities,
            typoOnly: $mappings,
            qualifiers: static fn (string $name): array => array_map(
                static fn (Field $field): string => $field->getPropertyName(),
                array_values($registry->getByEntityName($name)->getFields()->getElements()),
            ),
        );
    }
}

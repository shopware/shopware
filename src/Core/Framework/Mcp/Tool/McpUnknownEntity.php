<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Names the entity a caller most likely meant when the entity it passed does not exist.
 * Models tend to use the short name a merchant uses, like "manufacturer" for `product_manufacturer`,
 * or a plural, so those are matched before a plain typo.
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

            // Mapping entities are a guess for a typo of their own name, as delete and sync remove links through them.
            if ($definition instanceof MappingEntityDefinition) {
                $mappings[] = $definition->getEntityName();
            } else {
                $entities[] = $definition->getEntityName();
            }
        }
        sort($entities);
        sort($mappings);

        // Entities first, so a mapping only wins a tie when no entity is as close.
        $names = [...$entities, ...$mappings];
        $needles = array_unique([$needle, ...self::singulars($needle)]);

        foreach ($needles as $candidate) {
            if (\in_array($candidate, $names, true)) {
                return $candidate;
            }
        }

        // "manufacturer" for `product_manufacturer`: the shortest entity whose last name segments match. A mapping
        // such as `product_tag` is no guess for "tag", which means the entity.
        $bySuffix = null;
        foreach ($needles as $candidate) {
            foreach ($entities as $name) {
                if (str_ends_with($name, '_' . $candidate) && ($bySuffix === null || \strlen($name) < \strlen($bySuffix))) {
                    $bySuffix = $name;
                }
            }
        }

        if ($bySuffix !== null) {
            return $bySuffix;
        }

        $maxDistance = \strlen($needle) <= 3 ? 1 : max(2, (int) floor(\strlen($needle) / 3));
        $best = null;
        $bestDistance = $maxDistance + 1;

        foreach ($names as $name) {
            $distance = levenshtein($needle, $name);
            if ($distance < $bestDistance) {
                $best = $name;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private static function singulars(string $name): array
    {
        $singulars = [];

        if (str_ends_with($name, 'ies')) {
            $singulars[] = substr($name, 0, -3) . 'y';
        }

        if (str_ends_with($name, 'es')) {
            $singulars[] = substr($name, 0, -2);
        }

        if (str_ends_with($name, 's')) {
            $singulars[] = substr($name, 0, -1);
        }

        return $singulars;
    }
}

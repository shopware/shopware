<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Name\Parser; // @phpstan-ignore shopware.namespace (Composer loads this patch in place of the DBAL class.)

use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\Parser;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Shopware\Core\Framework\Log\Package;

if (class_exists(UnqualifiedNameParser::class, false)) {
    return;
}

/**
 * @internal
 *
 * @implements Parser<UnqualifiedName>
 */
#[Package('framework')]
final readonly class UnqualifiedNameParser implements Parser
{
    public function __construct(private GenericNameParser $genericNameParser)
    {
    }

    public function parse(string $input): UnqualifiedName
    {
        $identifiers = $this->genericNameParser->parse($input)
            ->getIdentifiers();

        if (\count($identifiers) > 1) {
            // Foreign keys and indexes in Shopware have a naming convention with dots (e.g. fk.product.parent_id).
            // GenericNameParser interprets the dots as namespace separators. Merge the parts back into a single
            // identifier so DBAL preserves the full name. Recheck this patch against DBAL 5 when upgrading.
            return UnqualifiedName::unquoted(implode('.', array_map(
                static fn (Identifier $identifier): string => $identifier->getValue(),
                $identifiers,
            )));
        }

        return new UnqualifiedName($identifiers[0]);
    }
}

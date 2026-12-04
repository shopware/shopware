<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Name\Parser;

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
            // Shopware index and foreign key names may contain literal dots.
            return UnqualifiedName::unquoted(implode('.', array_map(
                static fn (Identifier $identifier): string => $identifier->getValue(),
                $identifiers,
            )));
        }

        return new UnqualifiedName($identifiers[0]);
    }
}

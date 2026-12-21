<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping\Inline;

use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\Log\Package;

/**
 * Authored inline-token spans captured once during tree preparation and carried through rendering. Placeholder
 * values can contain the same characters as a mapping token, so only these authored spans are carried into
 * dependency discovery and expansion.
 *
 * @internal
 */
#[Package('framework')]
final readonly class InlineMappingMetadata
{
    /**
     * @param array<string, array<string, list<InlineMappingToken>>> $tokens element id => property key => tokens
     */
    public function __construct(
        public array $tokens = [],
    ) {
    }

    /**
     * @return list<InlineMappingToken>
     */
    public function tokensFor(string $elementId, string $propertyKey): array
    {
        return $this->tokens[$elementId][$propertyKey] ?? [];
    }

    /**
     * Whether any property of the element holds an item token that can resolve: well-formed and outside markup.
     */
    public function hasItemTokens(string $elementId): bool
    {
        foreach ($this->tokens[$elementId] ?? [] as $tokens) {
            foreach ($tokens as $token) {
                if ($token->scope === ConsumerScope::Item && !$token->malformed && !$token->insideMarkup) {
                    return true;
                }
            }
        }

        return false;
    }
}

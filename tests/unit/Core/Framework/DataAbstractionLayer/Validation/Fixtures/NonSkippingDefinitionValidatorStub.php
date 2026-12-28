<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Validation\Fixtures;

use Shopware\Core\Framework\DataAbstractionLayer\DefinitionValidator;
use Shopware\Core\Framework\Log\Package;

/**
 * Validates the definitions of test namespaces too, which the validator skips otherwise.
 *
 * @internal
 *
 * @phpstan-ignore class.extendsFinalByPhpDoc
 */
#[Package('framework')]
class NonSkippingDefinitionValidatorStub extends DefinitionValidator
{
    protected function shouldSkipDefinition(string $definitionClass): bool
    {
        return false;
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Adapter;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\AbstractContentLayoutAssignableDefinition;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoaderConfig;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * A page entity is loaded with the associations its layout lists, so no registered assignment definition may
 * add associations of its own to the page requirement it builds.
 *
 * @internal
 */
#[Package('framework')]
class AssignableDefinitionPageRequirementTest extends TestCase
{
    use KernelTestBehaviour;

    public function testNoRegisteredAssignmentDefinitionAddsAssociationsToItsPageRequirement(): void
    {
        $pageRequirements = [];

        foreach (static::getContainer()->get(DefinitionInstanceRegistry::class)->getDefinitions() as $definition) {
            if (!$definition instanceof AbstractContentLayoutAssignableDefinition) {
                continue;
            }

            $entityType = $definition->getContentLayoutEntityType();

            foreach ($definition->getPageDataRequirements() as $requirement) {
                if ($requirement->key !== $entityType || $requirement->source !== EntityLoader::SOURCE) {
                    continue;
                }

                static::assertInstanceOf(EntityLoaderConfig::class, $requirement->config);
                $pageRequirements[$entityType] = $requirement->config->associations;
            }
        }

        static::assertEquals(
            ['product' => [], 'category' => [], 'landing_page' => []],
            $pageRequirements,
        );
    }
}

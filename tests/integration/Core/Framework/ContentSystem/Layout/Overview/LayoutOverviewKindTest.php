<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * The Layout overview takes the tables and the default config keys of its kinds from the assignment definitions. These
 * tests fail when an assignment definition is added without a kind of the Overview, or when a kind does not fit the
 * role that the Overview gives it.
 *
 * @internal
 */
#[Package('framework')]
class LayoutOverviewKindTest extends TestCase
{
    use KernelTestBehaviour;

    #[TestDox('has a kind for every assignment definition, and an assignment definition for every kind')]
    public function testEveryAssignmentDefinitionHasAKind(): void
    {
        $entityTypes = array_keys($this->getAssignableIndex()->getDefinitions());
        $kinds = LayoutOverviewKind::values();
        sort($entityTypes);
        sort($kinds);

        static::assertSame(
            $kinds,
            $entityTypes,
            'Each assignment definition needs a case in LayoutOverviewKind, and the Administration needs the words, the icon and the create flow of the kind.',
        );
    }

    #[TestDox('has a default config key for each template kind and none for a page')]
    public function testATemplateKindHasADefault(): void
    {
        foreach (LayoutOverviewKind::cases() as $kind) {
            $defaultConfigKey = $this->getAssignableIndex()->getDefinition($kind->value)?->getContentLayoutDefaultConfigKey();

            static::assertSame($kind->isTemplate(), $defaultConfigKey !== null, $kind->value);
        }
    }

    private function getAssignableIndex(): ContentLayoutAssignableIndex
    {
        return static::getContainer()->get(ContentLayoutAssignableIndex::class);
    }
}

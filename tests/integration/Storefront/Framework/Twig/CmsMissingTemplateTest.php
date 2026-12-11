<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Framework\StorefrontFrameworkException;
use Twig\Error\RuntimeError;

/**
 * @internal
 */
#[Package('discovery')]
class CmsMissingTemplateTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testSectionsWithTemplateAreRendered(): void
    {
        $page = new CmsPageEntity();
        $page->setUniqueIdentifier(Uuid::randomHex());
        $page->setSections(new CmsSectionCollection([
            $this->createSection('default'),
            $this->createSection('sidebar'),
        ]));

        $output = $this->render('@Storefront/storefront/page/content/detail.html.twig', ['cmsPage' => $page]);

        static::assertStringContainsString('cms-section-default', $output);
        static::assertStringContainsString('cms-section-sidebar', $output);
    }

    /**
     * @see https://github.com/shopware/shopware/issues/4412
     */
    public function testSectionWithoutTemplateThrowsOutsideProduction(): void
    {
        $page = new CmsPageEntity();
        $page->setUniqueIdentifier(Uuid::randomHex());
        $page->setSections(new CmsSectionCollection([
            $this->createSection('deactivated-plugin-section'),
            $this->createSection('default'),
        ]));

        $this->assertRenderingFailsForMissingTemplate(
            '@Storefront/storefront/page/content/detail.html.twig',
            ['cmsPage' => $page],
            '@Storefront/storefront/section/cms-section-deactivated-plugin-section.html.twig',
        );
    }

    /**
     * @see https://github.com/shopware/shopware/issues/4412
     */
    public function testFormBlockElementWithoutTemplateThrowsOutsideProduction(): void
    {
        $slot = new CmsSlotEntity();
        $slot->setId(Uuid::randomHex());
        $slot->setSlot('content');
        $slot->setType('deactivated-plugin-element');

        $block = new CmsBlockEntity();
        $block->setUniqueIdentifier(Uuid::randomHex());
        $block->setType('form');
        $block->setSlots(new CmsSlotCollection([$slot]));

        $this->assertRenderingFailsForMissingTemplate(
            '@Storefront/storefront/block/cms-block-form.html.twig',
            ['block' => $block],
            '@Storefront/storefront/element/cms-element-deactivated-plugin-element.html.twig',
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function assertRenderingFailsForMissingTemplate(string $template, array $parameters, string $missingTemplate): void
    {
        try {
            $this->render($template, $parameters);
            static::fail('Rendering a CMS template that does not exist must throw outside of production');
        } catch (RuntimeError $error) {
            $exception = $error->getPrevious();
            static::assertInstanceOf(StorefrontFrameworkException::class, $exception);
            static::assertSame(StorefrontFrameworkException::CMS_TEMPLATE_NOT_FOUND, $exception->getErrorCode());
            static::assertStringContainsString($missingTemplate, $exception->getMessage());
        }
    }

    private function createSection(string $type): CmsSectionEntity
    {
        $section = new CmsSectionEntity();
        $section->setUniqueIdentifier(Uuid::randomHex());
        $section->setType($type);
        $section->setPosition(0);

        return $section;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function render(string $template, array $parameters): string
    {
        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        return StorefrontTwigRenderer::render(static::getContainer(), $template, $parameters, $context);
    }
}

<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingLanguageLoader;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ProductIndexingLanguageLoader::class)]
class ProductIndexingLanguageLoaderTest extends TestCase
{
    private const OTHER_LANGUAGE = '0190d1d1a0e6727fa0a3a3c9c3c2c0f1';

    public function testLoadsTheLanguagesAssignedToASalesChannel(): void
    {
        $repository = new StaticEntityRepository([$this->languages(Defaults::LANGUAGE_SYSTEM)]);

        $languages = (new ProductIndexingLanguageLoader($repository))->load(Context::createDefaultContext());

        static::assertSame([Defaults::LANGUAGE_SYSTEM], $languages->getKeys());
        static::assertCount(1, $repository->searchedCriteria);
        static::assertEquals([new NotEqualsFilter('salesChannels.id', null)], $repository->searchedCriteria[0]->getFilters());
    }

    public function testSearchesOncePerContext(): void
    {
        $repository = new StaticEntityRepository([
            $this->languages(Defaults::LANGUAGE_SYSTEM),
            $this->languages(self::OTHER_LANGUAGE),
        ]);
        $loader = new ProductIndexingLanguageLoader($repository);
        $context = Context::createDefaultContext();

        $loader->load($context);

        static::assertSame([Defaults::LANGUAGE_SYSTEM], $loader->load($context)->getKeys());
        static::assertCount(1, $repository->searchedCriteria);

        static::assertSame([self::OTHER_LANGUAGE], $loader->load(Context::createDefaultContext())->getKeys());
        static::assertCount(2, $repository->searchedCriteria);
    }

    public function testClearForgetsTheLoadedLanguages(): void
    {
        $repository = new StaticEntityRepository([
            $this->languages(Defaults::LANGUAGE_SYSTEM),
            $this->languages(self::OTHER_LANGUAGE),
        ]);
        $loader = new ProductIndexingLanguageLoader($repository);
        $context = Context::createDefaultContext();

        $loader->load($context);
        $loader->clear();

        static::assertSame([self::OTHER_LANGUAGE], $loader->load($context)->getKeys());
        static::assertCount(2, $repository->searchedCriteria);
    }

    public function testClearsWhenLanguagesOrTheirSalesChannelAssignmentsAreWritten(): void
    {
        static::assertSame([
            'language.written' => 'clear',
            'language.deleted' => 'clear',
            'sales_channel_language.written' => 'clear',
            'sales_channel_language.deleted' => 'clear',
        ], ProductIndexingLanguageLoader::getSubscribedEvents());
    }

    public function testChangesToALoadedCollectionDoNotReachTheNextLoad(): void
    {
        $loader = new ProductIndexingLanguageLoader(new StaticEntityRepository([$this->languages(Defaults::LANGUAGE_SYSTEM)]));
        $context = Context::createDefaultContext();

        $loader->load($context)->remove(Defaults::LANGUAGE_SYSTEM);

        static::assertSame([Defaults::LANGUAGE_SYSTEM], $loader->load($context)->getKeys());
    }

    private function languages(string $id): LanguageCollection
    {
        $language = new LanguageEntity();
        $language->setId($id);

        return new LanguageCollection([$language]);
    }
}

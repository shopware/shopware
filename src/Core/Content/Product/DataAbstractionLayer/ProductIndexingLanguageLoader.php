<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEvents;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelLanguage\SalesChannelLanguageDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('framework')]
class ProductIndexingLanguageLoader implements EventSubscriberInterface
{
    /**
     * @var \WeakMap<Context, LanguageCollection>
     */
    private \WeakMap $languages;

    /**
     * @param EntityRepository<LanguageCollection> $languageRepository
     */
    public function __construct(private readonly EntityRepository $languageRepository)
    {
        $this->languages = new \WeakMap();
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LanguageEvents::LANGUAGE_WRITTEN_EVENT => 'clear',
            LanguageEvents::LANGUAGE_DELETED_EVENT => 'clear',
            SalesChannelLanguageDefinition::ENTITY_NAME . '.written' => 'clear',
            SalesChannelLanguageDefinition::ENTITY_NAME . '.deleted' => 'clear',
        ];
    }

    public function load(Context $context): LanguageCollection
    {
        $languages = $this->languages[$context] ??= $this->search();

        return new LanguageCollection($languages);
    }

    public function clear(): void
    {
        $this->languages = new \WeakMap();
    }

    private function search(): LanguageCollection
    {
        $criteria = new Criteria();
        $criteria->addFilter(new NotEqualsFilter('salesChannels.id', null));

        return $this->languageRepository->search($criteria, Context::createDefaultContext())->getEntities();
    }
}

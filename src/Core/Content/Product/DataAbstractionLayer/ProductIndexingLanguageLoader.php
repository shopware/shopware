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
use Shopware\Core\System\SalesChannel\SalesChannelEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('framework')]
class ProductIndexingLanguageLoader implements EventSubscriberInterface, ResetInterface
{
    private ?LanguageCollection $languages = null;

    /**
     * @param EntityRepository<LanguageCollection> $languageRepository
     */
    public function __construct(private readonly EntityRepository $languageRepository)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LanguageEvents::LANGUAGE_WRITTEN_EVENT => 'reset',
            LanguageEvents::LANGUAGE_DELETED_EVENT => 'reset',
            SalesChannelLanguageDefinition::ENTITY_NAME . '.written' => 'reset',
            SalesChannelLanguageDefinition::ENTITY_NAME . '.deleted' => 'reset',
            SalesChannelEvents::SALES_CHANNEL_DELETED => 'reset',
        ];
    }

    public function load(): LanguageCollection
    {
        $this->languages ??= $this->search();

        return new LanguageCollection($this->languages);
    }

    public function reset(): void
    {
        $this->languages = null;
    }

    private function search(): LanguageCollection
    {
        $criteria = new Criteria();
        $criteria->addFilter(new NotEqualsFilter('salesChannels.id', null));

        return $this->languageRepository->search($criteria, Context::createDefaultContext())->getEntities();
    }
}

<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cookie\Xml;

use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieDefinitionMerger;
use Shopware\Core\Framework\Log\Package;

/**
 * Adds the cookies plugins and bundles declare in `Resources/config/cookies.xml`.
 *
 * @internal
 *
 * @phpstan-import-type CookieDefinition from CookieDefinitionMerger
 */
#[Package('discovery')]
class XmlCookieCollectListener
{
    /**
     * @param list<CookieDefinition> $cookies collected by {@see \Shopware\Core\Content\Cookie\DependencyInjection\CookieXmlCompilerPass}
     */
    public function __construct(
        private readonly CookieDefinitionMerger $cookieDefinitionMerger,
        private readonly array $cookies = [],
    ) {
    }

    public function __invoke(CookieGroupCollectEvent $event): void
    {
        $this->cookieDefinitionMerger->merge(
            $event->cookieGroupCollection,
            $this->cookies,
            $event->getSalesChannelContext()->getSalesChannelId(),
        );
    }
}

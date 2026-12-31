<?php declare(strict_types=1);

namespace Shopware\Storefront\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\AbstractBaselineSeeder;
use Shopware\Storefront\Framework\Seo\SeoUrlRoute\NavigationPageSeoUrlRoute;
use Shopware\Storefront\Framework\Seo\SeoUrlRoute\ProductPageSeoUrlRoute;

/**
 * @internal
 */
#[Package('framework')]
class SeoUrlTemplateSeeder extends AbstractBaselineSeeder
{
    /**
     * The templates of a new installation, they do not change with the default templates of the routes
     */
    private const TEMPLATES = [
        ProductPageSeoUrlRoute::ROUTE_NAME => ['product', '{{ product.translated.name }}/{{ product.productNumber }}'],
        NavigationPageSeoUrlRoute::ROUTE_NAME => ['category', '{% for part in category.seoBreadcrumb %}{{ part }}/{% endfor %}'],
    ];

    public function seed(Connection $connection): void
    {
        foreach (self::TEMPLATES as $routeName => [$entityName, $template]) {
            $this->insert($connection, 'seo_url_template', [
                'id' => $this->id(),
                'route_name' => $routeName,
                'entity_name' => $entityName,
                'template' => $template,
                'is_valid' => 1,
                'is_headless' => 0,
            ]);
        }
    }
}

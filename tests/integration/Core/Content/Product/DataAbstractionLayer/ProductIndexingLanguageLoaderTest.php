<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingLanguageLoader;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class ProductIndexingLanguageLoaderTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    public function testDeletingTheLastSalesChannelOfALanguageRemovesTheLanguage(): void
    {
        $ids = new IdsCollection();
        $localeId = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM locale WHERE code = :code', ['code' => 'fr-FR']);
        $this->createSalesChannel([
            'id' => $ids->get('sales-channel'),
            'domains' => [['url' => 'http://language-loader.test']],
            'languages' => [
                ['id' => Defaults::LANGUAGE_SYSTEM],
                [
                    'id' => $ids->get('language'),
                    'name' => 'test',
                    'localeId' => $localeId,
                    'translationCodeId' => $localeId,
                ],
            ],
        ]);

        $loader = static::getContainer()->get(ProductIndexingLanguageLoader::class);
        static::assertTrue($loader->load()->has($ids->get('language')));

        static::getContainer()->get('sales_channel.repository')->delete(
            [['id' => $ids->get('sales-channel')]],
            Context::createDefaultContext()
        );

        static::assertFalse($loader->load()->has($ids->get('language')));
    }
}

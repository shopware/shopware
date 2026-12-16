<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Maintenance\System\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\CacheTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Maintenance\MaintenanceException;
use Shopware\Core\Maintenance\System\Service\ShopConfigurator;
use Shopware\Core\System\Currency\CurrencyCollection;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Intl\Currencies;

/**
 * @internal
 */
#[Package('framework')]
class ShopConfiguratorTest extends TestCase
{
    use CacheTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private ShopConfigurator $shopConfigurator;

    private SystemConfigService $systemConfigService;

    /**
     * @var EntityRepository<LanguageCollection>
     */
    private EntityRepository $langRepo;

    /**
     * @var EntityRepository<CurrencyCollection>
     */
    private EntityRepository $currencyRepo;

    protected function setUp(): void
    {
        $this->shopConfigurator = static::getContainer()->get(ShopConfigurator::class);
        $this->systemConfigService = static::getContainer()->get(SystemConfigService::class);
        $this->langRepo = static::getContainer()->get('language.repository');
        $this->currencyRepo = static::getContainer()->get('currency.repository');
    }

    public function testUpdateBasicInformation(): void
    {
        $this->shopConfigurator->updateBasicInformation('test-shop', 'shop@test.com');

        static::assertSame('test-shop', $this->systemConfigService->get('core.basicInformation.shopName'));
        static::assertSame('shop@test.com', $this->systemConfigService->get('core.basicInformation.email'));
    }

    public function testSwitchLanguageWithNewLanguage(): void
    {
        $this->shopConfigurator->setDefaultLanguage('es-ES');

        $lang = $this->langRepo->search(new Criteria([Defaults::LANGUAGE_SYSTEM]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($lang);
        static::assertSame('Spanish', $lang->getName());
    }

    public function testSwitchLanguageWithDefaultLocale(): void
    {
        $this->shopConfigurator->setDefaultLanguage('en-GB');

        $lang = $this->langRepo->search(new Criteria([Defaults::LANGUAGE_SYSTEM]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($lang);
        static::assertSame('English', $lang->getName());
    }

    public function testSwitchLanguageWithExistingLanguage(): void
    {
        $this->shopConfigurator->setDefaultLanguage('de-DE');

        $lang = $this->langRepo->search(new Criteria([Defaults::LANGUAGE_SYSTEM]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($lang);
        static::assertSame('Deutsch', $lang->getName());
    }

    public function testSwitchLanguageWithExistingLanguageKeepsTranslationMediaUsages(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $context = Context::createDefaultContext();
        $ids = new IdsCollection();
        $germanLanguageId = $this->getLanguageIdByLocale('de-DE');

        // two products are required, MySQL 9.7 only fails when the cascade updates more than one translation
        foreach (['product-a', 'product-b'] as $product) {
            static::getContainer()->get('product.repository')->create([
                (new ProductBuilder($ids, $product))
                    ->price(100)
                    ->translation($germanLanguageId, 'name', 'Deutscher Name')
                    ->build(),
            ], $context);
        }

        static::getContainer()->get('media.repository')->create([
            ['id' => $ids->create('media-en')],
            ['id' => $ids->create('media-de')],
        ], $context);

        foreach (['product-a', 'product-b'] as $product) {
            foreach ([Defaults::LANGUAGE_SYSTEM => 'media-en', $germanLanguageId => 'media-de'] as $languageId => $media) {
                $connection->insert('product_translation_media_usage', [
                    'product_id' => Uuid::fromHexToBytes($ids->get($product)),
                    'product_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                    'language_id' => Uuid::fromHexToBytes($languageId),
                    'media_id' => Uuid::fromHexToBytes($ids->get($media)),
                ]);
            }
        }

        $this->shopConfigurator->setDefaultLanguage('de-DE');

        $englishLanguageId = $this->getLanguageIdByLocale('en-GB');
        static::assertNotSame(Defaults::LANGUAGE_SYSTEM, $englishLanguageId);

        $usages = $connection->fetchAllKeyValue(
            'SELECT CONCAT(LOWER(HEX(product_id)), \'-\', LOWER(HEX(language_id))), LOWER(HEX(media_id))
             FROM product_translation_media_usage
             WHERE product_id IN (:productIds)',
            ['productIds' => array_values($ids->getByteList(['product-a', 'product-b']))],
            ['productIds' => ArrayParameterType::BINARY]
        );

        $expected = [
            $ids->get('product-a') . '-' . Defaults::LANGUAGE_SYSTEM => $ids->get('media-de'),
            $ids->get('product-a') . '-' . $englishLanguageId => $ids->get('media-en'),
            $ids->get('product-b') . '-' . Defaults::LANGUAGE_SYSTEM => $ids->get('media-de'),
            $ids->get('product-b') . '-' . $englishLanguageId => $ids->get('media-en'),
        ];
        ksort($expected);
        ksort($usages);

        static::assertSame($expected, $usages);
    }

    public function testSwitchLanguageToGermanTranslatesTheCountryStates(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $ids = new IdsCollection();

        // a state that is only translated in the previous system language keeps that name
        $connection->insert('country_state', [
            'id' => $ids->getBytes('state'),
            'country_id' => $connection->fetchOne('SELECT id FROM country LIMIT 1'),
            'short_code' => 'XX-ONLY-EN',
            'created_at' => '2024-01-01 00:00:00.000',
        ]);
        $connection->insert('country_state_translation', [
            'language_id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            'country_state_id' => $ids->getBytes('state'),
            'name' => 'Only English',
            'created_at' => '2024-01-01 00:00:00.000',
        ]);

        $this->shopConfigurator->setDefaultLanguage('de-DE');

        $names = $connection->fetchAllKeyValue(
            'SELECT country_state.short_code, country_state_translation.name
             FROM country_state
             LEFT JOIN country_state_translation
                ON country_state_translation.country_state_id = country_state.id
                AND country_state_translation.language_id = :languageId',
            ['languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );

        static::assertNotContains(null, $names);
        static::assertSame('Only English', $names['XX-ONLY-EN']);
        static::assertSame('Thüringen', $names['DE-TH']);
        static::assertSame('Nordrhein-Westfalen', $names['DE-NW']);
    }

    public function testSwitchLanguageWithUnknownLocaleThrows(): void
    {
        $this->expectExceptionObject(MaintenanceException::shopConfigurationNotValid('Locale with iso-code "xx-XX" not found'));

        $this->shopConfigurator->setDefaultLanguage('xx_XX');
    }

    public function testSwitchLanguageWithoutLocaleOfTheSystemLanguageThrows(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE language SET translation_code_id = NULL WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );

        $this->expectExceptionObject(MaintenanceException::shopConfigurationNotValid('Default language locale not found'));

        $this->shopConfigurator->setDefaultLanguage('de-DE');
    }

    public function testSwitchDefaultCurrencyWithNewCurrency(): void
    {
        $this->shopConfigurator->setDefaultCurrency('RUB');

        $currency = $this->currencyRepo->search(new Criteria([Defaults::CURRENCY]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($currency);
        static::assertSame('RUB', $currency->getSymbol());
        // Derived from the same source as ShopConfigurator::createNewCurrency() so the
        // expectation tracks CLDR data updates instead of pinning one spelling.
        static::assertSame(Currencies::getName('RUB', 'en_GB'), $currency->getName());
        static::assertSame('RUB', $currency->getShortName());
        static::assertSame('RUB', $currency->getIsoCode());
        static::assertSame(1.0, $currency->getFactor());
        static::assertSame(2, $currency->getItemRounding()->getDecimals());
        static::assertSame(0.01, $currency->getItemRounding()->getInterval());
        static::assertTrue($currency->getItemRounding()->roundForNet());
        static::assertSame(2, $currency->getTotalRounding()->getDecimals());
        static::assertSame(0.01, $currency->getTotalRounding()->getInterval());
        static::assertTrue($currency->getTotalRounding()->roundForNet());
    }

    public function testSwitchDefaultCurrencyWithDefaultCurrency(): void
    {
        $this->shopConfigurator->setDefaultCurrency('EUR');

        $currency = $this->currencyRepo->search(new Criteria([Defaults::CURRENCY]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($currency);
        static::assertSame('Euro', $currency->getName());
    }

    public function testSwitchDefaultCurrencyWithExistingCurrency(): void
    {
        $this->shopConfigurator->setDefaultCurrency('GBP');

        $currency = $this->currencyRepo->search(new Criteria([Defaults::CURRENCY]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($currency);
        static::assertSame('Pound', $currency->getName());
        static::assertSame(1.0, $currency->getFactor());

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('isoCode', 'EUR'));

        $oldDefault = $this->currencyRepo->search($criteria, Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertNotNull($oldDefault);
        static::assertSame('Euro', $oldDefault->getName());
        static::assertSame(1.1216169229561337, $oldDefault->getFactor());
    }

    private function getLanguageIdByLocale(string $code): string
    {
        $languageId = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code = :code',
            ['code' => $code]
        );
        static::assertIsString($languageId);

        return $languageId;
    }
}

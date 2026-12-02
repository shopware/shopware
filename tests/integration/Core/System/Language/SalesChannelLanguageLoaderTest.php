<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\Language;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\SalesChannelLanguageLoader;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
class SalesChannelLanguageLoaderTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testAServicesResetLoadsNewlyAssignedLanguages(): void
    {
        $loader = static::getContainer()->get(SalesChannelLanguageLoader::class);
        $loader->loadLanguages();

        $languageId = Uuid::randomHex();
        $localeId = $this->getLocaleId('nl-NL');
        static::getContainer()->get('language.repository')->create([[
            'id' => $languageId,
            'name' => 'Dutch',
            'localeId' => $localeId,
            'translationCodeId' => $localeId,
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]], Context::createDefaultContext());

        static::getContainer()->get('services_resetter')->reset();

        static::assertSame([TestDefaults::SALES_CHANNEL], $loader->loadLanguages()[$languageId] ?? null);
    }

    private function getLocaleId(string $code): string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('code', $code));

        $localeId = static::getContainer()->get('locale.repository')->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertIsString($localeId);

        return $localeId;
    }
}

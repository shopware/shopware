<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class LanguageSeeder extends AbstractSeeder
{
    /**
     * The languages of a new installation, indexed by the code of their locale
     */
    private const LANGUAGES = [
        self::LOCALE_SYSTEM => 'English',
        'de-DE' => 'Deutsch',
    ];

    public function seed(Connection $connection): void
    {
        $locales = $this->load('locale');

        $localeIds = [];
        foreach (array_keys($locales) as $code) {
            $localeIds[$code] = $this->id();
            $this->insert($connection, 'locale', ['id' => $localeIds[$code], 'code' => $code]);
        }

        // the translations of the locales need the languages, which in turn need their locale
        foreach (self::LANGUAGES as $code => $name) {
            $this->insert($connection, 'language', [
                'id' => $code === self::LOCALE_SYSTEM ? Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM) : $this->id(),
                'name' => $name,
                'locale_id' => $localeIds[$code],
                'translation_code_id' => $localeIds[$code],
            ]);
        }

        foreach ($locales as $code => $translations) {
            $this->translate($connection, 'locale_translation', ['locale_id' => $localeIds[$code]], $translations);
        }

        $this->insertEntities($connection, 'snippet_set', 'iso', $this->load('snippet_set'));
    }
}

<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\Traits\ImportTranslationsTrait;
use Shopware\Core\Migration\Traits\Translations;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
class Migration1796983329AddCurrentEnglishUnitaryAuthorities extends MigrationStep
{
    use ImportTranslationsTrait;

    /**
     * Bournemouth, Christchurch and Poole was created in 2019,
     * North and West Northamptonshire in 2021.
     */
    public const STATES = [
        'GB-BCP' => 'Bournemouth, Christchurch and Poole',
        'GB-NNH' => 'North Northamptonshire',
        'GB-WNH' => 'West Northamptonshire',
    ];

    /**
     * The authorities above replaced these. They stay in the database so existing
     * addresses and orders keep referencing them, but are deactivated so customers
     * can no longer select them. A state a merchant has already deactivated is left
     * alone.
     */
    public const REPLACED_STATES = [
        'GB-BMH', // Bournemouth
        'GB-POL', // Poole
        'GB-NTH', // Northamptonshire
    ];

    public function getCreationTimestamp(): int
    {
        return 1796983329;
    }

    public function update(Connection $connection): void
    {
        $countryId = $connection->fetchOne('SELECT id FROM country WHERE iso = \'GB\' AND iso3 = \'GBR\'');

        if (!$countryId) {
            return;
        }

        $existingStates = $connection->fetchFirstColumn(
            'SELECT short_code FROM country_state WHERE short_code IN (:shortCodes)',
            ['shortCodes' => array_keys(self::STATES)],
            ['shortCodes' => ArrayParameterType::STRING]
        );

        $createdAt = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $queue = new MultiInsertQueryQueue($connection, \count(self::STATES), false, true);
        $translations = [];

        foreach (self::STATES as $shortCode => $name) {
            if (\in_array($shortCode, $existingStates, true)) {
                continue;
            }

            $stateId = Uuid::randomBytes();

            $queue->addInsert('country_state', [
                'id' => $stateId,
                'country_id' => $countryId,
                'short_code' => $shortCode,
                'position' => 1,
                'active' => 1,
                'created_at' => $createdAt,
            ]);

            $translations[] = new Translations(
                ['country_state_id' => $stateId, 'name' => $name],
                ['country_state_id' => $stateId, 'name' => $name],
            );
        }

        $queue->execute();

        foreach ($translations as $translation) {
            $this->importTranslation('country_state_translation', $translation, $connection);
        }

        $connection->executeStatement(
            'UPDATE `country_state` SET `active` = 0
             WHERE `country_id` = :countryId AND `short_code` IN (:shortCodes) AND `active` = 1',
            ['countryId' => $countryId, 'shortCodes' => self::REPLACED_STATES],
            ['shortCodes' => ArrayParameterType::STRING]
        );
    }
}

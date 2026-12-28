<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_8;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class Migration1795503100RetireUserRecoveryEntity extends MigrationStep
{
    private const MAIL_TEMPLATE_TYPE = 'user.recovery.request';

    public function getCreationTimestamp(): int
    {
        return 1795503100;
    }

    public function update(Connection $connection): void
    {
        $this->requireTokenVerifier($connection);
        $this->removeAvailableEntity($connection);
    }

    public function updateDestructive(Connection $connection): void
    {
        $this->dropColumnIfExists($connection, 'user_recovery', 'hash');
    }

    private function requireTokenVerifier(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'user_recovery', 'token_verifier')) {
            return;
        }

        // Rows without a verifier predate the 6.7 upgrade and hold no redeemable credential.
        $connection->executeStatement('DELETE FROM `user_recovery` WHERE `token_verifier` IS NULL');

        $this->executeDdlStatement($connection, 'ALTER TABLE `user_recovery` MODIFY COLUMN `token_verifier` BINARY(32) NOT NULL');
    }

    /**
     * MailDataProvider resolves a provider per `available_entities` entry and fails on an unmapped one.
     */
    private function removeAvailableEntity(Connection $connection): void
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT `id`, `available_entities` FROM `mail_template_type` WHERE `technical_name` = :technicalName',
            ['technicalName' => self::MAIL_TEMPLATE_TYPE]
        );

        foreach ($rows as $row) {
            $available = $row['available_entities'];

            if (!\is_string($available) || $available === '') {
                continue;
            }

            $decoded = json_decode($available, true);

            // Leave anything unexpected alone rather than overwrite merchant data.
            if (!\is_array($decoded) || !\array_key_exists('userRecovery', $decoded)) {
                continue;
            }

            unset($decoded['userRecovery']);

            $connection->update(
                'mail_template_type',
                ['available_entities' => $decoded === [] ? null : json_encode($decoded, \JSON_THROW_ON_ERROR)],
                ['id' => $row['id']]
            );
        }
    }
}

<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\MailTemplate\MailTemplateTypes;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Migration\Traits\MailUpdate;
use Shopware\Core\Migration\Traits\UpdateMailTrait;

/**
 * Adds the producer's guarantee terms (PDF and URL) to products and links them in unedited order confirmation mails.
 *
 * @internal
 */
#[Package('inventory')]
class Migration1790906511AddGaranGuaranteeTerms extends MigrationStep
{
    use UpdateMailTrait;

    public function getCreationTimestamp(): int
    {
        return 1790906511;
    }

    public function update(Connection $connection): void
    {
        $columnAdded = $this->addColumn($connection, 'product', 'guarantee_terms_media_id', 'BINARY(16)');
        $this->addColumn($connection, 'product', 'guarantee_terms_url', 'VARCHAR(2048)');

        // inheritance column of the `guaranteeTermsMedia` association, no indexing needed as no product has terms yet
        $this->addColumn($connection, 'product', 'guaranteeTermsMedia', 'BINARY(16)');

        if (!$this->indexExists($connection, 'product', 'fk.product.guarantee_terms_media_id')) {
            $foreignKeyChecks = $connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS');

            // With the checks on, adding a foreign key copies the whole table. A column added in this run has no values to check.
            if ($columnAdded) {
                $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            }

            try {
                $this->executeDdlStatement(
                    $connection,
                    'ALTER TABLE `product`
                    ADD CONSTRAINT `fk.product.guarantee_terms_media_id`
                        FOREIGN KEY (`guarantee_terms_media_id`)
                        REFERENCES `media` (`id`) ON DELETE SET NULL ON UPDATE CASCADE'
                );
            } finally {
                $connection->executeStatement('SET FOREIGN_KEY_CHECKS = ' . $foreignKeyChecks);
            }
        }

        $update = new MailUpdate(MailTemplateTypes::MAILTYPE_ORDER_CONFIRM);
        $update->loadByDirectoryName('order_confirmation_mail');

        $this->updateMail($update, $connection);
    }
}

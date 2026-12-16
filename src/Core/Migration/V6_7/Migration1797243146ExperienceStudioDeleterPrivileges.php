<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Deleting a layout in the Experience Studio deletes its assignments, so the deleter role needs the privileges to delete
 * them. The landing pages of a page are deleted by the server with the page, so the role gets no privilege on landing
 * pages, which would allow the delete of any landing page through the generic API.
 *
 * @internal
 */
#[Package('discovery')]
class Migration1797243146ExperienceStudioDeleterPrivileges extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797243146;
    }

    public function update(Connection $connection): void
    {
        $this->addAdditionalPrivileges($connection, [
            'experience_studio.deleter' => [
                'product_content_layout:delete',
                'category_content_layout:delete',
                'landing_page_content_layout:delete',
            ],
        ]);
    }
}

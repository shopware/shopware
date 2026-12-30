<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\AbstractBaselineSeeder;

/**
 * @internal
 *
 * The seeders of this directory create the base data of the 6.8 baseline from the files of the `data` directory.
 */
#[Package('framework')]
abstract class AbstractSeeder extends AbstractBaselineSeeder
{
    protected const LOCALE_SYSTEM = 'en-GB';

    protected function getReferenceQueries(): array
    {
        return [
            'country' => 'SELECT `iso`, LOWER(HEX(`id`)) FROM `country`',
            'currency' => 'SELECT `iso_code`, LOWER(HEX(`id`)) FROM `currency`',
            'tax' => 'SELECT `name`, LOWER(HEX(`id`)) FROM `tax`',
            'rule' => 'SELECT `name`, LOWER(HEX(`id`)) FROM `rule`',
            'product_sorting' => 'SELECT `url_key`, LOWER(HEX(`id`)) FROM `product_sorting`',
            'mail_template_type' => 'SELECT `technical_name`, LOWER(HEX(`id`)) FROM `mail_template_type`',
            // a mail template is identified by the technical name of its type
            'mail_template' => 'SELECT `mail_template_type`.`technical_name`, LOWER(HEX(`mail_template`.`id`)) FROM `mail_template`
                INNER JOIN `mail_template_type` ON `mail_template_type`.`id` = `mail_template`.`mail_template_type_id`',
            // a layout is identified by its name in the system language
            'cms_page' => 'SELECT `name`, LOWER(HEX(`cms_page_id`)) FROM `cms_page_translation` WHERE `language_id` = UNHEX(\'' . Defaults::LANGUAGE_SYSTEM . '\')',
            'language' => 'SELECT `locale`.`code`, LOWER(HEX(`language`.`id`)) FROM `language` INNER JOIN `locale` ON `locale`.`id` = `language`.`translation_code_id`',
        ];
    }
}

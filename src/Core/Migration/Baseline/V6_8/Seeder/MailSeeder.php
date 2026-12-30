<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class MailSeeder extends AbstractSeeder
{
    /**
     * The content of the mail templates is shared with the migrations, which update the templates of existing shops
     */
    private const FIXTURE_DIRECTORY = __DIR__ . '/../../../Fixtures/mails';

    private const FIXTURE_LANGUAGES = [self::LOCALE_SYSTEM => 'en', 'de-DE' => 'de'];

    private const FIXTURE_CONTENTS = ['content_html' => 'html', 'content_plain' => 'plain'];

    /**
     * The mail templates which were added after the flag `was_modified_by_user`. An update flags all templates
     * that exist at that point, see Migration1774280952AddUserModifiedToMailTemplate.
     */
    private const ADDED_AFTER_MODIFIED_FLAG = ['order_transaction.state.failed'];

    public function seed(Connection $connection): void
    {
        $headerFooter = $this->load('mail_header_footer');
        $headerFooterId = $this->id();
        $this->insert($connection, 'mail_header_footer', ['id' => $headerFooterId, 'system_default' => $headerFooter['system_default']]);
        $this->translate($connection, 'mail_header_footer_translation', ['mail_header_footer_id' => $headerFooterId], $headerFooter['translations']);

        $typeIds = $this->insertEntities($connection, 'mail_template_type', 'technical_name', $this->load('mail_template_type'));

        foreach ($this->load('mail_template') as $type => $template) {
            $translations = $template['translations'];
            unset($template['translations']);

            foreach ($translations as $locale => $translation) {
                foreach (self::FIXTURE_CONTENTS as $column => $kind) {
                    $translations[$locale][$column] = $translation[$column] ?? $this->readFixture($type, $locale, $kind);
                }
            }

            $templateId = $this->id();
            $this->insert($connection, 'mail_template', [
                'id' => $templateId,
                'mail_template_type_id' => $typeIds[$type],
                'was_modified_by_user' => !$this->isInstallation() && !\in_array($type, self::ADDED_AFTER_MODIFIED_FLAG, true),
                ...$template,
            ]);
            $this->translate($connection, 'mail_template_translation', ['mail_template_id' => $templateId], $translations);
        }
    }

    private function readFixture(string $type, string $locale, string $kind): string
    {
        return $this->readFile(\sprintf('%s/%s/%s-%s.html.twig', self::FIXTURE_DIRECTORY, $type, self::FIXTURE_LANGUAGES[$locale], $kind));
    }
}

<?php declare(strict_types=1);

namespace Shopware\Administration\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\AbstractBaselineSeeder;

/**
 * @internal
 */
#[Package('framework')]
class MailTemplateSeeder extends AbstractBaselineSeeder
{
    private const SSO_USER_INVITE = 'admin_sso_user_invite';

    /**
     * The content of the mail template is shared with the migration, which creates the template in existing shops
     */
    private const SSO_USER_INVITE_CONTENT = __DIR__ . '/../../../V6_7/assets/sso_user_invitation_mail.%s.%s';

    public function seed(Connection $connection): void
    {
        $typeId = $this->id();
        $this->insert($connection, 'mail_template_type', [
            'id' => $typeId,
            'technical_name' => self::SSO_USER_INVITE,
            'available_entities' => new \stdClass(),
        ]);
        $this->translate($connection, 'mail_template_type_translation', ['mail_template_type_id' => $typeId], [
            'en-GB' => ['name' => 'Sso user invitation'],
            'de-DE' => ['name' => 'Sso Benutzer einladung'],
        ]);

        $templateId = $this->id();
        $this->insert($connection, 'mail_template', [
            'id' => $templateId,
            'mail_template_type_id' => $typeId,
            'system_default' => 1,
            // an update flags all mail templates that exist when the flag is added
            'was_modified_by_user' => !$this->isInstallation(),
        ]);
        $this->translate($connection, 'mail_template_translation', ['mail_template_id' => $templateId], [
            'en-GB' => [
                'sender_name' => 'Admin',
                'subject' => '{{ nameOfInviter }} invited you to join {{ storeName }}',
                'description' => 'Shopware Sso admin Invitation',
                ...$this->readContent('en-GB'),
            ],
            'de-DE' => [
                'sender_name' => 'Admin',
                'subject' => '{{ nameOfInviter }} hat dich eingeladen, {{ storeName }} beizutreten',
                'description' => 'Shopware Sso Admin Einladung',
                ...$this->readContent('de-DE'),
            ],
        ]);
    }

    /**
     * @return array{content_html: string, content_plain: string}
     */
    private function readContent(string $locale): array
    {
        return [
            'content_html' => $this->readFile(\sprintf(self::SSO_USER_INVITE_CONTENT, $locale, 'html.twig')),
            'content_plain' => $this->readFile(\sprintf(self::SSO_USER_INVITE_CONTENT, $locale, 'txt')),
        ];
    }
}

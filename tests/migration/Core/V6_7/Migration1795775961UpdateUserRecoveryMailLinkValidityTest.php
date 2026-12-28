<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\MailTemplate\MailTemplateTypes;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1795775961UpdateUserRecoveryMailLinkValidity;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(Migration1795775961UpdateUserRecoveryMailLinkValidity::class)]
class Migration1795775961UpdateUserRecoveryMailLinkValidityTest extends TestCase
{
    use MigrationTestTrait;

    public function testCreationTimestamp(): void
    {
        static::assertSame(1795775961, (new Migration1795775961UpdateUserRecoveryMailLinkValidity())->getCreationTimestamp());
    }

    public function testUntouchedDefaultsAnnounceThirtyMinutes(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        (new Migration1795775961UpdateUserRecoveryMailLinkValidity())->update($connection);

        $english = $this->fetchTranslation($connection, 'en-GB');
        static::assertStringContainsString('valid for the next 30 minutes', $english['content_html']);
        static::assertStringContainsString('valid for the next 30 minutes', $english['content_plain']);
        static::assertStringNotContainsString('2 hours', $english['content_html']);
        static::assertStringNotContainsString('2 hours', $english['content_plain']);

        $german = $this->fetchTranslation($connection, 'de-DE');
        static::assertStringContainsString('nächsten 30 Minuten gültig', $german['content_html']);
        static::assertStringContainsString('nächsten 30 Minuten gültig', $german['content_plain']);
        static::assertStringNotContainsString('2 Stunden', $german['content_html']);
        static::assertStringNotContainsString('2 Stunden', $german['content_plain']);
    }

    public function testTemplatesEditedByTheMerchantKeepTheirWording(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $languageId = $this->fetchLanguageId($connection, 'en-GB');
        static::assertNotNull($languageId);

        $connection->executeStatement(
            'UPDATE `mail_template_translation`
             SET `content_html` = :content, `content_plain` = :content, `updated_at` = :updatedAt
             WHERE `mail_template_id` = :templateId AND `language_id` = :languageId',
            [
                'content' => 'Our own wording, valid for the next 2 hours.',
                'updatedAt' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'templateId' => $this->fetchSystemMailTemplateId($connection),
                'languageId' => $languageId,
            ]
        );

        (new Migration1795775961UpdateUserRecoveryMailLinkValidity())->update($connection);

        $english = $this->fetchTranslation($connection, 'en-GB');
        static::assertSame('Our own wording, valid for the next 2 hours.', $english['content_html']);
        static::assertSame('Our own wording, valid for the next 2 hours.', $english['content_plain']);
    }

    /**
     * @return array{content_html: string, content_plain: string}
     */
    private function fetchTranslation(Connection $connection, string $localeCode): array
    {
        $languageId = $this->fetchLanguageId($connection, $localeCode);
        static::assertNotNull($languageId);

        $translation = $connection->fetchAssociative(
            'SELECT `content_html`, `content_plain`
             FROM `mail_template_translation`
             WHERE `mail_template_id` = :templateId AND `language_id` = :languageId',
            [
                'templateId' => $this->fetchSystemMailTemplateId($connection),
                'languageId' => $languageId,
            ]
        );

        if (!$translation) {
            static::fail(\sprintf('No %s translation of the user recovery mail template found', $localeCode));
        }

        static::assertIsString($translation['content_html']);
        static::assertIsString($translation['content_plain']);

        return ['content_html' => $translation['content_html'], 'content_plain' => $translation['content_plain']];
    }

    private function fetchSystemMailTemplateId(Connection $connection): string
    {
        $templateId = $connection->fetchOne(
            'SELECT `mail_template`.`id`
             FROM `mail_template`
                 INNER JOIN `mail_template_type`
                     ON `mail_template`.`mail_template_type_id` = `mail_template_type`.`id`
             WHERE `mail_template_type`.`technical_name` = :type AND `mail_template`.`system_default` = 1',
            ['type' => MailTemplateTypes::MAILTYPE_USER_RECOVERY_REQUEST]
        );

        static::assertIsString($templateId);

        return $templateId;
    }
}

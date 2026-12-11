<?php declare(strict_types=1);

namespace Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateType;

use Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateTypeTranslation\MailTemplateTypeTranslationCollection;
use Shopware\Core\Content\MailTemplate\MailTemplateCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCustomFieldsTrait;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterTypeWidening;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeWidening;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

/**
 * @codeCoverageIgnore
 */
#[Package('after-sales')]
class MailTemplateTypeEntity extends Entity
{
    use EntityCustomFieldsTrait;
    use EntityIdTrait;

    protected ?string $name = null;

    protected string $technicalName;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $availableEntities = null;

    protected ?MailTemplateTypeTranslationCollection $translations = null;

    protected ?MailTemplateCollection $mailTemplates = null;

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $templateData = null;

    #[ReturnTypeWidening(version: 'v6.8.0', newType: '?string')]
    public function getName(): string
    {
        /** @deprecated tag:v6.8.0 - Remove the fallback when the return type becomes nullable. */
        return $this->name ?? '';
    }

    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'name', newType: '?string')]
    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getTechnicalName(): string
    {
        return $this->technicalName;
    }

    public function setTechnicalName(string $technicalName): void
    {
        $this->technicalName = $technicalName;
    }

    public function getTranslations(): ?MailTemplateTypeTranslationCollection
    {
        return $this->translations;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getAvailableEntities(): ?array
    {
        return $this->availableEntities;
    }

    /**
     * @param array<string, mixed>|null $availableEntities
     */
    public function setAvailableEntities(?array $availableEntities): void
    {
        $this->availableEntities = $availableEntities;
    }

    public function setTranslations(MailTemplateTypeTranslationCollection $translations): void
    {
        $this->translations = $translations;
    }

    public function getMailTemplates(): ?MailTemplateCollection
    {
        return $this->mailTemplates;
    }

    public function setMailTemplates(MailTemplateCollection $mailTemplates): void
    {
        $this->mailTemplates = $mailTemplates;
    }

    /**
     * @return array<string, mixed>|null
     *
     * @deprecated tag:v6.8.0 - Will be removed without replacement.
     */
    public function getTemplateData(): ?array
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0')
        );

        return $this->templateData;
    }

    /**
     * @param array<string, mixed>|null $templateData
     *
     * @deprecated tag:v6.8.0 - Will be removed without replacement.
     */
    public function setTemplateData(?array $templateData): void
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0')
        );

        $this->templateData = $templateData;
    }
}

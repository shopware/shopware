<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook;

use Shopware\Core\Framework\Api\Acl\IdentityType;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Integration\IntegrationEntity;
use Shopware\Core\System\User\UserEntity;

/**
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\Adapter\Twig\TwigFieldVisibilityTest
 */
#[Package('framework')]
class WebhookEntity extends Entity
{
    use EntityIdTrait;

    protected string $name;

    protected string $eventName;

    protected string $url;

    protected bool $onlyLiveVersion;

    protected ?string $appId = null;

    protected ?string $ownerUserId = null;

    protected ?UserEntity $ownerUser = null;

    protected ?string $ownerIntegrationId = null;

    protected ?IntegrationEntity $ownerIntegration = null;

    /**
     * @internal
     */
    protected ?IdentityType $ownerType = null;

    /**
     * @internal
     */
    protected ?string $secret = null;

    /**
     * @deprecated tag:v6.8.0 - Use `endpointState` from `GET /api/app-system/webhook/state`. Removed with WEBHOOKS_REWORK.
     */
    protected bool $active;

    /**
     * @deprecated tag:v6.8.0 - Failure counters are internal; read `endpointState` from `GET /api/app-system/webhook/state`. Removed with WEBHOOKS_REWORK.
     */
    protected int $errorCount;

    protected ?AppEntity $app = null;

    /**
     * @var list<string>|null
     */
    protected ?array $aclRoleIds = null;

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getEventName(): string
    {
        return $this->eventName;
    }

    public function setEventName(string $eventName): void
    {
        $this->eventName = $eventName;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }

    public function getOnlyLiveVersion(): bool
    {
        return $this->onlyLiveVersion;
    }

    public function setOnlyLiveVersion(bool $onlyLiveVersion): void
    {
        $this->onlyLiveVersion = $onlyLiveVersion;
    }

    public function getAppId(): ?string
    {
        return $this->appId;
    }

    public function setAppId(?string $appId): void
    {
        $this->appId = $appId;
    }

    public function getApp(): ?AppEntity
    {
        return $this->app;
    }

    public function setApp(?AppEntity $app): void
    {
        $this->app = $app;
    }

    public function getOwnerUserId(): ?string
    {
        return $this->ownerUserId;
    }

    public function setOwnerUserId(?string $ownerUserId): void
    {
        $this->ownerUserId = $ownerUserId;
    }

    public function getOwnerUser(): ?UserEntity
    {
        return $this->ownerUser;
    }

    public function setOwnerUser(?UserEntity $ownerUser): void
    {
        $this->ownerUser = $ownerUser;
    }

    public function getOwnerIntegrationId(): ?string
    {
        return $this->ownerIntegrationId;
    }

    public function setOwnerIntegrationId(?string $ownerIntegrationId): void
    {
        $this->ownerIntegrationId = $ownerIntegrationId;
    }

    public function getOwnerIntegration(): ?IntegrationEntity
    {
        return $this->ownerIntegration;
    }

    public function setOwnerIntegration(?IntegrationEntity $ownerIntegration): void
    {
        $this->ownerIntegration = $ownerIntegration;
    }

    /**
     * @internal
     */
    public function getOwnerType(): ?IdentityType
    {
        return $this->ownerType;
    }

    /**
     * @internal
     */
    public function setOwnerType(?IdentityType $ownerType): void
    {
        $this->ownerType = $ownerType;
    }

    /**
     * @internal
     */
    public function getSecret(): ?string
    {
        $this->checkIfPropertyAccessIsAllowed('secret');

        return $this->secret;
    }

    /**
     * @internal
     */
    public function setSecret(#[\SensitiveParameter] ?string $secret): void
    {
        $this->secret = $secret;
    }

    /**
     * @deprecated tag:v6.8.0 - Use `endpointState` from `GET /api/app-system/webhook/state`. Removed with WEBHOOKS_REWORK.
     *
     * @phpstan-ignore shopware.deprecatedMethod (legacy BC accessor)
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @deprecated tag:v6.8.0 - The health model owns the active flag. Removed with WEBHOOKS_REWORK.
     *
     * @phpstan-ignore shopware.deprecatedMethod (legacy BC accessor)
     */
    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    /**
     * @deprecated tag:v6.8.0 - Failure counters are internal; read `endpointState` from `GET /api/app-system/webhook/state`. Removed with WEBHOOKS_REWORK.
     *
     * @phpstan-ignore shopware.deprecatedMethod (legacy BC accessor)
     */
    public function getErrorCount(): int
    {
        return $this->errorCount;
    }

    /**
     * @deprecated tag:v6.8.0 - The health model owns failure counting. Removed with WEBHOOKS_REWORK.
     *
     * @phpstan-ignore shopware.deprecatedMethod (legacy BC accessor)
     */
    public function setErrorCount(int $errorCount): void
    {
        $this->errorCount = $errorCount;
    }

    /**
     * @return list<string>|null
     */
    public function getAclRoleIds(): ?array
    {
        return $this->aclRoleIds;
    }

    /**
     * @param list<string>|null $aclRoleIds
     */
    public function setAclRoleIds(?array $aclRoleIds): void
    {
        $this->aclRoleIds = $aclRoleIds;
    }
}

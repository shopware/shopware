<?php declare(strict_types=1);

namespace Shopware\Core\System\User;

use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Content\ImportExport\Aggregate\ImportExportLog\ImportExportLogCollection;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleCollection;
use Shopware\Core\Framework\ContentSystem\Workspace\ContentWorkspaceCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCustomFieldsTrait;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterTypeWidening;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeWidening;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\WebhookCollection;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryCollection;
use Shopware\Core\System\User\Aggregate\UserAccessKey\UserAccessKeyCollection;
use Shopware\Core\System\User\Aggregate\UserConfig\UserConfigCollection;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;

#[Package('fundamentals@framework')]
class UserEntity extends Entity
{
    use EntityCustomFieldsTrait;
    use EntityIdTrait;

    protected string $localeId;

    protected ?string $avatarId = null;

    protected string $username;

    /**
     * @internal
     */
    protected string $password;

    protected string $firstName;

    protected string $lastName;

    protected ?string $title = null;

    protected string $email;

    protected bool $active = true;

    protected ?bool $admin = null;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $mcpAllowlist = null;

    protected ?AclRoleCollection $aclRoles = null;

    protected ?LocaleEntity $locale = null;

    protected ?MediaEntity $avatarMedia = null;

    protected ?MediaCollection $media = null;

    protected ?UserAccessKeyCollection $accessKeys = null;

    protected ?UserConfigCollection $configs = null;

    protected ?WebhookCollection $webhooks = null;

    protected ?StateMachineHistoryCollection $stateMachineHistoryEntries = null;

    protected ?ImportExportLogCollection $importExportLogEntries = null;

    /**
     * @deprecated tag:v6.8.0 - The recoveryUser association was removed.
     */
    protected ?UserRecoveryEntity $recoveryUser = null;

    /**
     * @internal
     */
    protected ?string $storeToken = null;

    protected ?\DateTimeInterface $lastUpdatedPasswordAt = null;

    protected ?OrderCollection $createdOrders = null;

    protected ?OrderCollection $updatedOrders = null;

    protected ?CustomerCollection $createdCustomers = null;

    protected ?CustomerCollection $updatedCustomers = null;

    protected ?ContentWorkspaceCollection $createdContentWorkspaces = null;

    protected string $timeZone = 'UTC';

    public function getStateMachineHistoryEntries(): ?StateMachineHistoryCollection
    {
        return $this->stateMachineHistoryEntries;
    }

    public function setStateMachineHistoryEntries(StateMachineHistoryCollection $stateMachineHistoryEntries): void
    {
        $this->stateMachineHistoryEntries = $stateMachineHistoryEntries;
    }

    public function getImportExportLogEntries(): ?ImportExportLogCollection
    {
        return $this->importExportLogEntries;
    }

    public function setImportExportLogEntries(ImportExportLogCollection $importExportLogEntries): void
    {
        $this->importExportLogEntries = $importExportLogEntries;
    }

    public function getLocaleId(): string
    {
        return $this->localeId;
    }

    public function setLocaleId(string $localeId): void
    {
        $this->localeId = $localeId;
    }

    public function getAvatarId(): ?string
    {
        return $this->avatarId;
    }

    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'avatarId', newType: '?string')]
    public function setAvatarId(string $avatarId): void
    {
        $this->avatarId = $avatarId;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setUsername(string $username): void
    {
        $this->username = $username;
    }

    /**
     * @internal
     */
    public function getPassword(): string
    {
        $this->checkIfPropertyAccessIsAllowed('password');

        return $this->password;
    }

    /**
     * @internal
     */
    public function setPassword(#[\SensitiveParameter] string $password): void
    {
        $this->password = $password;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): void
    {
        $this->firstName = $firstName;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): void
    {
        $this->lastName = $lastName;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    public function getActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function getLocale(): ?LocaleEntity
    {
        return $this->locale;
    }

    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'locale', newType: '?' . LocaleEntity::class)]
    public function setLocale(LocaleEntity $locale): void
    {
        $this->locale = $locale;
    }

    public function getAvatarMedia(): ?MediaEntity
    {
        return $this->avatarMedia;
    }

    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'avatarMedia', newType: '?' . MediaEntity::class)]
    public function setAvatarMedia(MediaEntity $avatarMedia): void
    {
        $this->avatarMedia = $avatarMedia;
    }

    public function getMedia(): ?MediaCollection
    {
        return $this->media;
    }

    public function setMedia(MediaCollection $media): void
    {
        $this->media = $media;
    }

    public function getAccessKeys(): ?UserAccessKeyCollection
    {
        return $this->accessKeys;
    }

    public function setAccessKeys(UserAccessKeyCollection $accessKeys): void
    {
        $this->accessKeys = $accessKeys;
    }

    public function getConfigs(): ?UserConfigCollection
    {
        return $this->configs;
    }

    public function setConfigs(UserConfigCollection $configs): void
    {
        $this->configs = $configs;
    }

    /**
     * @deprecated tag:v6.8.0 - The recoveryUser association was removed.
     */
    public function getRecoveryUser(): ?UserRecoveryEntity
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'The recoveryUser association was removed.');

        return $this->recoveryUser;
    }

    /**
     * @deprecated tag:v6.8.0 - The recoveryUser association was removed.
     */
    public function setRecoveryUser(UserRecoveryEntity $recoveryUser): void
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'The recoveryUser association was removed.');

        $this->recoveryUser = $recoveryUser;
    }

    /**
     * @internal
     */
    public function getStoreToken(): ?string
    {
        $this->checkIfPropertyAccessIsAllowed('storeToken');

        return $this->storeToken;
    }

    /**
     * @internal
     */
    public function setStoreToken(#[\SensitiveParameter] ?string $storeToken): void
    {
        $this->storeToken = $storeToken;
    }

    #[ReturnTypeWidening(version: 'v6.8.0', newType: '?bool')]
    public function isAdmin(): bool
    {
        /** @deprecated tag:v6.8.0 - Remove the fallback when the return type becomes nullable. */
        return $this->admin ?? false;
    }

    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'admin', newType: '?bool')]
    public function setAdmin(bool $admin): void
    {
        $this->admin = $admin;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMcpAllowlist(): ?array
    {
        return $this->mcpAllowlist;
    }

    /**
     * @param array<string, mixed>|null $mcpAllowlist
     */
    public function setMcpAllowlist(?array $mcpAllowlist): void
    {
        $this->mcpAllowlist = $mcpAllowlist;
    }

    public function getAclRoles(): ?AclRoleCollection
    {
        return $this->aclRoles;
    }

    public function setAclRoles(AclRoleCollection $aclRoles): void
    {
        $this->aclRoles = $aclRoles;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): void
    {
        $this->title = $title;
    }

    public function getCreatedOrders(): ?OrderCollection
    {
        return $this->createdOrders;
    }

    public function setCreatedOrders(OrderCollection $createdOrders): void
    {
        $this->createdOrders = $createdOrders;
    }

    public function getUpdatedOrders(): ?OrderCollection
    {
        return $this->updatedOrders;
    }

    public function setUpdatedOrders(OrderCollection $updatedOrders): void
    {
        $this->updatedOrders = $updatedOrders;
    }

    public function getCreatedCustomers(): ?CustomerCollection
    {
        return $this->createdCustomers;
    }

    public function setCreatedCustomers(CustomerCollection $createdCustomers): void
    {
        $this->createdCustomers = $createdCustomers;
    }

    public function getUpdatedCustomers(): ?CustomerCollection
    {
        return $this->updatedCustomers;
    }

    public function setUpdatedCustomers(CustomerCollection $updatedCustomers): void
    {
        $this->updatedCustomers = $updatedCustomers;
    }

    public function getCreatedContentWorkspaces(): ?ContentWorkspaceCollection
    {
        return $this->createdContentWorkspaces;
    }

    public function setCreatedContentWorkspaces(ContentWorkspaceCollection $createdContentWorkspaces): void
    {
        $this->createdContentWorkspaces = $createdContentWorkspaces;
    }

    public function getLastUpdatedPasswordAt(): ?\DateTimeInterface
    {
        return $this->lastUpdatedPasswordAt;
    }

    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'lastUpdatedPasswordAt', newType: '?' . \DateTimeInterface::class)]
    public function setLastUpdatedPasswordAt(\DateTimeInterface $lastUpdatedPasswordAt): void
    {
        $this->lastUpdatedPasswordAt = $lastUpdatedPasswordAt;
    }

    public function getTimeZone(): string
    {
        return $this->timeZone;
    }

    public function setTimeZone(string $timeZone): void
    {
        $this->timeZone = $timeZone;
    }

    /**
     * @internal
     */
    public function getWebhooks(): ?WebhookCollection
    {
        $this->checkIfPropertyAccessIsAllowed('webhooks');

        return $this->webhooks;
    }

    /**
     * @internal
     */
    public function setWebhooks(WebhookCollection $webhooks): void
    {
        $this->webhooks = $webhooks;
    }
}

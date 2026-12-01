<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Recovery;

use Shopware\Core\Content\Flow\Dispatching\Action\FlowMailVariables;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\EventData\EntityType;
use Shopware\Core\Framework\Event\EventData\EventDataCollection;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\Framework\Event\EventData\ScalarValueType;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;
use Shopware\Core\Framework\Event\SensitiveMail;
use Shopware\Core\Framework\Event\UserAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\NotHookable;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\UserEntity;
use Symfony\Contracts\EventDispatcher\Event;

#[Package('fundamentals@framework')]
#[NotHookable]
#[SensitiveMail]
class UserRecoveryRequestEvent extends Event implements UserAware, MailAware, ScalarValuesAware, FlowEventAware
{
    final public const EVENT_NAME = 'user.recovery.request';

    private readonly UserRecoveryStruct $recovery;

    private ?UserRecoveryEntity $userRecovery = null;

    private ?MailRecipientStruct $mailRecipientStruct = null;

    public function __construct(
        UserRecoveryStruct|UserRecoveryEntity $userRecovery,
        private readonly string $resetUrl,
        private readonly Context $context
    ) {
        if ($userRecovery instanceof UserRecoveryEntity) {
            $this->userRecovery = $userRecovery;
            $this->recovery = self::structFromEntity($userRecovery);

            return;
        }

        $this->recovery = $userRecovery;
    }

    public function getName(): string
    {
        return self::EVENT_NAME;
    }

    public function getRecoveryData(): UserRecoveryStruct
    {
        return $this->recovery;
    }

    public function getRecoveryId(): string
    {
        return $this->recovery->getRecoveryId();
    }

    public function getUserRecovery(): UserRecoveryEntity
    {
        return $this->userRecovery ??= $this->buildLegacyEntity();
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public static function getAvailableData(): EventDataCollection
    {
        return (new EventDataCollection())
            ->add('userRecovery', new EntityType(UserRecoveryDefinition::class))
            ->add('resetUrl', new ScalarValueType('string'))
        ;
    }

    /**
     * @return array<string, scalar|array<mixed>|null>
     */
    public function getValues(): array
    {
        return [
            FlowMailVariables::RESET_URL => $this->resetUrl,
        ];
    }

    public function getMailStruct(): MailRecipientStruct
    {
        if (!$this->mailRecipientStruct instanceof MailRecipientStruct) {
            $recipient = $this->recovery->getUser();

            $this->mailRecipientStruct = new MailRecipientStruct([
                $recipient->getEmail() => $recipient->getFirstName() . ' ' . $recipient->getLastName(),
            ]);
        }

        return $this->mailRecipientStruct;
    }

    public function getSalesChannelId(): ?string
    {
        return null;
    }

    public function getResetUrl(): string
    {
        return $this->resetUrl;
    }

    /**
     * Returns the recovery row id, not the user id, use {@see getRecoveryId()} for an unambiguous accessor.
     */
    public function getUserId(): string
    {
        return $this->recovery->getRecoveryId();
    }

    private static function structFromEntity(UserRecoveryEntity $recovery): UserRecoveryStruct
    {
        $user = $recovery->getUser();

        return new UserRecoveryStruct(
            $recovery->getId(),
            $recovery->getUserId(),
            $user?->getUsername() ?? '',
            ($createdAt = $recovery->getCreatedAt()) !== null ? \DateTimeImmutable::createFromInterface($createdAt) : null,
            new UserRecoveryRecipientStruct(
                $user?->getEmail() ?? '',
                $user?->getFirstName() ?? '',
                $user?->getLastName() ?? '',
            )
        );
    }

    private function buildLegacyEntity(): UserRecoveryEntity
    {
        $recipient = $this->recovery->getUser();

        $user = new UserEntity();
        $user->setId($this->recovery->getUserId());
        $user->setUsername($this->recovery->getUsername());
        $user->setEmail($recipient->getEmail());
        $user->setFirstName($recipient->getFirstName());
        $user->setLastName($recipient->getLastName());

        $recovery = new UserRecoveryEntity();
        $recovery->setId($this->recovery->getRecoveryId());
        $recovery->setUserId($this->recovery->getUserId());
        $recovery->setHash('');
        $recovery->setUser($user);

        if (($createdAt = $this->recovery->getCreatedAt()) !== null) {
            $recovery->setCreatedAt($createdAt);
        }

        return $recovery;
    }
}

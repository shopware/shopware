<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Subscriber;

use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Aggregate\UserAccessKey\UserAccessKeyDefinition;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\System\User\UserException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class AdminUserWriteValidator implements EventSubscriberInterface
{
    public function __construct(private readonly WriteOutcome $writeOutcome)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PreWriteValidationEvent::class => 'preValidate',
        ];
    }

    public function preValidate(PreWriteValidationEvent $event): void
    {
        $source = $event->getContext()->getSource();

        // no system scope exemption, the user and access key delete routes write in system scope
        if (!$source instanceof AdminApiSource || $source->isAdmin()) {
            return;
        }

        // integrations have no user, so they cannot own protected user fields or access keys
        $callerId = $source->getUserId() !== null ? Uuid::fromHexToBytes($source->getUserId()) : null;

        $this->validateUsers($event, $callerId);
        $this->validateAccessKeys($event, $callerId);
    }

    /**
     * A non-admin may only change their own password or email, or delete their own user.
     * An existing administrator's username and active state also require an administrator.
     */
    private function validateUsers(PreWriteValidationEvent $event, ?string $callerId): void
    {
        $commands = $event->getExplicitCommandsForEntity(UserDefinition::ENTITY_NAME);
        foreach ($this->writeOutcome->touchedRows($commands, ['admin']) as $user) {
            // Only existing users count, including users deleted and recreated in this write.
            if ($user->getStoredValue('admin') === null) {
                continue;
            }

            if (($user->isDeleted || $user->payloadContainsAny('password', 'email')) && $user->primaryKey['id'] !== $callerId) {
                throw UserException::userChangeNotAllowed();
            }

            if ($user->payloadContainsAny('username', 'active') && $user->getStoredValue('admin')) {
                throw UserException::userChangeNotAllowed();
            }
        }
    }

    /**
     * A non-admin may only create, change or delete their own access keys.
     * The user of an existing key can't be changed, `user_access_key.user_id` is immutable.
     */
    private function validateAccessKeys(PreWriteValidationEvent $event, ?string $callerId): void
    {
        $commands = $event->getExplicitCommandsForEntity(UserAccessKeyDefinition::ENTITY_NAME);
        foreach ($commands as $command) {
            // Check every insert, even if a later delete or insert replaces its payload.
            if ($command instanceof InsertCommand && isset($command->getPayload()['user_id']) && $command->getPayload()['user_id'] !== $callerId) {
                throw UserException::userChangeNotAllowed();
            }
        }

        foreach ($this->writeOutcome->touchedRows($commands, ['user_id']) as $key) {
            $ownerId = $key->getStoredValue('user_id');
            if ($ownerId !== null && $ownerId !== $callerId) {
                throw UserException::userChangeNotAllowed();
            }
        }
    }
}

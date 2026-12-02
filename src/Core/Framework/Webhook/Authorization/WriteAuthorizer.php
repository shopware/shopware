<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Authorization;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\AclRoles;
use Shopware\Core\Framework\Api\Acl\ApiCaller;
use Shopware\Core\Framework\Api\Acl\IdentityType;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\OutcomeRow;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;
use Shopware\Core\Framework\Webhook\Authorization\Subscription\Subscriber;
use Shopware\Core\Framework\Webhook\Authorization\Subscription\SubscriptionValidator;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\WebhookException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Decides whether a write to webhooks is allowed: who may change a webhook, and which roles and events it may use.
 *
 * @internal
 */
#[Package('framework')]
class WriteAuthorizer
{
    private const COLUMNS = ['event_name', 'acl_role_ids', 'app_id', 'owner_integration_id', 'owner_user_id', 'owner_type', 'secret', 'active'];

    private const OPERATOR_PRIVILEGE = 'system.plugin_maintain';

    public function __construct(
        private readonly SubscriptionValidator $subscriptionValidator,
        private readonly AclRoleLoader $aclRoleLoader,
        private readonly WriteOutcome $writeOutcome,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Every change to an existing webhook must be allowed, and each webhook is then judged as it will be after the
     * write. A webhook rejected by one check is not checked further.
     *
     * @param list<WriteCommand> $commands the webhook writes, in the order they are run
     *
     * @return list<HttpException>
     */
    public function getViolations(array $commands, Context $context): array
    {
        if ($commands === [] || $context->getScope() === Context::SYSTEM_SCOPE) {
            return [];
        }

        $rows = [];
        foreach ($this->writeOutcome->touchedRows($commands, self::COLUMNS) as $row) {
            $rows[Uuid::fromBytesToHex($row->primaryKey['id'])] = $row;
        }

        $stored = array_filter($rows, $this->changesStoredWebhook(...));
        $violations = $this->getModificationViolations($stored, $context);
        $violations += $this->getSecretViolations(array_diff_key($rows, $violations));
        $violations += $this->getOperatorSwitchOnViolations(array_diff_key($stored, $violations), $context);

        $written = array_filter($rows, static fn (OutcomeRow $row): bool => $row->payloadContainsAny('event_name', 'acl_role_ids'));
        $violations += $this->getAclRoleIdsViolations(array_diff_key($written, $violations));
        $violations += $this->getSubscriptionViolations(array_diff_key($written, $violations), $context);

        return array_values($violations);
    }

    /**
     * Only the owner, or an admin, may change or delete an app-less webhook, and nobody may change an app's webhook.
     *
     * @param array<string, OutcomeRow> $rows the stored webhooks the write changes or deletes, keyed by webhook id
     *
     * @return array<string, HttpException> keyed by webhook id
     */
    private function getModificationViolations(array $rows, Context $context): array
    {
        $source = $context->getSource();
        $violations = [];

        foreach ($rows as $webhookId => $row) {
            $subscription = WebhookSubscription::fromRow($row->toStoredArray());
            if ($subscription?->belongsToApp()) {
                // an admin may still switch an app's webhook on or off, e.g. after it was disabled for failing
                if (!$row->payloadContainsOnly('active', 'updated_at') || !$source instanceof AdminApiSource || !$source->isAdmin()) {
                    $violations[$webhookId] = WebhookException::appWebhookNotModifiable($webhookId);
                }

                continue;
            }

            // a webhook without an app or owner has no subscription, so only an admin may change it
            if (!$source instanceof AdminApiSource || $source->isAdmin() || $subscription?->isOwnedBy($source)) {
                continue;
            }

            $violations[$webhookId] = WebhookException::webhookNotOwned($webhookId);
        }

        return $violations;
    }

    /**
     * A webhook of an app's integration is signed with the app secret, so it can't have its own secret.
     *
     * @param array<string, OutcomeRow> $rows keyed by webhook id
     *
     * @return array<string, HttpException> keyed by webhook id
     */
    private function getSecretViolations(array $rows): array
    {
        $violations = [];
        foreach ($rows as $webhookId => $row) {
            if ($row->getPayloadValue('secret') !== null
                && $row->getResultingValue('owner_type') === IdentityType::AppIntegration->value) {
                $violations[$webhookId] = $this->writeViolation(
                    $row,
                    '/secret',
                    'Webhooks of an app are signed with the app secret, so secret can\'t be set.'
                );
            }
        }

        return $violations;
    }

    /**
     * A webhook an operator switched off is switched back on only by an admin user who may maintain plugins, the
     * same rule as the operator's deactivate route.
     *
     * @param array<string, OutcomeRow> $rows the stored webhooks the write changes or deletes, keyed by webhook id
     *
     * @return array<string, HttpException> keyed by webhook id
     */
    private function getOperatorSwitchOnViolations(array $rows, Context $context): array
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource || ($source->getUserId() !== null && $source->isAllowed(self::OPERATOR_PRIVILEGE))) {
            return [];
        }

        $switchedOn = array_keys(array_filter(
            $rows,
            static fn (OutcomeRow $row): bool => !$row->isDeleted && (bool) $row->getPayloadValue('active')
        ));
        if ($switchedOn === [] || !Feature::isActive('WEBHOOKS_REWORK')) {
            return [];
        }

        /** @var list<string> $operatorDisabled */
        $operatorDisabled = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(webhook_id)) FROM webhook_health
             WHERE webhook_id IN (:ids) AND endpoint_state = :disabled AND disabled_origin = :operator',
            [
                'ids' => Uuid::fromHexToBytesList($switchedOn),
                'disabled' => EndpointState::Disabled->value,
                'operator' => DisabledOrigin::Operator->value,
            ],
            ['ids' => ArrayParameterType::BINARY]
        );

        $violations = [];
        foreach ($operatorDisabled as $webhookId) {
            $violations[$webhookId] = WebhookException::webhookOperatorDisabled($webhookId);
        }

        return $violations;
    }

    /**
     * aclRoleIds is either left out, to use all of the owner's roles, or a list of role ids.
     *
     * @param array<string, OutcomeRow> $rows keyed by webhook id
     *
     * @return array<string, HttpException> keyed by webhook id
     */
    private function getAclRoleIdsViolations(array $rows): array
    {
        $violations = [];
        foreach ($rows as $webhookId => $row) {
            $aclRoleIds = $row->getPayloadValue('acl_role_ids');
            if (!\is_string($aclRoleIds)) {
                continue;
            }

            $aclRoleIds = Json::decodeToList($aclRoleIds);
            if ($aclRoleIds === []) {
                $message = 'aclRoleIds must not be empty. Leave it out to use all of the owner\'s roles.';
            } elseif (array_filter($aclRoleIds) !== $aclRoleIds) {
                $message = 'aclRoleIds must not contain empty entries.';
            } else {
                continue;
            }

            $violations[$webhookId] = $this->writeViolation($row, '/aclRoleIds', $message, $aclRoleIds);
        }

        return $violations;
    }

    /**
     * @param list<string>|null $invalidValue
     */
    private function writeViolation(OutcomeRow $row, string $path, string $message, ?array $invalidValue = null): WriteConstraintViolationException
    {
        return new WriteConstraintViolationException(
            new ConstraintViolationList([new ConstraintViolation($message, $message, [], null, $path, $invalidValue)]),
            $row->path,
        );
    }

    /**
     * For writes through the Admin API, the listed aclRoleIds must exist and be held by the owner, and the subscribed
     * event must be covered by the webhook's roles. An update is judged on the stored webhook with the update applied.
     *
     * @param array<string, OutcomeRow> $rows keyed by webhook id
     *
     * @return array<string, HttpException> keyed by webhook id
     */
    private function getSubscriptionViolations(array $rows, Context $context): array
    {
        $caller = ApiCaller::of($context->getSource());
        if ($caller === null) {
            return [];
        }

        $written = array_filter(array_map(static fn (OutcomeRow $row): ?WebhookSubscription => WebhookSubscription::fromRow($row->toResultingArray()), $rows));
        if ($written === []) {
            return [];
        }

        [$webhookRoles, $violations] = $this->resolveRoles($rows, $written);
        $rolePrivileges = $this->aclRoleLoader->getPrivilegesForRoles(array_merge(...array_column($webhookRoles, 'roleIds')));

        $subscriptions = [];
        $privileges = [];
        foreach ($webhookRoles as $webhookId => $roles) {
            $subscriptions[$webhookId] = $written[$webhookId]->eventName;
            $privileges[$webhookId] = $this->resolvePrivileges($roles, $rolePrivileges);
        }

        $refusals = $this->subscriptionValidator->validate($subscriptions, $privileges, Subscriber::api($caller), $context);

        foreach ([...array_keys($refusals->notHookable), ...array_keys($refusals->notPermitted)] as $webhookId) {
            $violations[$webhookId] = WebhookException::webhookEventNotPermitted($subscriptions[$webhookId]);
        }

        foreach ($refusals->missingPrivileges as $webhookId => $missing) {
            $violations[$webhookId] = WebhookException::webhookEventPrivilegesMissing($subscriptions[$webhookId], $missing);
        }

        return $violations;
    }

    /**
     * The roles each webhook will act with: its owner's roles, limited to its aclRoleIds when set. A webhook whose
     * written aclRoleIds lists a role that does not exist or that its owner does not hold is rejected.
     *
     * @param array<string, OutcomeRow> $rows keyed by webhook id
     * @param array<string, WebhookSubscription> $written keyed by webhook id
     *
     * @return array{array<string, AclRoles>, array<string, HttpException>} the roles and the violations, both keyed by webhook id
     */
    private function resolveRoles(array $rows, array $written): array
    {
        $owners = $this->aclRoleLoader->getRoles(
            $this->getOwnerIdsOf($written, IdentityType::User),
            $this->getOwnerIdsOf($written, IdentityType::Integration, IdentityType::AppIntegration),
        );
        $listedRoleIds = array_merge(...array_map(
            static fn (WebhookSubscription $webhook): array => $webhook->aclRoleIds ?? [],
            array_values($written)
        ));
        $existingRoleIds = array_keys($this->aclRoleLoader->getPrivilegesForRoles($listedRoleIds));

        $webhookRoles = [];
        $violations = [];
        foreach ($written as $webhookId => $webhook) {
            $roles = $owners->rolesFor($webhook->ownerId, $webhook->ownerType);
            if ($roles === null) {
                continue;
            }

            if ($webhook->aclRoleIds !== null) {
                $roles = $roles->intersect($webhook->aclRoleIds);
            }

            $unknown = array_values(array_unique(array_diff($webhook->aclRoleIds ?? [], $existingRoleIds)));
            $notHeld = array_values(array_unique(array_diff($webhook->aclRoleIds ?? [], $roles->roleIds, $unknown)));
            if (($unknown !== [] || $notHeld !== []) && $rows[$webhookId]->payloadContainsAny('acl_role_ids')) {
                $violations[$webhookId] = $this->aclRolesRejected($rows[$webhookId], $unknown, $notHeld);

                continue;
            }

            $webhookRoles[$webhookId] = $roles;
        }

        return [$webhookRoles, $violations];
    }

    /**
     * @param array<string, WebhookSubscription> $written keyed by webhook id
     *
     * @return list<string>
     */
    private function getOwnerIdsOf(array $written, IdentityType ...$types): array
    {
        return array_column(
            array_filter($written, static fn (WebhookSubscription $webhook): bool => \in_array($webhook->ownerType, $types, true)),
            'ownerId'
        );
    }

    /**
     * @param list<string> $unknown
     * @param list<string> $notHeld
     */
    private function aclRolesRejected(OutcomeRow $row, array $unknown, array $notHeld): WriteConstraintViolationException
    {
        $violations = new ConstraintViolationList();
        foreach ($unknown as $roleId) {
            $violations->add($this->aclRoleViolation('Role "{{ roleId }}" does not exist.', $roleId));
        }

        foreach ($notHeld as $roleId) {
            $violations->add($this->aclRoleViolation('Role "{{ roleId }}" is not held by the webhook\'s owner.', $roleId));
        }

        return new WriteConstraintViolationException($violations, $row->path);
    }

    private function aclRoleViolation(string $template, string $roleId): ConstraintViolation
    {
        return new ConstraintViolation(
            str_replace('{{ roleId }}', $roleId, $template),
            $template,
            ['{{ roleId }}' => $roleId],
            null,
            '/aclRoleIds',
            $roleId,
        );
    }

    /**
     * A webhook that exists before the write, so the write changes or deletes it.
     */
    private function changesStoredWebhook(OutcomeRow $row): bool
    {
        return !$row->isNew || $row->isDeleted;
    }

    /**
     * @param array<string, AclPrivilegeCollection> $rolePrivileges
     *
     * @return list<string>|null null for unrestricted roles, which may subscribe to everything
     */
    private function resolvePrivileges(AclRoles $roles, array $rolePrivileges): ?array
    {
        if ($roles->unrestricted) {
            return null;
        }

        $privileges = [];
        foreach ($roles->roleIds as $roleId) {
            $privileges = [...$privileges, ...($rolePrivileges[$roleId] ?? new AclPrivilegeCollection([]))->getPrivileges()];
        }

        return array_values(array_unique($privileges));
    }
}

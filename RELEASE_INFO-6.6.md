# 6.6.10.34 (upcoming)

## Security Fixes

### Administration password recovery tokens are no longer stored

Shopware stored the raw Administration password reset token in `user_recovery.hash`, so any read of that
table — a backup, a replica, a support dump — exposed a usable credential for every administrator with a
reset in progress. Only a SHA-256 verifier of the token is stored now, and the token itself exists only in
the emailed link.

Two consequences for integrations:

- `UserRecoveryEntity::getHash()` returns an opaque random value unrelated to the reset token. Nothing can
  reconstruct a reset link from the database any more. The field was never readable through the Admin API or
  the Sync API, so only PHP code with user or system scope is affected.
- Recovery links issued before the update stop working, because a verifier cannot be derived from a stored
  token. Affected administrators request a new link. Every such link was already within two hours of
  expiring.

An outstanding recovery link is now invalidated when the account's password or email address changes, or
when the account is deactivated; a deactivated account cannot complete a reset. Reactivation needs a fresh
request. An expired token, or one whose account was deactivated, resolves to nothing rather than still
identifying the account.

If your integration needs to know that a recovery was issued, subscribe to `user.recovery.request` and read
`UserRecoveryRequestEvent::getRecoveryData()`.

A reset link is valid for 30 minutes instead of two hours. A migration rewrites the shipped
`user.recovery.request` mail template, which announced two hours, in English and German. Templates that were
edited in the Administration are left untouched, so adjust their wording yourself.

### Administration password recovery records are protected

The Administration recovery entity permits DAL reads and writes in user and system scope.
Integrations that initiate recovery should use `POST /api/_action/user/user-recovery`.
Generic Admin API and Sync API operations denied by the entity protection return HTTP 403 with error code `0`.

### Administration password recovery link validation

Start recovery with `POST /api/_action/user/user-recovery` and the user's `email`.

Check a token with `POST /api/_action/user/user-recovery/token/check`, sending it in the JSON body under
the `token` key, so that it is not recorded in access logs, proxies or browser history.
`GET /api/_action/user/user-recovery/hash` still works with its `hash` query parameter and is removed in 6.8.

Complete the reset with `PATCH /api/_action/user/user-recovery/password`. Send the token under `token`;
the `hash` field is still accepted.

A rejected reset no longer echoes the submitted value back in the error response, and token check responses
are sent with `Cache-Control: private, no-store`.

Checking and redeeming a recovery token are limited per client network through the new
`shopware.api.rate_limiter.user_recovery_token` limit, so a token cannot be guessed. Setups behind a proxy
or a headless frontend must configure trusted proxies to keep the real client IP.

## Core

### Recipient details for Administration recovery emails

`UserRecoveryRequestEvent` now carries a `Shopware\Core\System\User\Recovery\UserRecoveryStruct` instead of
the `user_recovery` DAL entity. Listeners read it with `getRecoveryData()`:

```php
public function onRecoveryRequested(UserRecoveryRequestEvent $event): void
{
    $recovery = $event->getRecoveryData();

    $recovery->getRecoveryId();
    $recovery->getUserId();
    $recovery->getUser()->getEmail();
    $recovery->getUser()->getFirstName();
    $recovery->getUser()->getLastName();
}
```

`getUserRecovery()` keeps working and rebuilds the entity in memory, so `getHash()` on it returns an empty
string. It is removed in 6.8.

Flow mail templates are unaffected: `userRecovery.user.firstName`, `userRecovery.user.lastName` and
`resetUrl` keep resolving. Custom templates that rebuilt the reset link from `userRecovery.hash` must be
updated — the token is no longer stored.

### Renamed recovery methods

The reset value is a bearer token, not a hash. These replacements exist now; the old names keep working and
are removed in 6.8.

| Old | Replacement |
| --- | --- |
| `UserRecoveryService::checkHash()` | `UserRecoveryService::checkToken()` |
| `UserRecoveryService::getUserByHash()` | `UserRecoveryService::getRecoveryByToken()` |
| `userRecoveryService.checkHash()` (Administration) | `userRecoveryService.checkToken()` |
| `userRecoveryService.updateUserPassword($hash, …)` (Administration) | same method, first parameter is now the token |

`getUserByHash()` returned a `UserEntity`; `getRecoveryByToken()` returns the recovery struct, which carries
the account's username and recipient details without loading the entity.

### Administration recovery records are owned by SQL

The `user_recovery` table is written only by the recovery actions, through
`Shopware\Core\System\User\Recovery\UserRecoveryStorage`. `UserRecoveryDefinition`, `UserRecoveryEntity`
and `UserRecoveryCollection` stay available for reads and are removed in 6.8, together with the
`user_recovery.repository` service and the DAL events of that entity. Move repository writes for the reset
workflow to the recovery actions, and listeners that detected issuance through DAL write events to
`user.recovery.request`.

For a rolling deployment, apply the database migrations before routing recovery requests to upgraded
application processes or starting upgraded workers.

# 6.6.10.32 (upcoming)

## Security Fixes

### API association compatibility

Admin API and Store API requests, and app scripts using `services.repository` or `services.store`, ignore requested associations that are not visible in the caller's API scope, including their nested criteria.
Selections in `fields` that traverse a non-visible association are also ignored.
Valid selections and associations or fields added by server code are preserved.
If no field selections remain, the normal read behavior applies, with API response visibility still enforced.
These selections are ignored silently, including in debug mode.
Starting with 6.8, these requests fail with HTTP 400 and `FRAMEWORK__ACCESSOR_NOT_ALLOWED`; remove non-visible associations and field selections that traverse them before upgrading.
Filters, sorting and aggregations retain their existing validation.
App permissions do not grant additional association visibility through `services.store`.

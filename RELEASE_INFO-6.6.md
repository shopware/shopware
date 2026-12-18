# 6.6.10.34 (upcoming)

## Security Fixes

### Twig templates can no longer render arbitrary controllers

Twig `controller()` now accepts only controllers that are explicitly allowed for a template sub-request.
A template can no longer use `render(controller(...))` to call a PHP function, a service method, or a controller action and thereby skip that action's route checks.
`render()`, `render_*()`, and `fragment_uri()` check every controller reference again, also one passed as the `alt` option.
A fragment URL passed to `render()` or `render_esi()`, directly or as the `alt` option, is rejected with `FRAMEWORK__TWIG_FRAGMENT_URI_NOT_ALLOWED`.

Embed a real route with `render_esi(path('route_name'))` or `render(url('route_name'))` instead.
The profiler query explain action and the Symfony Web Profiler panels remain available in development.
A plugin that still needs an unrouted template call tags that controller service with `shopware.twig.allowed_controller` and sets the `controller` attribute to `ClassName::method`:

```xml
<service id="MyPlugin\Controller\MyFragmentController">
    <tag name="controller.service_arguments"/>
    <tag name="shopware.twig.allowed_controller" controller="MyPlugin\Controller\MyFragmentController::renderAction"/>
</service>
```

That call does not pass through the route's access checks, and the template cannot supply the context, sales channel, OAuth, or maintenance attributes of that request, so only tag an action that is safe to render from any template.
A rejected reference fails template rendering with `FRAMEWORK__TWIG_CONTROLLER_NOT_ALLOWED`.

### Apps publish assets only to their own asset directory

Shopware now publishes the assets of an App only to the App's own directory below `public/bundles`.
Installing or updating an App fails with status code `400` in these cases:

- `FRAMEWORK__INVALID_ASSET_DIRECTORY`: the App name does not resolve to a directory of its own.
- `FRAMEWORK__ASSET_DIRECTORY_IN_USE`: a bundle, a plugin or another App already uses that directory.
  A plugin counts even when it is not installed, so remove it from the shop to install or update the App.
- `FRAMEWORK__INVALID_ASSET_PATH`: a file in `Resources/public` resolves to a path outside that directory.

`bin/console assets:install` skips an App in these cases and prints a warning.

### App asset validation

Fixed an app vulnerability that could publish executable files and web server configuration to the public filesystem.
App assets are now validated before publication.
Apps may publish stylesheets, scripts, source maps, JSON, WebAssembly, web manifests and fonts, and every file type of `shopware.filesystem.allowed_extensions`, which also limits public media uploads.
Script and server configuration files are rejected regardless of this configuration, also when the script extension is not the last one of the file name.
Unsupported files are skipped and logged; regenerating the assets of active apps also removes previously published copies.
Theme asset directories of apps must be located inside the app; other directories are skipped and logged.

App authors must use supported file types.
HTML is not allowed by default, so apps that ship HTML pages, for example a bundled PDF viewer or an iframe page, must serve them from their own server.
A shop that changed `shopware.filesystem.allowed_extensions` changes what apps may publish as well.
Extensions added through `MediaFileExtensionWhitelistEvent` do not apply to app assets.
If your shop needs HTML files from apps, add `html` to `shopware.filesystem.allowed_extensions` and serve the public filesystem from a separate domain or with a `Content-Security-Policy: sandbox` header.

Operators must clean up files that were published before the update:

- Run `bin/console assets:install --force` and `bin/console theme:compile` without `--keep-assets` after the update.
- Delete unsupported files from the `bundles/` directories of inactive or removed apps.
  Asset installation only regenerates active apps.
- Delete directories in `theme/` that no sales channel uses anymore.
  Compiling a theme writes a new directory, and the scheduled task `theme.delete_files` removes the old one only after a grace period.
- Apply the cleanup to every storage that serves the public filesystem, for example a remote bucket, and purge CDN and proxy caches.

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

### Authenticator apps for local Administration users

Set up a second factor in your profile.
Password clients using `POST /api/oauth/token` must handle HTTP 400 MFA challenges and resubmit the password with the requested proof.
The `user_mfa` table stores verification state and keeps active and pending seeds together in the encrypted `totp_secrets` column.
The authenticator requires the XChaCha20-Poly1305 functions in PHP's sodium extension.
Keep the original `APP_SECRET` available while 6.6 credentials depend on it.
After verifying the user's identity, another administrator can reset the pairing in Users & permissions or an operator can run `bin/console user:reset-mfa USERNAME`.

Configure the per-account limit for authenticator codes under `shopware.api.rate_limiter.oauth_mfa`.
If you run multiple application servers, share the rate limiter cache and lock backend across them.

Upgrade directly to a 6.7 release with local TOTP support.
Earlier 6.7 releases accept passwords alone.
The 6.7 database migration moves the seeds into the encrypted secret store using the original `APP_SECRET` and clears `user_mfa.totp_secrets`.
The 6.8 destructive migration removes the empty column.
If `APP_SECRET` changed, pass its original 6.6 value as `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` only to the process running the migrations.
Block Administration and Admin API traffic during intermediate upgrades and follow the [migration instructions](adr/2026-12-17-local-administration-totp-backport.md).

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

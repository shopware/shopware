---
title: Local Administration TOTP in Shopware 6.6
date: 2026-12-17
area: framework
tags: [authentication, mfa, administration]
---

## Context

Operators on 6.6 need a second factor for local Administration accounts before upgrading.
Keep the backport limited to individual enrollment and recovery.
The 6.7 implementation introduces a reusable secret store.

## Decision

Verify the local password and authenticator before issuing tokens, including requests for a verified user token.
Serialize validation and token issuance under a user lock.
Record the last accepted time step to prevent code reuse.
Recovery codes, remembered devices and role policies are outside this backport.

![Sign-in challenge](assets/administration-totp-66-login.png)

### Rate limiting

The Administration submits the password and each response to the MFA challenge to `POST /api/oauth/token`.
The existing OAuth limiter counts each request and resets on a successful grant.
Its default key combines the username and client IP address, so attempts against one account from different addresses have separate limits.

A six-digit code has only one million possible values, and clock tolerance can make up to three codes valid at once.
[NIST SP 800-63B-4, section 3.1.4.2](https://pages.nist.gov/800-63-4/sp800-63b/authenticators/) requires account-level rate limiting for short OTPs.
Shopware therefore uses the existing `time_backoff` policy with a separate `oauth_mfa` limit keyed by the user ID after password verification.
This keeps the limit independent of the client IP address and lets operators configure it without storing counters in `user_mfa`.

Login, sensitive actions and enrollment share the same limit.
Only a submitted code that reaches verification consumes an attempt.
Requesting a prompt or starting setup again neither consumes an attempt nor clears previous failures.
Successful code verification resets the counter.
By default, five failed codes trigger a five-minute wait before the next attempt.
Each further failure starts another five-minute wait, and the counter expires after 24 hours of inactivity.
These thresholds are Shopware defaults and can be changed under `shopware.api.rate_limiter.oauth_mfa`.
In 6.6 the final threshold is the first throttled request, so a single threshold of six allows five attempts.
Deployments with multiple application servers need a shared rate limiter cache and lock backend to enforce one limit across all servers.

### Enrollment and replacement

1. In their profile, the user enters their current password under **Authenticator app** and selects **Set up authenticator**.
2. Shopware verifies the password, generates a new TOTP secret and stores it encrypted as a pending credential.
   The `mfa_setup` response contains the setup key, a locally generated QR code and a separate **setup ticket**.
   The ticket is a random 48-character hexadecimal string that identifies this attempt to pair an authenticator.
   The Administration keeps it in memory while the dialog is open, so the user never needs to copy it.
3. The user scans the QR code with an authenticator app or enters the setup key manually.
   Both carry the same TOTP secret, which lets the app generate the same time-based codes as Shopware.
4. The user enters a six-digit code from the app within ten minutes.
   The Administration repeats the password grant with `mfa_action=confirm`, the ticket in `mfa_ticket` and the code in `totp`.
   Shopware verifies the password and compares the hash of the submitted ticket with the hash stored for this user's pending setup.
   Only a matching, unexpired ticket allows Shopware to check the code against the pending secret.
5. Once the code matches, Shopware activates the pending secret, consumes the ticket and records the accepted time step.
   The user cannot reuse that code for the next login.

The ticket connects the confirmation request to the QR code the user saw.
For example, starting setup in a second tab replaces the pending secret and ticket hash.
The first tab can no longer confirm the new pairing, even if the user enters a valid code from the second tab.
A mistyped code leaves the ticket usable until setup expires, subject to the rate limit.
After expiry the user must start again and scan a new QR code.

To switch phones, the user selects **Replace authenticator** and supplies their password and a code from the current app.
This prevents someone who knows only the password from pairing their own device.
The current authenticator remains active until the user confirms a code from the new app.
At that point Shopware replaces the active secret and stops accepting codes generated with the old secret.
If the user no longer has access to the current app, they need assisted recovery.

![Authenticator status in Users and permissions](assets/administration-totp-66-users.png)

### Assisted recovery

Another administrator selects **Reset authenticator** for the affected user in **Users & permissions**.
The administrator confirms their own password and, if enrolled, their authenticator code.
The Administration sends the resulting access token with the `user-verified` scope.
The API requires a valid Administration token with this scope, just as it does for other sensitive user management actions.

An operator with console access can also run `bin/console user:reset-mfa USERNAME`.
Either action revokes the old authenticator and the user's sessions, cancels any pending setup and requires a new pairing.

1. Shopware shows the administrator a **reset ticket** in the reset dialog or prints it in the operator's terminal.
   This is a new random 48-character hexadecimal string that the affected user can redeem once to start enrollment.
   Shopware stores only its hash and a 15-minute expiry time.
2. The administrator or operator verifies the user's identity independently and shares the ticket privately.
3. At the next login, the user enters their password and pastes the ticket into **Setup ticket from your administrator**.
   The Administration sends it as `mfa_ticket` in response to `mfa_reset_required`.
4. Shopware consumes the reset ticket immediately and returns a new QR code and a separate ten-minute setup ticket.
   The Administration handles this second ticket automatically, just as it does during normal enrollment.
   Shopware issues login tokens only after the user confirms a code from the new authenticator.

If the reset ticket expires or the user abandons the new pairing, the administrator or operator must issue another reset ticket.
The account stays protected against password-only login throughout recovery.

Self-service recovery codes can follow in a separate change.
Users could save those codes during enrollment and use one after losing their authenticator without contacting an administrator.

## Storage

We backport only local TOTP to keep the maintenance release independent of the general secret store and its key management.
Both 6.6 and 6.7 keep the enrollment status, replay counter and ticket hashes and expiry times in `user_mfa`.
The 6.6 schema adds one nullable column, `totp_secrets`.

The column contains a random nonce followed by the encrypted JSON object with the named seeds.
During initial setup only `pending` is present.
When replacing an authenticator, Shopware keeps `active` and `pending` together until the user confirms a code from the replacement.
Confirmation writes only the new `active` seed, and a reset clears the entire column.
Each write uses a fresh nonce and authenticated XChaCha20-Poly1305 encryption bound to the user ID.

Enrollment and verification require both XChaCha20-Poly1305 functions in PHP's sodium extension.
If either function is unavailable, the operation fails without disabling the second factor.
Shopware derives the key directly from `APP_SECRET` with a fixed domain prefix.
Use a random `APP_SECRET` with at least 32 bytes and keep it consistent across all nodes.
Keep the matching `APP_SECRET` separately for each database backup.
Shopware needs it to decrypt the stored TOTP secrets and check codes from the existing authenticators after a restore.
Protect both backups because anyone with the database and its matching `APP_SECRET` can recover every TOTP secret.
There is no independent encryption key, key version or online re-encryption command in 6.6.
Changing or losing `APP_SECRET` makes existing seeds unreadable.
Restore the original key or use administrator or CLI resets to authorize a new pairing.
If the seed itself was exposed, replace the authenticator even after restoring the key.

## Upgrade

**Keep the original `APP_SECRET` and upgrade directly to a 6.7 release that supports local TOTP.**
The regular database migrations move active and pending TOTP secrets into the encrypted secret store for every account.
No separate command or user login is required.
Users keep their existing authenticator apps and do not need to scan a new QR code.

The 6.7 migration writes each seed to a separate entry in the secret store and sets `user_mfa.totp_secrets` to `NULL` in the same transaction.
All other MFA state stays in the same row.
The 6.8 destructive migration drops the column only after all values have been cleared.

Earlier 6.7 releases accept passwords alone, even for accounts that had MFA enabled on 6.6.
If you must pass through one of those releases, keep Administration and Admin API traffic blocked and workers stopped until the upgrade is complete.

The managed updater checks the target version if any user has an active authenticator or a pending reset.
The draft assumes that `6.7.18.0` will be the first compatible release.
Confirm the actual version before shipping the backport and update the check and its test together if needed.
The CLI prepare step can only warn because it does not know the target version.
Composer and manual deployments can bypass both checks.

If you customized `oauth_mfa`, review the final threshold when upgrading.
With a single threshold, 6.7 allows the configured number of attempts before throttling, so use five to retain the default behavior.

### Upgrade procedure

1. Pause Administration and Admin API traffic and stop workers.
   Back up the 6.6 database and save its matching `APP_SECRET` separately.
   Rolling back after the migration requires restoring both.
2. Run the normal upgrade with the original user IDs and `user_mfa` table intact.
   The migration decrypts the 6.6 secrets with `APP_SECRET`.
   It encrypts them with the same `SHOPWARE_ENCRYPTION_KEY` as the application, falling back to `APP_SECRET` if no dedicated key is configured.
   Make these keys available in the migration process's environment.
3. Before restarting workers and reopening access, check that an enrolled user still needs a code after entering their password and can sign in with their existing app.

### If the application secret changed

If you already changed `APP_SECRET`, supply its original 6.6 value as `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` only to the process running the migrations.
For example, load `OLD_APP_SECRET` from your secret manager and run the usual CLI upgrade step with that value.

```sh
SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_APP_SECRET" bin/console system:update:finish
```

### If the migration fails

An unreadable secret or an existing pairing for the same user and purpose stops the upgrade.
Shopware rolls back the affected batch and keeps completed batches.
Keep traffic paused, correct the reported problem and rerun the upgrade with the same target encryption key.
The migration skips secrets it already moved.

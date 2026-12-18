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
This keeps the limit independent of the client IP address and lets operators configure it without storing counters in `user_totp`.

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
2. Shopware verifies the password, generates a random secret and stores it encrypted as a pending credential.
   Shopware generates the QR code locally so the secret stays between Shopware and the user.
3. The user scans the QR code with an authenticator app or enters the setup key manually.
   Both carry the same secret, which lets the app generate the same time-based codes as Shopware.
4. The user enters a six-digit code from the app within ten minutes.
   The Administration submits the code with the password and a random setup ticket that identifies this enrollment attempt.
   Shopware stores only the ticket digest and checks it against the user's pending setup.
5. Once the code matches, Shopware activates the pending secret, consumes the ticket and records the accepted time step.
   The user cannot reuse that code for the next login.

Scanning the QR code alone leaves the account unchanged.
If setup expires, the user must start again and scan the new QR code.
Starting again invalidates the previous setup ticket.

To switch phones, the user selects **Replace authenticator** and supplies their password and a code from the current app.
This prevents someone who knows only the password from pairing their own device.
The current authenticator remains active until the user confirms a code from the new app.
At that point Shopware replaces the active secret and stops accepting codes generated with the old secret.
If the user no longer has access to the current app, they need assisted recovery.

![Authenticator status in Users and permissions](assets/administration-totp-66-users.png)

### Assisted recovery

A recently verified administrator may reset another user in Users & permissions.
An operator may also run `bin/console user:reset-mfa USERNAME`.
Verify the user's identity independently and deliver the single-use ticket privately.
Reset revokes the existing credentials and requires the password, a ticket valid for 15 minutes and a new pairing.
An abandoned pairing or expired reset requires another ticket.

## Storage

Use a random nonce per write and authenticated XChaCha20-Poly1305 encryption bound to the user ID and the active or pending purpose.
Enrollment and verification require both XChaCha20-Poly1305 functions in PHP's sodium extension.
If either function is unavailable, the operation fails without disabling the second factor.
Derive the key directly from APP_SECRET with a fixed domain prefix.
Use a random APP_SECRET with at least 32 bytes and keep it consistent across all nodes.
Store the nonce followed by the ciphertext in the user_totp row.
Protect database backups and back up the key separately.
An attacker with both can recover every seed.
There is no independent encryption key, key version or online re-encryption command in 6.6.
Changing or losing APP_SECRET makes existing seeds unreadable.
Restore the original key or use administrator or CLI resets to authorize a new pairing.
If the seed itself was exposed, replace the authenticator even after restoring the key.

## Upgrade

Prefer an upgrade directly to a release with local TOTP and the encrypted store.
The managed updater checks protected and reset-pending accounts before deactivating extensions.
The planned minimum target is 6.7.18.0.
Confirm the first supported release before shipping this backport and adjust the guard and test together if needed.

The CLI prepare step has no target version and warns the operator.
Composer and manual deployments can bypass both checks.
Earlier 6.7 code accepts password-only authentication even while the database retains the credential.
Keep Administration and Admin API traffic blocked across any such intermediate step and stop old application workers.
Preserve the user_totp table, user IDs and APP_SECRET.
If you customized `oauth_mfa`, review the final threshold when upgrading.
With a single threshold, 6.7 allows the configured number of attempts before throttling, so use five to retain the default behavior.

After database migrations on the 6.7 target with local TOTP support, run `bin/console system:secret-store:rotate` once per shared database.
This imports active and pending credentials for every user, including dormant accounts, without changing phone pairings.
An unchanged `APP_SECRET` needs no extra configuration.
If it changed, supply the original raw 6.6 secret from your secret manager only for the command.

```sh
SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_APP_SECRET" bin/console system:secret-store:rotate
```

If you also need to rotate a different dedicated key on the target, keep the 6.6 `APP_SECRET` unchanged during the import and supply the former dedicated key in `SHOPWARE_PREVIOUS_ENCRYPTION_KEY`.
Change `APP_SECRET` after the import succeeds with the new dedicated key.

An unreadable or conflicting credential rolls back the affected batch.
Resolve the cause and retry with the required keys.
After success, rerun without previous keys and confirm both counts are zero.
Keep the old key separately for restoring older backups.
Verify that a password alone fails and a new code from the existing authenticator succeeds before reopening traffic.
Rollback after import requires restoring the matching database and key backup.

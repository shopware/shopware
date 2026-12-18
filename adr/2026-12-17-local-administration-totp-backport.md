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
During setup, show the QR code locally and activate the seed only after a valid code.
Serialize validation and token issuance under a user lock.
Record the last accepted time step and throttle failed attempts per user.
Replacement requires the old factor.
A recently verified administrator may reset another user in Users & permissions.
An operator may also run `bin/console user:reset-mfa USERNAME`.
Verify the user's identity independently and deliver the single-use ticket privately.
Reset revokes the existing credentials and requires the password, a ticket valid for 15 minutes and a new pairing.
An abandoned pairing or expired reset requires another ticket.
Recovery codes, remembered devices and role policies are outside this backport.

![Sign-in challenge](assets/administration-totp-66-login.png)

![Authenticator status in Users and permissions](assets/administration-totp-66-users.png)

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

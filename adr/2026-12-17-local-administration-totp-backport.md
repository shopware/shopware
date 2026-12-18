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
The scope has no expiry separate from the access token, which lasts ten minutes by default.
Because a reset lets someone pair a new device, the API only accepts a verified token issued within the last five minutes.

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

Use a random nonce per write and authenticated XChaCha20-Poly1305 encryption bound to the user ID and the active or pending purpose.
Enrollment and verification require both XChaCha20-Poly1305 functions in PHP's sodium extension.
If either function is unavailable, the operation fails without disabling the second factor.
Derive the key directly from APP_SECRET with a fixed domain prefix.
Use a random APP_SECRET with at least 32 bytes and keep it consistent across all nodes.
Store the nonce followed by the ciphertext in the user_totp row.
Keep the matching `APP_SECRET` separately for each database backup.
Shopware needs it to decrypt the stored TOTP secrets and check codes from the existing authenticators after a restore.
Protect both backups because anyone with the database and its matching `APP_SECRET` can recover every TOTP secret.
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

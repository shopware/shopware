---
title: Authenticator apps for local Administration logins
date: 2026-12-17
area: framework
tags: [authentication, mfa, administration]
---

## Context

A data breach in an unrelated application can expose a local Administration user's password if they reuse it across both systems.
Even if the password is strong, an attacker who obtains it can sign in to Shopware with all of the user's permissions.

An attacker can also brute-force a weak password through repeated login attempts.
Rate limits slow down guessing, but a leaked password can work on the first attempt.

## Decision

Local Administration users can enable multi-factor authentication (MFA) by pairing an authenticator app with their account.
Once enrolled, they must enter a time-based one-time password (TOTP) from the app on every local password login.
The app generates codes offline, so users can sign in without relying on a separate delivery service.

### Login and sensitive actions

Shopware checks the second factor in the OAuth password grant after verifying the password and before issuing tokens.
This also protects accounts when a client calls the token endpoint directly.
The Administration keeps the credentials only while the challenge is pending and repeats the grant with the code and the original scope.
Sensitive actions follow the same flow with the `user-verified` scope.

![Local second factor challenge](assets/administration-mfa-login.png)

Shopware uses OTPHP's implementation of [RFC 6238](https://www.rfc-editor.org/rfc/rfc6238) with six-digit codes and 30-second time steps.
To allow for clock differences, Shopware accepts the current step and one step on either side.
Shopware locks the user row until token issuance and records the last accepted step so concurrent requests cannot reuse a code.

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

![Enrollment status in the user list](assets/administration-mfa-users.png)

## Consequences

### Recovery after losing an authenticator

Once a user enables MFA, losing access to the authenticator can lock them out even if they still know their password.
Allowing the password alone to reset the authenticator would let an attacker with a leaked password bypass MFA.

Another administrator selects **Reset authenticator** for the affected user in **Users & permissions**.
The Administration calls `userVerificationService.verify()` for each reset and sends the resulting access token with the `user-verified` scope.
Local administrators confirm their own password and, if enrolled, their authenticator code.
SSO administrators reauthenticate with their identity provider.

The scope records that verification took place, but it has no expiry separate from the access token, which lasts ten minutes by default.
Because a reset lets someone pair a new device, the API also checks that the administrator authenticated at most five minutes before the reset.
It uses the token issue time for local logins and the provider's `auth_time` for SSO.
Shopware already uses five minutes when deciding whether to grant the scope during SSO login.
Checking the age again when handling a reset limits how long an existing verified token can authorize that action.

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

### Session revocation and logging

When a user enrolls, replaces or resets an authenticator, Shopware deletes existing refresh tokens and authorization codes and advances the bearer token revocation timestamp.
Shopware logs enrollment and reset events using identifiers only.

### Backups and key rotation

The authenticator app and Shopware share a TOTP secret for each pairing.
Shopware needs that secret to check the codes from the app.
It encrypts its copy in the database with a key derived from `SHOPWARE_ENCRYPTION_KEY`, falling back to `APP_SECRET` when no dedicated key is configured.
Back up the key separately and keep the matching key for each database backup.
Without that key, Shopware cannot verify codes from the restored pairings.

[Rotating the encryption key](2026-12-17-encrypted-secret-store.md#rotating-the-encryption-key) decrypts each stored TOTP secret with the old key and encrypts the same value with the new key.
The app keeps generating valid codes without scanning a new QR code.
When replacing a dedicated key, pass its old value as `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` only to `bin/console system:secret-store:rotate`.
On the first switch from an unchanged `APP_SECRET`, the command uses that fallback automatically.

If the TOTP secret itself was exposed, replace the authenticator to generate a new secret and QR code.
Changing the encryption key alone leaves any copies of the old TOTP secret usable.

### Single sign-on and other login methods

The TOTP check applies only to the local password grant.
Integrations and API access keys keep their existing authentication flows.

Single sign-on (SSO) providers decide how to authenticate their users.
To count an SSO login toward a future MFA requirement, Shopware must validate the provider's proof of which factors it verified and when.

## Upgrading from 6.6

Upgrade directly to a release containing this grant.
Earlier 6.7 releases do not enforce the second factor.
Keep Administration and Admin API traffic paused and stop workers throughout the upgrade, including any intermediate maintenance step.
Preserve the database, user IDs and keys.
Once a secret has moved to the new store, returning to 6.6 requires restoring the matching backup.

The 6.6 backport encrypts each credential with a key derived from `APP_SECRET` and binds it to the user and purpose.
After the target database migrations, run the rotation command once per shared database to import all active and pending credentials, including those of dormant users.
The command runs the import even when the secret store is empty or the encryption key is unchanged.

If `APP_SECRET` is unchanged, run the command without a previous key.

```sh
bin/console system:secret-store:rotate
```

If `APP_SECRET` changed, supply the original raw 6.6 value from your secret manager only for this invocation.

```sh
SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_APP_SECRET" bin/console system:secret-store:rotate
```

If you also need to replace a different dedicated key, keep `APP_SECRET` unchanged for the import and supply the old dedicated key in `SHOPWARE_PREVIOUS_ENCRYPTION_KEY`.
Change `APP_SECRET` after import succeeds with the new dedicated key.

The importer locks up to 100 users per transaction.
It writes each credential with the current store key and clears the corresponding legacy column in the same transaction.
Enrollment state, replay counters and ticket expiry stay unchanged.
The rate limiter stores failed attempts in its cache, so the import does not transfer them between environments.
Login can still import an individual credential using the current `APP_SECRET` under the same lock.
Only the rotation command receives the previous key.
An unreadable or conflicting credential stops the command and rolls back its batch.
Resolve the reported user's key or data issue and retry with the required keys.
Completed batches remain committed.

After success, rerun the command without previous keys and verify that both counts are zero.
Resume traffic without the old application secret and retain the original keys separately for backups.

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

Single sign-on (SSO) is outside the scope of this decision.
Future SSO work should examine how to align MFA for local and SSO logins.

## Upgrading from 6.6

This procedure applies to shops that enabled local TOTP on 6.6.
Users keep their existing authenticator apps and do not need to scan a new QR code.
Shopware 6.6 encrypts each TOTP secret with a key derived from `APP_SECRET` and stores it in `user_totp`.
The 6.7 import moves the same secrets into the encrypted secret store, including pending pairings and accounts that have not signed in recently.

**Choose a 6.7 release that supports local TOTP and the import command.**
Earlier 6.7 releases accept passwords alone, even for accounts that had MFA enabled on 6.6.
Upgrade directly to a supported release whenever possible.

### Before the upgrade

1. Pause Administration and Admin API traffic and stop workers.
   Keep them stopped through any intermediate release until verification is complete.
2. Back up the 6.6 database and save its matching `APP_SECRET` separately.
   Rolling back after the import requires restoring both.
3. Install the target release and run its database migrations, preserving `user_totp` and the original user IDs.

### Import the authenticators

Run the command once per shared database on the new 6.7 installation.
It imports all accounts in one run, so users do not have to sign in to migrate their authenticators.

**If you kept the original `APP_SECRET`**, run the following command even if you have configured a dedicated `SHOPWARE_ENCRYPTION_KEY` for the first time.

```sh
bin/console system:secret-store:rotate
```

**If you changed `APP_SECRET`**, load its original 6.6 value into `OLD_APP_SECRET` from your secret manager and pass it only to this command.

```sh
SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_APP_SECRET" bin/console system:secret-store:rotate
```

If you also need to replace an existing dedicated encryption key, make the changes in two stages.
Keep the 6.6 `APP_SECRET` during import and pass the previous dedicated key as `SHOPWARE_PREVIOUS_ENCRYPTION_KEY`.
Change `APP_SECRET` only after verifying the import with the new dedicated key.

### Verify before reopening access

1. Run `bin/console system:secret-store:rotate` again without `SHOPWARE_PREVIOUS_ENCRYPTION_KEY`.
   The command should report `Re-encrypted 0 secrets.` and `Imported 0 legacy secrets.`
2. Check that an enrolled user still needs a code after entering their password and can sign in with their existing app.
3. Restart workers and resume traffic.
   Keep the old keys in your secret manager, separate from the database backups they protect.

If the command fails, keep traffic paused, correct the reported key or data problem and repeat the import.
Shopware rolls back the failed batch and keeps completed batches, so it can resume safely.

### What the importer preserves

The importer locks up to 100 users per transaction and clears each legacy value in the same transaction that stores its encrypted replacement.
Enrollment status, the last accepted time step and ticket expiry stay unchanged.
Failed attempts live in the rate limiter cache and do not move with the database.
Login can also migrate an individual credential if the original `APP_SECRET` is still configured.
Only the rotation command can use a previous key.

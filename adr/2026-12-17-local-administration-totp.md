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
In addition to the OAuth rate limits, five failed codes trigger a five-minute cooldown for the account.

### Enrollment and replacement

Users start enrollment in their profile.
Shopware generates the QR code locally and shows the setup key only during enrollment.
It stores the pending secret separately and gives the user ten minutes to confirm it with a code from the app.
A random setup ticket ties the confirmation to the user, and Shopware stores only its digest.
Replacing an existing authenticator also requires a code from the current app.

![Enrollment status in the user list](assets/administration-mfa-users.png)

## Consequences

### Recovery after losing an authenticator

Once a user enables MFA, losing access to the authenticator can lock them out even if they still know their password.
Allowing the password alone to reset the authenticator would let an attacker with a leaked password bypass MFA.

Another administrator can reset the authenticator if they have reauthenticated in the last five minutes.
If no other administrator is available, an operator can run `bin/console user:reset-mfa USERNAME`.
Both paths issue a single-use ticket valid for 15 minutes.
The administrator or operator must verify the user's identity independently and deliver the ticket through a private channel.
At the next login, the user must enter their password and the ticket, then confirm a code from the new authenticator before Shopware issues tokens.
If the ticket expires or the user abandons setup, they need a new ticket.
This flow provides assisted recovery without issuing recovery codes.

### Sessions and secret storage

When a user enrolls, replaces or resets an authenticator, Shopware deletes existing refresh tokens and authorization codes and advances the bearer token revocation timestamp.
Shopware logs enrollment and reset events using identifiers only.

Keep both the database and encryption keys available.
[Secret store rotation](2026-12-17-encrypted-secret-store.md#rotating-the-encryption-key) re-encrypts the same seed and preserves the phone pairing.
Supply `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` only to the rotation command when replacing a dedicated key.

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
Enrollment state, replay counters, throttling and ticket expiry stay unchanged.
Login can still import an individual credential using the current `APP_SECRET` under the same lock.
Only the rotation command receives the previous key.
An unreadable or conflicting credential stops the command and rolls back its batch.
Resolve the reported user's key or data issue and retry with the required keys.
Completed batches remain committed.

After success, rerun the command without previous keys and verify that both counts are zero.
Resume traffic without the old application secret and retain the original keys separately for backups.

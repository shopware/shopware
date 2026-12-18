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
Enrollment state, replay counters and ticket expiry stay unchanged.
The rate limiter stores failed attempts in its cache, so the import does not transfer them between environments.
Login can still import an individual credential using the current `APP_SECRET` under the same lock.
Only the rotation command receives the previous key.
An unreadable or conflicting credential stops the command and rolls back its batch.
Resolve the reported user's key or data issue and retry with the required keys.
Completed batches remain committed.

After success, rerun the command without previous keys and verify that both counts are zero.
Resume traffic without the old application secret and retain the original keys separately for backups.

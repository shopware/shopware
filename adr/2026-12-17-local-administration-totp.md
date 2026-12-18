---
title: Authenticator apps for local Administration logins
date: 2026-12-17
area: framework
tags: [authentication, mfa, administration]
---

## Context

A local Administration password can be reused by anyone who learns it.
Administrators also need a safe way to recover when a phone is lost.
An existing SSO provider can have its own authentication methods and proof format.

## Decision

Enforce the second factor inside the local OAuth password grant after password verification and before issuing tokens.
The Administration keeps credentials only for the pending request sequence and repeats the password grant with the same scope.
Sensitive actions use the same flow with the user-verified scope.
SSO, integrations and API access keys have independent authentication lifecycles.
A future SSO adapter must verify the provider's proof and timestamp before contributing to MFA policy.

OTPHP implements [RFC 6238](https://www.rfc-editor.org/rfc/rfc6238).
Use six digits and a 30-second step, accepting at most one step either side.
Lock the user through issuance and consume each accepted step once.
Apply the OAuth throttles and an account-level cooldown after five failed codes.
Keep the pending secret separate for ten minutes and require the current factor before replacement.
Generate the QR locally and show the setup key only while enrolling.
Bind a random setup ticket to the user and retain only its digest.
Clear the old refresh tokens and authorization codes and advance the existing bearer revocation timestamp when a factor changes.

Another administrator must reauthenticate within five minutes to reset the factor.
An operator can use `bin/console user:reset-mfa USERNAME`.
Verify the user's identity independently before handing over the 15-minute one-time ticket via a private channel.
The next password login requires this ticket and successful enrollment.
An expired or interrupted reset needs a fresh ticket.
Log enrollment and resets with identifiers only.
Recovery codes are outside this decision.

![Local second factor challenge](assets/administration-mfa-login.png)

![Enrollment status in the user list](assets/administration-mfa-users.png)

## Consequences

Keep both the database and encryption keys available.
[Secret store rotation](2026-12-17-encrypted-secret-store.md#rotating-the-encryption-key) re-encrypts the same seed and preserves the phone pairing.
Supply `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` only to the rotation command when replacing a dedicated key.

The 6.6 backport writes authenticated ciphertext bound to the user and purpose under a key derived directly from APP_SECRET.
Its table and migration timestamp match this version.
When reading a legacy value, decrypt with the current or previous application secret, write it to the encrypted store and clear the legacy value under the same lock.
The rotation command processes only values already in the secret store.
If `APP_SECRET` is unchanged, the importer needs no additional configuration.
If it changed, keep the 6.6 value available to the application as `SHOPWARE_PREVIOUS_APP_SECRET` until all legacy values have migrated or been reset.
A missing key or corrupt ciphertext must fail closed.

Upgrade directly to a release containing this grant.
Earlier 6.7 releases do not enforce the second factor.
If an intermediate release is needed for maintenance, block access to the Administration and Admin API throughout and preserve the user_totp table, database and keys.
Once a secret has moved to the new store, returning to 6.6 requires restoring the matching backup.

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

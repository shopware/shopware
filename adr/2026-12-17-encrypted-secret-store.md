---
title: Encrypted storage for recoverable secrets
date: 2026-12-17
area: framework
tags: [security, encryption]
---

## Context

Some credentials must be retrieved by the server, unlike passwords which we can hash.
Database dumps and read access to application tables must not reveal those credentials.
Operators need to replace an encryption key without replacing every credential.

## Decision

An internal DBAL service owns one value per purpose and owner.
Callers choose a stable purpose and opaque owner identifier and own the deletion lifecycle.
Each identifier accepts 1 to 128 ASCII letters, digits, dots, underscores, colons or hyphens.
Both columns use `VARBINARY` to preserve case and compare identifiers byte for byte, independently of the database collation.
No DAL definition, generic HTTP endpoint or extension access is provided.
A future extension interface needs caller-bound namespaces, permissions and uninstall semantics before exposure.

The web installer and `system:setup` generate a dedicated key from 32 random bytes for new configurations.
Both use `InstallationSecrets::buildEnvEntries()` to preserve existing key assignments and environment references when rewriting a configuration file.
Adding a new key during a repeated setup would make existing fallback values unreadable until rotation.
Configuration selects `SHOPWARE_ENCRYPTION_KEY` when present and falls back to `APP_SECRET` when absent.
The store uses the selected value verbatim, including strings that look like base64.
The installer uses base64 only to represent random bytes in the environment file.
Use at least 32 bytes of unpredictable key material and configure every node identically.
HKDF-SHA256 separates the key identifier and each purpose's encryption key.
XChaCha20-Poly1305 authenticates the version, key identifier, length-delimited purpose and owner with a fresh random nonce for every write.
Shopware requires PHP's sodium extension.
The store checks for the XChaCha20-Poly1305 functions because their availability also depends on the libsodium build.
Reject missing keys, unknown versions and authentication failures.

Reads use a plain `SELECT` and follow the caller's transaction isolation.
Under repeatable read, a caller can see the value from an earlier snapshot after another transaction replaces it.

## Rotating the encryption key

Back up keys separately from the database, including keys needed to restore older backups.
Pause requests and workers that use the store and configure the new key on every node.
Only the rotation command can use previous keys to read from the secret store.
Regular reads and writes use the active key exclusively.

### First switch from APP_SECRET

Leave `APP_SECRET` unchanged and run the command once for the shared database.
When `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` is unset, the command automatically uses `APP_SECRET` to decrypt values stored with the fallback.

```sh
bin/console system:secret-store:rotate
```

### Replacing a dedicated key or changing APP_SECRET

Supply the previous value **only for the rotation command**.
Keep `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` out of `.env` files and the persistent application environment.
Set `OLD_KEY` to the exact previous value of `SHOPWARE_ENCRYPTION_KEY`, or to the old `APP_SECRET` if it protected the data.

```sh
SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_KEY" bin/console system:secret-store:rotate
```

An explicit previous key takes precedence over the automatic fallback.
Empty or short keys fail validation.

### Verifying the rotation

Each batch locks and replaces rows transactionally so the command can resume after failure.
If rotation fails, correct the key configuration and repeat the same command before resuming traffic.
After a successful run, rerun `bin/console system:secret-store:rotate` without previous keys and confirm it reports zero changes.
Restart workers and resume requests with the new key.

## Consequences

The command neither changes APP_SECRET nor rotates credentials in third-party systems.
Losing all usable copies of a key requires resetting the affected credentials.
This protects against disclosure of database contents.
A compromised application process can still decrypt data and a database writer can delete or replay rows.

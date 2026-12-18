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
No DAL definition, generic HTTP endpoint or extension access is provided.
A future extension interface needs caller-bound namespaces, permissions and uninstall semantics before exposure.

The web installer and system:setup generate a dedicated random 32-byte key for new configurations.
Installations without this key derive keys from APP_SECRET until operators provision a dedicated key.
Use at least 32 bytes of unpredictable key material and configure every node identically.
HKDF-SHA256 separates the key identifier and each purpose's encryption key.
XChaCha20-Poly1305 authenticates the version, key identifier, length-delimited purpose and owner with a fresh random nonce for every write.
Reject missing keys, unknown versions and authentication failures.

## Rotating the encryption key

Back up keys separately from the database, including keys needed to restore older backups.
Pause requests and workers that use the store and configure the new base64-encoded `SHOPWARE_ENCRYPTION_KEY` on every node.
Only the rotation command can use previous keys to read from the secret store.
Regular reads and writes use the active key exclusively.

### First switch from APP_SECRET

Leave `APP_SECRET` unchanged and run the command once for the shared database.
When `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` is unset, the command automatically uses `APP_SECRET` to decrypt values stored with the fallback.

```sh
bin/console system:secret-store:rotate
```

If `APP_SECRET` has already changed, supply its former raw value as `SHOPWARE_PREVIOUS_APP_SECRET` for the command.

### Replacing a dedicated key

Supply the previous base64-encoded key **only for the rotation command**.
Keep `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` out of `.env` files and the persistent application environment.
In this example, `OLD_KEY` holds the previous value of `SHOPWARE_ENCRYPTION_KEY` from your secret manager.

```sh
SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_KEY" bin/console system:secret-store:rotate
```

Setting `SHOPWARE_PREVIOUS_ENCRYPTION_KEY` disables the automatic fallback to `APP_SECRET`.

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

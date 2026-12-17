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

## Consequences

Back up keys separately from the database, including keys needed to restore older backups.
For rotation, stop writers, configure the new base64 SHOPWARE_ENCRYPTION_KEY on every node and supply the former key as SHOPWARE_PREVIOUS_ENCRYPTION_KEY.
For the first switch from the fallback supply the former raw APP_SECRET as SHOPWARE_PREVIOUS_APP_SECRET instead.
Restart workers, run `bin/console system:secret-store:rotate` and rerun to confirm zero remaining changes before removing previous keys and restarting writers.
Each batch locks and replaces rows transactionally so the command can resume after failure.
The command neither changes APP_SECRET nor rotates credentials in third-party systems.
Losing all usable copies of a key requires resetting the affected credentials.
This protects against disclosure of database contents.
A compromised application process can still decrypt data and a database writer can delete or replay rows.

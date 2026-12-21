---
title: Delegated user management authorization boundary
date: 2026-12-03
area: core
tags: [security, authorization, administration, users]
---

## Context

User managers need to maintain other accounts without holding administrator privileges.
Blocking every update to another user prevents ordinary profile maintenance, as reported in [#23327](https://github.com/shopware/shopware/issues/23327).
Allowing every field to be edited would let managers obtain another account's credentials or prevent an existing administrator from signing in.

## Decision

Non-administrator user managers may edit other users' ordinary profile fields, including administrator profiles, subject to the applicable ACL privileges.
The boundary protects against signing in as another account and blocking existing administrators from accessing their accounts.

| Operation on an existing account | Non-administrator user manager |
| --- | --- |
| Edit ordinary profile fields, such as names, language, timezone and avatar | Allowed with the applicable privileges |
| Change a non-administrator's username or active state | Allowed with `user:update` |
| Change an administrator's username or active state | Forbidden |
| Change another user's password or email | Forbidden |
| Create, change or delete another user's personal access keys | Forbidden |
| Grant or remove administrator status | Forbidden |
| Delete another user | Forbidden under the existing ownership restriction |

Ownership restrictions on credentials concern existing accounts.
Creating a new non-administrator account may supply its initial username, password and email when the caller has the required creation privileges.

ACL and MCP allowlist configuration are permission-management operations.
They retain their explicit privilege checks rather than inheriting the credential-ownership restriction.
MCP allowlists are writable through their dedicated endpoints; administrator users remain unrestricted by their stored allowlist.
Server-managed authentication state, including `lastUpdatedPasswordAt`, is write-protected against API clients.

## Consequences

The backend enforces the boundary during DAL write validation, including nested user writes and requests that use system scope with an Admin API source.
Administrator status is checked against the existing database row.
Administration controls reflect the backend restrictions.
Administrators can maintain other administrator accounts.

New user fields must be evaluated against the same takeover and administrator-access boundary before they are exposed for delegated editing.
Changing that boundary requires revisiting this decision and its regression coverage.

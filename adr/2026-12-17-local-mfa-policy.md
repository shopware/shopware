---
title: Require MFA for local Administration users by role
date: 2026-12-17
area: framework
tags: [authentication, mfa, policy]
---

## Context

An administrator may want to require a second factor for everyone or limit the requirement to privileged users.
A person may have multiple roles, use several browsers and already have a password session when a rule is enabled.

## Decision

In Users & permissions, MFA starts as optional for everyone.
Administrators can require it for **All users** or **Selected groups**.
**All users** covers administrators and users without a role.
For **Selected groups**, check **All administrators**, select one or more roles in a searchable list, or do both.
Membership in any selected role is enough.

Switching between options keeps the group selection until you save.
Saving **All users** replaces the group selection.
To remove the requirement, explicitly choose **No one (MFA is optional)**.
An empty group selection cannot be saved.

Saving a rule uses the same `user-verified` check as resetting another user's authenticator.
If any enabled rule matches, the user must enroll an authenticator before they can sign in with a local password.
Every local password login by an enrolled user requires a new TOTP code, including a login from the same browser after logout.
Disabling a rule leaves existing authenticators active.

A token refresh continues the current session.
Shopware records the original login method on the refresh token and preserves it when rotating tokens.
Once a rule applies, a password-only session or a legacy session with an unknown login method must sign in again at the next refresh.
An already issued access token keeps its existing lifetime.
SSO sessions and machine credentials follow their own authentication policies.

## Rollout

Ask users to enroll in their profile before activating a rule.
Reject a change that would lock the acting administrator out.
A newly covered user without a factor receives an enrollment challenge before token issuance.
Verify the person separately and use Reset authenticator or the CLI to issue a ticket.
This also invalidates setup attempts started before enforcement.
The user enters their password, the ticket and the first code from the new authenticator.

![Local MFA requirements for administrators and selected roles](assets/administration-mfa-policy.png)

## Consequences

Run the migrations before allowing traffic to the new code.
Keep operators with CLI access available for recovery.

## Deferred verification intervals

We can add a configurable interval between TOTP prompts later if needed.
Reusing a successful verification across logins requires device management first.
A timestamp on the user alone would let a person with the password benefit from a recent verification on another device.

A future implementation must bind the verification to a specific user and browser and expire it from the original verification time.
Users and administrators need to be able to review and revoke individual devices.
Credential changes and authenticator resets must invalidate remembered verification.
Each new browser must complete its own verification.

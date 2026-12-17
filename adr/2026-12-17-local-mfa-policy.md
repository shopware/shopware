---
title: Require fresh MFA for local Administration users by role
date: 2026-12-17
area: framework
tags: [authentication, mfa, policy]
---

## Context

An administrator can require a second factor for everyone, administrators or specific roles.
A person may have multiple roles, use several browsers and already have a password session when a rule is enabled.

## Decision

Store one rule per enabled scope with a maximum age in whole minutes.
Resolve the shortest applicable age at login and refresh.
Zero requires a new code for every password login.
A refresh continues the authenticated session and preserves its original proof time.
Without a matching rule, a voluntarily enrolled user still verifies at each password login.

Positive intervals allow the same HTTPS browser to reuse an opaque Secure, HttpOnly, SameSite Strict cookie after the password check.
Store only its digest alongside the user, verification time and expiry.
A new browser, sensitive reauthentication or authenticator replacement requires a fresh proof.
A rule edit clears browser proofs and a factor change revokes all proofs for that user.
Apply the current maximum age on refresh without advancing the clock.
An already issued access token keeps its existing lifetime when rules change.
Local password rules do not make assertions about SSO or machine credentials.
A future provider must supply authenticated evidence of the actual factor and its verification time.

## Rollout

Ask users to enroll in their profile before activating a rule.
Reject a change that would lock the acting administrator out.
A newly covered user without a factor receives an enrollment challenge before token issuance.
Verify the person separately and use Reset authenticator or the CLI to issue a ticket.
This also invalidates setup attempts started before enforcement.
The user enters their password, the ticket and the first code from the new authenticator.

![Local MFA requirements with two role intervals](assets/administration-mfa-policy.png)

## Consequences

The database holds policies and short-lived proof records outside the DAL.
Run the migrations before allowing traffic to the new code.
Keep operators with CLI access available for recovery.
A stolen browser cookie together with the password can satisfy a timed requirement until expiry.
Use zero for roles that must always provide a fresh code.
Use HTTPS and configure trusted proxies correctly for remembered verification.

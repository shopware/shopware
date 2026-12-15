---
title: Secure admin user recovery
---
# API
* Added `POST /api/_action/user/user-recovery/token/check`, which takes the recovery token in the JSON body under `token` instead of in a query string.
* Changed `PATCH /api/_action/user/user-recovery/password` to accept the token under `token`. The `hash` field keeps working.
* Changed `GET /api/_action/user/user-recovery/hash` to be rate limited per client network. The route keeps working and is removed in 6.8.
* Changed token check responses to be sent with `Cache-Control: private, no-store`, and a rejected reset to no longer echo the submitted password back in the error response.
* Added the rate limit `shopware.api.rate_limiter.user_recovery_token`, which limits checking and redeeming a token per client network. Setups behind a proxy or a headless frontend must configure trusted proxies to keep the real client IP.
* Changed the `user_recovery` entity to permit DAL reads and writes in user and system scope only. Generic Admin API and Sync API operations on it return HTTP 403.
___
# Core
* Added `Core\Migration\V6_6\Migration1795503003AddUserRecoveryTokenVerifier`, which adds the `user_recovery.token_verifier` column, gives the unused `hash` column an empty string default and clears recovery records holding a plaintext token.
* Added `Core\Migration\V6_6\Migration1795775961UpdateUserRecoveryMailLinkValidity`, which rewrites the shipped `user.recovery.request` mail template in English and German to announce 30 minutes. Templates edited in the Administration are left untouched.
* Added `Shopware\Core\System\User\Recovery\UserRecoveryStorage`, which owns the `user_recovery` table through SQL and stores only a SHA-256 verifier of the recovery token.
* Added `Shopware\Core\System\User\Recovery\UserRecoveryStruct` and `UserRecoveryRecipientStruct`, which `UserRecoveryRequestEvent::getRecoveryData()` returns.
* Added `UserRecoveryService::checkToken()` and `UserRecoveryService::getRecoveryByToken()` as replacements for `checkHash()` and `getUserByHash()`, which keep working.
* Added `Shopware\Core\Framework\Util\Hasher::hashSecretBinary()`, which returns the raw SHA-256 digest of an application generated secret.
* Added `Shopware\Core\Framework\Log\Monolog\SensitiveRequestProcessor`, which redacts the query string of request logs for routes marked as sensitive.
* Changed `UserRecoveryEntity::getHash()` to return an opaque random value unrelated to the reset token, because the token is no longer stored. Recovery links issued before the update stop working and have to be requested again.
* Changed an outstanding recovery link to be invalidated when the account's password or email address changes, or when the account is deactivated.
* Changed a reset link to be valid for 30 minutes instead of two hours.
___
# Administration
* Added `userRecoveryService.checkToken()`, which posts the token in the request body, as the replacement for `checkHash()`, which keeps working.
* Changed `userRecoveryService.updateUserPassword()` to send the recovery token under `token`.
* Changed `sw-login-recovery-recovery` to keep the recovery token out of the error store key.

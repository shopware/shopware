---
title: Apply authentication and form rate limits consistently
---
# Core
* Changed customer login and password recovery to group equivalent identifiers and respect sales channel binding.
* Changed customer login to validate both `email` and the legacy `username` field using the registration email format rules.
  Check imported addresses for invalid formats, especially non-ASCII characters before the `@` sign.
* Changed OAuth rate limiting to count password attempts separately from other grants.
* Changed authentication and form rate limits to group IPv6 clients by /64 network.
  Forward the client IP and configure trusted proxies when using a reverse proxy or headless frontend.
  Otherwise, all customers behind that server share its network limits.
* Added `shopware.api.rate_limiter.customer_password` for current-password checks with the same default backoff as login.
* Added `customer_recovery_token` and changed `user_recovery_token` from `time_backoff` to `sliding_window` under `shopware.api.rate_limiter`.
  Each allows 60 requests per client network in 10 minutes.
  Checking and redeeming tokens both count, including successful requests.
  A successful reset leaves the network limit in effect.
  Review custom settings and adjust limits for shops with many users on one network.
___
# API
* Changed customer password recovery to require the exact, case-sensitive token from the email.
* Added HTTP 429 responses to the Store API documentation for recovery email requests, token checks and redemptions, and email and password changes.

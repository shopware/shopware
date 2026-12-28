---
title: Allow subscribers to reopen newsletter confirmation links
issue: #15608
---
# API
* Changed `POST /store-api/newsletter/confirm` to answer a repeated request with the same `hash` and `em` with HTTP 204 instead of HTTP 400 while the subscription remains confirmed. The original confirmation time stays, and `NewsletterConfirmEvent` is not dispatched again.
___
# Storefront
* Changed the newsletter confirmation page to show the success message instead of an HTTP 500 error page when a subscriber opens the confirmation link again.

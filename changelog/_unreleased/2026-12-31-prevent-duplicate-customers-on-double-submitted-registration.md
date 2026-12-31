---
title: Prevent duplicate customers when the registration form is submitted twice
issue: 24478
---
# Core
* Added the cache pool `cache.double_submit`
___
# Storefront
* Added `Shopware\Storefront\Framework\Guard\DoubleSubmitGuard`, which skips a repeated submission with the same context token for 10 seconds after a successful one
* Changed `Shopware\Storefront\Controller\RegisterController::register` to register through the guard, so a double submit creates one customer and sends one double opt-in email. With several app servers, this needs a shared cache and a shared lock store (`LOCK_DSN`)

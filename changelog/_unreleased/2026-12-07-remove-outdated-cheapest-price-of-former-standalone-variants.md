---
title: Remove outdated cheapest price of former standalone variants
---
# Core
* Changed `Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceUpdater::update()` to clear the own cheapest price of the variants of every updated parent. A product that was indexed as a standalone product and got a parent afterwards kept its own cheapest price, so `calculatedCheapestPrice` showed an outdated list price or discount.

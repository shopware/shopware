---
title: Make the Store API schema valid OpenAPI 3.0
---
# Core
* Changed the Store API schema files `paths/garan-label.json` and `paths/legal-guarantee-notice.json` to describe nullable strings with `"nullable": true` instead of the OpenAPI 3.1 type list `["string", "null"]`.
* Changed the Store API schema files `components/schemas/CalculatedPrice.json`, `CartPriceReference.json`, `LineItem.json` and `Product.json` to describe the nullable `listPrice` and `referencePrice` as `allOf` with `"nullable": true` instead of `oneOf` with a `"type": "null"` branch.
* Changed `EqualsFilter.value` in `components/schemas/Criteria.json` to `"nullable": true` instead of a `"type": "null"` branch.
* Changed `company` and `vatIds` of private accounts in `paths/account.json` (register and change profile) from `"type": "null"` to a nullable type that only allows `null`.
* Added the missing `items` to `payload.features` in `components/schemas/OrderLineItem.json`.
* The generated `/store-api/_info/openapi3.json` declares OpenAPI 3.0.0 and now passes OpenAPI 3.0 validation, so client generators no longer fail on it.

---
title: Bump the OpenAPI schema version to 3.1
---
# API
* Changed `OpenApi3Generator` and `StoreApiGenerator` to generate the Admin API and Store API schemas as OpenAPI `3.1.0` instead of `3.0.0`, as on 6.7.
* Changed the schema files in `src/Core/Framework/Api/ApiDefinition/Generator/Schema` to OpenAPI 3.1, as on 6.7: a nullable value is a `oneOf` with a `{"type": "null"}` branch, for example `"oneOf": [{"$ref": "#/components/schemas/CartListPrice"}, {"type": "null"}]`, and some scalars use a type list instead, for example `"type": ["string", "null"]`.
* Changed the `variantId` of `CalculatedPrice`, `CartPriceReference` and `Product.calculatedCheapestPrice` to describe the id format with `pattern` instead of `format`.
* Changed the deprecated Swagger UI view `/api/_info/swagger.html` to Swagger UI 5.17.14, because Swagger UI 4 cannot render OpenAPI 3.1.
* Changed `OpenApiFileLoader` to translate the OpenAPI 3.0 keyword `"nullable": true` in extension schema files to a `null` type while merging them.
* Added the missing `items` to `payload.features` in `components/schemas/OrderLineItem.json`, with the required `label`, `value` and `type` and the possible values of `type`.
___
# Upgrade Information
## OpenAPI 3.1 for the Admin API and Store API schemas
The generated Admin API and Store API schemas declare OpenAPI `3.1.0` now.
Schema files of extensions in `Resources/Schema/AdminApi` and `Resources/Schema/StoreApi` are merged into this document.
OpenAPI 3.1 ignores the 3.0 keyword `"nullable": true`, so the merge translates it: a `type` becomes a type list and gets `null` in its `enum`, a `$ref` or `allOf` moves into a `oneOf` with a `{"type": "null"}` branch, and an existing `oneOf` or `anyOf` gets that branch added.
Write new schema files with a `null` type directly: describe a nullable scalar with a type list, for example `"type": ["string", "null"]`, and a nullable reference or object with a `oneOf` that has a `{"type": "null"}` branch, for example `"oneOf": [{"$ref": "#/components/schemas/CartListPrice"}, {"type": "null"}]`.

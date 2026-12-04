---
title: Bump the OpenAPI schema version to 3.1
---
# API
* Changed `OpenApi3Generator` and `StoreApiGenerator` to generate the Admin API and Store API schemas as OpenAPI `3.1.0` instead of `3.0.0`, as on 6.7.
* Changed the schema files in `src/Core/Framework/Api/ApiDefinition/Generator/Schema` to OpenAPI 3.1, describing nullable values with type lists such as `["string", "null"]` instead of `nullable`.
* Changed the deprecated Swagger UI view `/api/_info/swagger.html` to Swagger UI 5.17.14, because Swagger UI 4 cannot render OpenAPI 3.1.
* Added the missing `items` to `payload.features` in `components/schemas/OrderLineItem.json`.
___
# Upgrade Information
## OpenAPI 3.1 for the Admin API and Store API schemas
The generated Admin API and Store API schemas declare OpenAPI `3.1.0` now.
Schema files of extensions in `Resources/Schema/AdminApi` and `Resources/Schema/StoreApi` are merged into this document, so they should describe nullable values with type lists, for example `"type": ["string", "null"]`, instead of `"nullable": true`.

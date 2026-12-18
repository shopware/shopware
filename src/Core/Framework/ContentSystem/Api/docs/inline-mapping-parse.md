
# Inline mapping parser

The parser action requires `content_layout:read` and returns token spans from `InlineMappingTokenParser`.
Offsets are UTF-8 byte offsets within the submitted text.
The client supplies a non-negative `revision` and must discard results that no longer match its editor's revision.
Token recognition stays on the server.

## Request and response

`POST /api/_action/content-system/inline-mapping/parse` accepts one `text` and a non-negative `revision`.
Unknown attributes are rejected.

```json
{
    "text": "Hello {{ map:item@product.name }}",
    "revision": 1
}
```

The response contains the echoed `revision` and a `tokens` list.
Each token carries its `scope`: `root` for `{{map:path}}`, `item` for `{{map:item@path}}`, which resolves against the current item of the enclosing repeated slot.
`path` never carries the `item@` marker, and `canonicalToken` is the canonical spelling in the token's scope.
The editor renders a chip per token from these fields and does not parse the text itself.

```json
{
    "revision": 1,
    "tokens": [
        {
            "path": "product.name",
            "scope": "item",
            "match": "{{ map:item@product.name }}",
            "canonicalToken": "{{map:item@product.name}}",
            "offset": 6,
            "insideMarkup": false,
            "malformed": false
        }
    ]
}
```

See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-inline-mapping-parse.json) for each token's fields.

## Errors

| Condition | Response |
| --- | --- |
| Missing privilege | HTTP 403 |
| Invalid request shape or revision | HTTP 400 |
| Text containing mapping syntax exceeds 256 KiB | HTTP 400, `CONTENT_SYSTEM__INLINE_MAPPING_INPUT_TOO_LARGE` |
| Parser engine fault | HTTP 500, `CONTENT_SYSTEM__INLINE_MAPPING_PARSING_FAILED`; no successful partial token result |

## Administration request scheduling

The Administration service queues individual parse requests in order of arrival, with at most three requests in flight.
Each completed or failed request releases its slot for the next field.
Results and errors belong to that field's promise, so a failed parse does not reject other fields.
Identical texts and revisions remain separate requests and are parsed independently.
The service has no result cache.
The structure tree keeps the results for its element labels per text, for a bounded number of texts, and shares one request between equal texts.
A failed parse is not kept.
Until the answer for a text arrives, and when the request fails, the tree label names the mappings provisionally.
It searches the text for exact token strings the server supplied before:
the `canonicalToken` of the mapping candidates,
and the valid and malformed tokens of the last answer for the same element and language.
A malformed token of the last answer stays removed.
A token the last answer found only inside markup is not remembered, so only the mapping candidates name it.
Any other token stays as authored until the answer arrives, and the answer always replaces the provisional result.
Editor revision checks continue to discard stale responses.

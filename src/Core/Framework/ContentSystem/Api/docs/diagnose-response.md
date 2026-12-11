# Resolve-and-Diagnose Response

`DiagnoseResponse` is a sibling `\JsonSerializable` value object that normalizes through `LayoutDiagnosticsResultNormalizer`. Same output-only discipline as [`MutationResponse`](mutation-response.md): serialized to the response and discarded, never cached or denormalized.

`200 OK` with `{ resolutions, diagnostics }`.

```json
{
  "resolutions": {
    "<elementId>": [
      {
        "key": "media",
        "kind": "reference",
        "required": false,
        "type": null,
        "default": null,
        "fqcn": "Shopware\\Core\\Content\\Media\\MediaEntity",
        "resolved": {
          "origin": "loader",
          "contextKey": null,
          "providerElementId": null,
          "path": null,
          "distribution": null,
          "contextType": null,
          "loaderSource": "entity",
          "configTemplate": { "entity": "media", "property": "mediaId" },
          "configComplete": true
        },
        "candidates": [
          {
            "origin": "loader",
            "contextKey": null,
            "providerElementId": null,
            "path": null,
            "distribution": null,
            "contextType": null,
            "loaderSource": "entity",
            "configTemplate": { "entity": "media", "property": "mediaId" },
            "configComplete": true
          }
        ]
      }
    ]
  },
  "diagnostics": {
    "wellFormed": true,
    "resolvable": true,
    "violations": []
  }
}
```

`resolutions` is keyed by element id. Each entry is the list of that element's declared properties with how each is (or is not) filled, and encodes as `{}` when empty (never `[]`). `kind` is `primitive` or `reference`; a `reference` property carries a `resolved` candidate (or `null`) and the full `candidates` list. A candidate's `origin` is `parent` (an ancestor provider, `providerElementId` naming the providing element). `root` is a root-ambient offer or an applied root-scoped mapping, including a non-root plugin source (`providerElementId` is null because no ancestor supplies it). `item` is an applied item-scoped mapping, which resolves against the current item of the enclosing repeated slot; it occurs only as `resolved`, never in `candidates`. `loader` is a data loader. `stored` is the element's own applied wiring: a stored reference wiring whose produced type resolves and is assignable to the declared FQCN, filling `resolved` directly when no mapping takes precedence, never a `candidates` menu entry. A `stored` candidate is not loader-shaped: its `loaderSource`, `configTemplate`, and `configComplete` all serialize as `null` (clients branch on `origin` before reading them). A loader candidate whose `configTemplate` has no entry serializes it as `[]`, not `{}`.

A client derives the specifications applicable to an element from the `bindingSpecifications` map on that element's type entry in [`content-system-element-types.json`](../../Layout/Type/docs/introspection.md) (`bindingSpecifications[element.component]`): the ids from the [Binding specifications](../../Binding/docs/introspection.md) fold that a client may pass as `bindingSpecificationId` to a bind-element action. It is a per-element-type catalog lookup, not a resolution against an element's actual wiring or ancestry.

`diagnostics.wellFormed` is true when there are no intrinsic-scope error violations (`LayoutGate::wellFormedness()`). `diagnostics.resolvable` is true when there are no binding-scope error violations (`LayoutGate::resolvability()`). A bound source enables all binding checks; unbound drafts can still report inline-token findings as described [below](#mapping-findings). Each violation derives its `scope` and `severity` from its `code`:

| `code`                   | `scope`   | `severity` |
|--------------------------|-----------|------------|
| `unregistered_component`     | intrinsic | error      |
| `duplicate_element_id`       | intrinsic | error      |
| `invalid_config`             | intrinsic | error      |
| `mismatched_reference_type`  | intrinsic | error      |
| `mismatched_property_type`   | intrinsic | error      |
| `unknown_style_option`       | intrinsic | error      |
| `nested_repeated_slot`       | intrinsic | error      |
| `orphaned_provider`          | intrinsic | warning    |
| `dangling_language`          | intrinsic | warning    |
| `unresolved_required`        | binding   | error      |
| `ambiguous_required`         | binding   | error      |
| `broken_required_chain`      | binding   | error      |
| `unfilled_required_input`    | binding   | error      |
| `invalid_mapping`            | binding   | error      |
| `unresolved_optional`        | binding   | warning    |

`mismatched_reference_type` flags a stored reference wiring (any `dataRequirements` entry the element carries, not only one recorded in `attributedSpecifications`) whose resolved produced type is not assignable to the property's declared FQCN. It is intrinsic, not binding-scope: the mismatch is a property of the element's own stored wiring, independent of any bound `rootSource`. A config that fails to resolve (a client defect) is `invalid_config` instead. A config that resolves and fits produces no violation. It becomes a `stored` resolution instead (see the `origin` note above).

`mismatched_property_type` flags a stored `properties` value that disagrees with the primitive type the element's type declares for that key, one violation per key, with `key` carrying the property name. `string` takes a string, `integer` an integer, `number` an integer or a float, `boolean` a boolean, and a union whose members are all primitive takes a value matching any member. For a non-translatable declaration `null` is accepted too, because whether a key may be absent or null is `unresolved_required`'s concern. A translatable declaration admits only a non-empty language map of the declared primitive, so `null`, a bare value and the wire's empty `[]` are all flagged. A map key that names no existing language is `dangling_language`, a warning. Every write surface rejects a key that is not a language id in lowercase UUID hex (see [mutation-errors.md](mutation-errors.md)). A key declared as `object`, as an FQCN, or as a union carrying either constrains nothing and is never flagged. Nor is a `resolvedBy` storage key the type does not also declare as a property. Like `unknown_style_option`, it never appears on a DAL write: the write-path constraint pass refuses such a tree before the gate that produces these diagnostics runs.

`nested_repeated_slot` flags an element whose filled [repeated slot](../../Layout/Type/docs/custom-types.md#repeated-slots) sits inside the content of another repeated slot, with `key` null and the message naming the slot.
A repeated slot renders its content once per item, and a second loop inside that content is not supported.
Because it is intrinsic, it also refuses a `content_layout` write and fails the preview.

## Mapping findings

`invalid_mapping` flags a stored data mapping the bound source's candidate catalogue does not admit, with `key` carrying the mapped property. This includes a property without `mappable`, an unavailable path, context cardinality different from the candidate's, a candidate value type that cannot fill the declared property, or an item-scoped mapping outside a repeated slot. An item-scoped mapping is judged against the catalogue of the enclosing repeated slot's item source instead of the root source's. It has binding scope because admission depends on the root source's catalogue. Without a `rootSource`, root-scoped whole-field mappings remain unjudged, item-scoped ones and item tokens are still judged against their item source, and explicit root inline tokens in opted-in properties still produce `invalid_mapping` violations because root inline mapping requires a bound source.

The same conditions refuse the `content_layout` write, where they surface as `CONTENT_SYSTEM__PROPERTY_NOT_MAPPABLE`, `CONTENT_SYSTEM__UNKNOWN_MAPPING_PATH`, `CONTENT_SYSTEM__MAPPING_CONTEXT_TYPE_MISMATCH`, `CONTENT_SYSTEM__MAPPING_TYPE_MISMATCH`, or `CONTENT_SYSTEM__ITEM_MAPPING_OUTSIDE_REPEATED_SLOT` on the property path.

For a mapped primitive or reference property, `resolved` reports the configured mapping with `origin: "root"`, or `origin: "item"` for an item-scoped mapping, and its typed display name in `contextKey`, such as `product.cover` or `AcmePlugin:image.media`. A mapped reference takes precedence over saved picker wiring and suggested context/loader candidates. This is source-selection metadata: invalid mappings still produce `invalid_mapping`, no source values are inspected, and the required-primitive rule remains unchanged.

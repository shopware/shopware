## Constraints

- Never rely on the pipeline resolving a placeholder in SKELETON mode, or one that a `RenderedTreeFinalizationEvent` listener adds; resolve it in the listener. Check: does a `{{token}}` the listener introduces reach a FULL-mode preparation step before the finalization event? Why: [rendering.md](../../docs/principles/rendering.md#the-two-tree-replacement-events-fire-at-fixed-points)
- Return from either event a tree with no repeated element id, and from `ContentTreePreparationEvent` also valid wiring. Check: can the tree passed to `replaceTree()` repeat an element id or, after preparation, break wiring? Either fails the render under [the final check](../../docs/principles/rendering.md#the-render-validates-the-whole-stored-forest-in-every-mode).
- Write a translatable property from a `ContentTreePreparationEvent` listener only as a language map, never as a bare value. Check: does every value the listener writes under a translatable key stay a map keyed by language id? A bare value throws `TRANSLATION_SHAPE_INVALID` at FULL-mode [language reduction](../../docs/principles/translation.md#language-reduction-happens-on-the-server-and-nothing-downstream-receives-a-language-map).
- Return from `RenderedTreeFinalizationEvent` a tree that carries no language map. No check enforces this. Check: does the listener write a map where a translatable property held its reduced value? Why: [rendering.md](../../docs/principles/rendering.md#the-two-tree-replacement-events-fire-at-fixed-points)
- Before adding a guard or rule on listener output, list every action the listener contract permits with its outcome (throw, drop or a new category). Never let a permitted action throw, and document a rule no guard can enforce. Check: can any permitted action reach the new throw? Why: [extension-surface.md](../../docs/principles/extension-surface.md#a-guard-on-listener-output-never-throws-on-an-action-that-the-extension-contract-permits)
- Add the cache tag of every value a listener puts into the render to the event's `cacheContext`, or call `disable()` on it when no tag covers the value.
  Check: can a value the listener writes reach the render without a tag while the cache context stays enabled? [caching.md](../../docs/principles/caching.md#the-component-that-adds-a-value-to-a-render-records-its-tag-or-disables-the-cache-context)

## Where to look

- The tree each event carries, `replaceTree()`, the private tree storage, the readonly event properties, the lack of `RenderingMode`, and the edits a finalization listener may make: [custom-listeners.md](docs/custom-listeners.md#custom-event-listeners)
- Editing `RenderedElement`, `RenderedTreeEditor::mapNodes()` and null properties: [listener-api.md](docs/listener-api.md#working-with-renderedelement)
- A worked listener, registering it with `#[AsEventListener]` and the autoconfigure requirement: [listener-api.md](docs/listener-api.md#example-reading-time-listener)
- Cache tags and disabling the cache from a listener: [listener-api.md](docs/listener-api.md#cache-context-in-subscribers)
- Priority ordering against other extensions' listeners: [listener-api.md](docs/listener-api.md#priorities)
- Pipeline step order and what a listener sees at each position: [README.md](README.md#execution-order)

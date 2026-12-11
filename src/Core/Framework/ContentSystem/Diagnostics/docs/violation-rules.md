# Violation Rules

## Dangling language

- `DanglingLanguage` (intrinsic, warning) reports one violation per key of a translatable property's language map that names no `language` row. It is keyed on the property and names the key in the message. It walks map values only, because `MismatchedPropertyType` already reports the other shapes. It gates no write and no transition, and it leaves required-input satisfaction alone ([translation.md](../../docs/principles/translation.md#translations-live-inline-in-the-element-tree-as-language-maps)). `analyze()` reads the language set lazily and at most once, through the cached `LanguageLoaderInterface`, so a tree without a translatable property triggers no read. The instance never memoizes the set, so a language created after an earlier `analyze()` call never reports as dangling. The loader's cache invalidates on `LanguageEvents::LANGUAGE_WRITTEN_EVENT` and `LanguageEvents::LANGUAGE_DELETED_EVENT`. A language row written without the DAL fires no event and leaves the cached set stale.

## Unfilled required input

- `unfilledRequiredInputViolations` runs per resolution alongside `propertyBindingViolation` inside `bindingViolations`. It fires only on a required Reference resolved via `CandidateOrigin::Stored` (one satisfied by parent context or a loader candidate never reaches it). The reference resolves, yet the element would serve empty. It encodes the stored `DataRequirement` config (`DataLoaderConfigSerializerProvider::encode`) and reads the source's config specification (`AbstractContentSystemDataLoaderMapResolver::resolve()->configSpecificationFor`). It emits one `UnfilledRequiredInput` per **required** `propertyReference` config key whose configured (string) value names an element property holding no value the loader is handed. That is either no stored value, where an absent key and an authored null both count, or a stored value the key's `referencedType` rejects, judged by `Hydration/DataLoader/ConfigKeySpecification::admitsReferencedValue()`. For a translatable property, both tests read its system-language entry ([translation.md](../../docs/principles/translation.md#a-required-translatable-property-is-filled-only-by-its-system-language-entry)). `LoaderInputResolver` hands the loader null for a rejected value, so a stored integer or boolean under a `string` key gates. Defaulted (`required: false`) `propertyReference` keys (the navigation shape) never gate. It keys on the input property (the control the Admin highlights) when it is a declared primitive, else on the reference property. The same neutral "has no value" message still names both keys. Stored wiring is never property-name validated. An undeclared storage key with an empty value is the normal pre-fill state of a resolvedBy reference, and a typo'd key is indistinguishable from it. No loader source name appears: the rule keys off `ConfigKeyKind::PropertyReference` only. `encode()` is not wrapped in a client-defect catch. A Stored resolution proves the loader and its serializer (via the prior decode that built the config object) are registered. A throw here is an internal fault that must surface.

## Unknown style option

- `UnknownStyleOption` (intrinsic, error) is reported once per `style` key of an element that the style option registry's strict `all()` does not know, keyed on the option name. It reports and never repairs; the write still rejects it. Which surface shows the code differs. The diagnose route and the draft mutation routes carry it in their 200 diagnostics body (the persisted mutation routes commit before diagnosing, so the write rejects first). The preview route turns it into an `elementTypesInvalid` 400 carrying the message (not the code) via `DraftLayoutChecker`. The DAL write never produces it, because the `Layout/Codec/StoredTreeConstraints` descriptor rejects an unknown option during `encode()`, which pre-empts the gate (see [Constraint errors at the write](#constraint-errors-at-the-write)).

## Nested repeated slot

- `NestedRepeatedSlot` (intrinsic, error) is reported once per filled repeated slot that sits inside the content of another repeated slot, at any depth.
  It is keyed on the element that owns the inner slot, with a null key.
  A slot is repeated when the owning type declares [`repeat`](../../Layout/Type/docs/custom-types.md#repeated-slots) on it.
  An empty repeated slot never reports, and the outer slot never reports.
  An unregistered component declares no repeated slot, because `UnregisteredComponent` already reports it.
  Being intrinsic, the violation refuses a `content_layout` write through `Validation/ContentLayoutWriteValidator`, fails the preview through `DraftLayoutChecker`,
  and appears in the 200 body of the diagnose route and the draft mutation routes.

## Stored requirement resolution

- `storedRequirementViolation()` runs one `resolveType()` call per stored `DataRequirement` the element carries (not only one recorded in `attributedSpecifications`) and reports exactly one outcome. A client-defect resolve failure is `InvalidConfig`. A resolve that succeeds but produces a type not assignable to the property's declared reference FQCN is `MismatchedReferenceType`. A resolve that succeeds and fits produces no violation (`Resolution/ElementResolver` reports it as a `Stored` resolution instead, never a `candidates` menu entry). `MismatchedReferenceType` is intrinsic, not binding-scope: the mismatch is a property of the element's own stored wiring, independent of any bound root source.

## Broken required chain

- `brokenChainViolations` reports a required consumer as `BrokenRequiredChain` unless an available `ProvidedContext` supplies it. Keys match exact-or-dot-path via `ContextPathResolver::matches()`, the delivery predicate, so a required dotted consumer that delivery would resolve is not reported broken. The availability formula appends the root context at every depth, while delivery hands its values to root-scoped consumers alone. So a `parent`-scope consumer is supplied only by a `ProvidedContext` with `root: false` and a `root`-scope consumer only by one with `root: true`. The message differs by consumer scope.

## Constraint errors at the write

- Field-serializer constraint errors throw before `PreWriteValidationEvent`, so `Validation/ContentLayoutWriteValidator` → `Validation/LayoutGate` → `LayoutDiagnostics` never runs and the response carries the constraint error alone.

## Invalid mapping

`InvalidMapping` is a property-specific binding error from `Mapping/StoredMappingInspector`, shared with the mapping write validator. Source and reporting-mode rules are documented under [mapping checks](../README.md#mapping-checks). Mapped references select a `Root` resolution, or an `Item` resolution for an item-scoped mapping; the shared `MappingConsumers` guard also skips the Stored-only required-loader-input check. Required primitives still need authored values. Static diagnosis reads catalogue metadata, never provider values.

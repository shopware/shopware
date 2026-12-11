## Constraints

- Allow `translatable` only on a top-level property declared as a lone primitive. Never put the flag on a union, `type: [string]` included, or on a [binding-derived storage key](docs/introspection.md#storageschema). Check: does the change admit the flag on a union, a nested member, a binding or a `resolvedBy` storage key? [translation.md](../../docs/principles/translation.md#translatable-is-valid-only-on-a-lone-primitive-type)
- Declare a type default bare and wrap it only through `PropertyType::inStoredShape()`. Check: does the change build a language map for a default or a preset value anywhere else? [translation.md](../../docs/principles/translation.md#a-value-the-module-produces-is-declared-bare-and-wrapped-by-one-owner)
- Declare no context provider or consumer on a type. Check: does the change add a wiring field to `PropertySpecificationDto`? `resolvedBy` and `defaultMapping` are the declared initialization exceptions, not mandatory consumers, and their tests pin the rules. A slot's `repeat` describes the template's loop and wires nothing: `SlotRepeatSpecificationTest` pins that it carries only `over` and `as`, and `SlotRepeatOverPropertyValidatorTest` that `over` names a declared top-level property.
  A slot's `defaultContent` brings elements into a fresh scaffold only: `SlotDefaultContentValidatorTest` pins its shape, `SlotDefaultContentReferenceValidatorTest` and `ContentSystemElementTypeRegistryTest` what it may name, and `SlotDefaultContentSeederTest` that only fresh scaffolds receive it. [type-declarations.md](../../docs/principles/type-declarations.md)
- Set `required` from this type's own behaviour, never by copying a sibling. Check: can the element render something useful without the value? Then it is optional. `LayoutDiagnosticsTest` pins both outcomes. [type-declarations.md](../../docs/principles/type-declarations.md)
- Never read `adminUI` server-side to decide storage, validation or normalization. Declare a storage-relevant kind as its own typed key. Check: does any PHP outside a serializer, a schema generator or a shape check read the block's content? [type-declarations.md](../../docs/principles/type-declarations.md)
- Decide whether a stored value conforms to a declared type only through `PropertyType::enforceableTypes()` and `admits()`. Check: does a caller keep its own type table? [values.md](../../docs/principles/values.md)
- Ship an element capability as a declaration the module reads, never as a core edit per entity or per element. Check: could an app ship it with no core edit? [extension-surface.md](../../docs/principles/extension-surface.md)
- Fail a declaration or registration defect at registry load or container build, before any request uses the declaration. Throw on a malformed database registry row as on a malformed file, never skip it or give it a placeholder name. Check: does a registry loader skip, log or rename a malformed declaration? `ContentSystemDataLoaderCompilerPassTest` pins the build side.
  The one exception is an app or plugin type's unresolvable default slot content, which the registry drops and logs, because another extension's lifecycle can break it after install; `ContentSystemElementTypeRegistryTest` pins it. [failure-and-loss.md](../../docs/principles/failure-and-loss.md)
- Mapping is an opt-in: `mappable` and `inlineMappable` are mutually exclusive; inline mapping requires a top-level property of exactly `string`. Check: validators reject invalid declarations, and candidate admission uses the declared type. [custom types](docs/custom-types.md#mappable)

## Where to look

- Type properties as the hydrated output schema, and the property key shared by type spec, `dataRequirements`, `acceptsContext` and the rendered element: [output-schema.md](docs/output-schema.md#key-based-linkage)
- The `storageSchema` derived by `StoredSchemaResolver`: [introspection.md](docs/introspection.md#storageschema)
- Loaders, registry decoration, compiler pass, `DatabaseTypeLoader` and app integration: [architecture.md](docs/architecture.md)
- Naming alignment with Storefront Twig components: [architecture.md](docs/architecture.md#naming-alignment-with-storefront-twig-components)
- Registering a type from a plugin or app, and the plugin type directory hook: [custom-types.md](docs/custom-types.md#registration)
- Type name derivation from the file path, the source prefixes and the kebab-case filename rule: [custom-types.md](docs/custom-types.md#name-resolution)
- Type YAML, property fields, the canonical primitive set and the `enum` and `default` rules: [custom-types.md](docs/custom-types.md#yaml-structure)
- Name uniqueness across sources, collision detection and the source labels: [custom-types.md](docs/custom-types.md#collision-detection), [introspection.md](docs/introspection.md)
- App activation and the cached registry: [custom-types.md](docs/custom-types.md#app-lifecycle)
- What a slot's default content may name, and what install and the registry do when it names nothing registered: [custom-types.md](docs/custom-types.md#default-slot-content)
- Inline `bindings:` sections in a type YAML: [README.md](README.md#inline-bindings-sections)
- Why the value rules hold, and what was decided against: [values.md](../../docs/principles/values.md)
- Mapping opt-ins, `defaultMapping`, and candidate cardinalities: [custom types](docs/custom-types.md#mappable), [introspection](docs/introspection.md), [mapping principles](../../docs/principles/data-mapping.md)

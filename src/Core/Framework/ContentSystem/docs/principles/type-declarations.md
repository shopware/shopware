# Type declarations

A type declaration describes the properties and slots of an element type, and this area limits what it may state.

## Context wiring belongs to the element, never to the type

A stored element's `providesContext` and `acceptsContext` entries in the layout set which context that element provides and consumes. A type declares the properties that an instance may wire. A type declares no [provider](README.md#glossary) and no [consumer](README.md#glossary). A reference property without `resolvedBy` therefore stays wirable in any layout.

Why: A type-level required consumer would apply at element creation, without ancestors or [root context](README.md#glossary), and block the write where nothing supplies the key.

Exceptions: `resolvedBy` offers loader-backed default wiring through `DefaultBindingSpecificationSynthesizer`. A mappable property's `defaultMapping` offers an initial typed source only for compatible fresh scaffolds.
A slot's default content brings elements only into a fresh scaffold, and they receive default wiring like any fresh scaffold.
None of these declares a mandatory consumer. Direct DAL writes do not seed mapping consumers; see [mapping initialization](data-mapping.md#initialization-preserves-authored-choices).
A slot's `repeat` names the collection property that the component's template loops over and the name of one item inside the slot.
It states a fact about the template, wires nothing and declares no consumer.

In code:

- `PropertySpecificationDto` has no wiring field.
- `SlotRepeatSpecification` carries only `over` and `as`, and `SlotRepeatOverPropertyValidator` admits only an `over` that names a top-level property of the same type whose declared type can hold a collection.
- `ContextDistributor` reads each element's own `contextDefinitions`.
- `SlotDefaultContentValidatorTest` pins the shape of a slot's `defaultContent`, `SlotDefaultContentReferenceValidatorTest` and `ContentSystemElementTypeRegistryTest` what it may name, and `SlotDefaultContentSeederTest` that only fresh scaffolds receive it.
- See [output-schema.md](../../Layout/Type/docs/output-schema.md).

## Each type sets the required flag of a property for its own reason

Where a declared property states `required`, the value comes from the declaring type's own behaviour and never from a sibling type. An omitted `required` flag reads as optional. Required means that the element has no useful rendering without the value. An unresolved required property therefore blocks the write. An unresolved optional property passes the write. `LayoutDiagnostics` warns about an unresolved optional property only when the property has no source.

Why: A wrong optional flag lets a misplaced element pass the write and render empty, with only a warning.

In code:

- `PropertySpecification::required()` carries the flag.
- `LayoutDiagnostics` reports `ViolationCode::UnresolvedRequired` as an error and `ViolationCode::UnresolvedOptional` as a warning.
- See [Diagnostics/README.md](../../Diagnostics/README.md).

## Presentation hints belong to the editor, and the server never branches on them

The `adminUI` block on a type property or a style option is presentation metadata for the administration. The module bases no storage, validation or normalization rule on the content of the `adminUI` block. The declaration validator checks only that the `adminUI` block is well-formed. The declaration states a storage-relevant kind as its own typed key.

Why: The box-spacing branch of `ElementStyleNormalizer` once chose its storage rule from the `adminUI` component name. Swapping the editor control would then silently change how values are stored.

In code:

- `ElementStyleNormalizer` branches on the declared `StyleOptionSpecification::kind()` value `KIND_BOX_SPACING`.
- `StyleOptionSpecification::adminUI()` has no server-side caller.
- `TypedStyleOptionValidator` checks only the shape of the `adminUI` block.
- See [option-model.md](../../Layout/Element/Style/docs/option-model.md).

## A style option value carries no regex pattern

A style option declaration has no `pattern` facet. A string value is bounded by `maxLength`, which defaults to 255.

Why: An app-supplied regex compiled from untrusted data and run on every write is a ReDoS vector.

In code:

- `StyleOptionValueType` declares `maxLength` and `DEFAULT_STRING_MAX_LENGTH`, and no pattern.
- `StyleOptionSpecificationSerializer::denormalize()` reads no `pattern` key.
- See [option-yaml.md](../../Layout/Element/Style/docs/option-yaml.md).

## Also true by construction

- No registered type carries `translatable` on a union, a non-primitive type or a nested member, because `TranslatableTypeValidator` fails the element type load: [translation.md](translation.md#translatable-is-valid-only-on-a-lone-primitive-type)
- Only a primitive or all-primitive union constrains a value member by member. A bare `object`, an `array`, a class reference or a union carrying one admits any value: [PropertyTypeConformanceValidator](../../Layout/Codec/PropertyTypeConformanceValidator.php)

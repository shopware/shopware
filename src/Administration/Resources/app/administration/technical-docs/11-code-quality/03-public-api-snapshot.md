# Public API snapshot

> Status: In-Progress

The Administration gets a generated snapshot of its public API and a check that blocks unannounced breaks, see [#22591](https://github.com/shopware/shopware/issues/22591).
Both are built in steps.
Five parts exist so far: the snapshot of the components with their blocks and members, the snapshot of the services, the stores and the `Shopware` object, the markers that announce a change, the break check for all of them, and the fixtures that the generator and the break check have to satisfy.
The grammar of the markers is in `eslint-rules/deprecation-rules/utils/api-markers.ts`, the code of the generator in `scripts/generate-public-api/`.

## Snapshot

The snapshot is committed in `public-api/`.
It lists every component that core registers, with the members its options object declares and the blocks of the template it renders.
A component also lists what extensions reach through the Extension SDK: the position identifiers of its template and the data sets its script publishes.
It also lists every service that core registers, with the properties and methods of the object behind it, and every store with its state, getters and actions.
The global `Shopware` object is listed with the objects below it.
Every module that core registers is listed with its routes and its navigation entries.
The keys of the English snippets are listed with their placeholders and plural forms.
The filters, the directives and the ACL privileges that core registers are listed by the folder that registers them.
A pull request that adds, renames, moves or removes a block, a prop, a method, a service, a store, a route, a snippet key, a filter, a directive or a privilege therefore shows that change in its diff.

Regenerate it after such a change and commit the result:

```bash
composer admin:generate-public-api
```

`scripts/generate-public-api/snapshot/committed-snapshot.spec.ts` fails while the committed files differ from the sources.
When a block, a position identifier, a data set, a route, a navigation id, a snippet key, a filter, a directive or a privilege of the committed snapshot is gone from the sources, it reports that as a breaking change and names it.
Regenerating the snapshot makes both tests pass, because they compare files and judge no change.
The break check judges a change, see "Break check".
It runs on every pull request as a report and blocks nothing so far.

### Files

A component has one report, named after the component and placed beside its folder, without the leading `src/`.
`src/module/sw-order/page/sw-order-detail/index.js` gives `public-api/module/sw-order/page/sw-order-detail.api.md`.

The services of a source file share one report, named after that file without the leading `src/`.
`src/core/service/api/cache.api.service.js` gives `public-api/core/service/api/cache.api.service.api.md`.
The stores of a source file share one report in the same way.
The `Shopware` object and the objects below it share the report of the file that builds it, `public-api/core/shopware.api.md`.
A module has the report `module.api.md` in its folder: `src/module/sw-order/index.js` gives `public-api/module/sw-order/module.api.md`.
A snippet folder has the report `snippet.api.md` in place of the folder: `src/module/sw-order/snippet` gives `public-api/module/sw-order/snippet.api.md`.
A folder that registers filters, directives or privileges has its report in place of the folder in the same way: `src/app/filter` gives `public-api/app/filter.api.md`, and `src/module/sw-order/acl` gives `public-api/module/sw-order/acl.api.md`.

| File | Content |
|---|---|
| `<name>.api.md` | The report for reviewers, which merges both flag states |
| `index.json` | The components with their file, visibility, parent and the names of the blocks they render, and the services, the stores, the objects of the `Shopware` object and the modules with their file and visibility, for tools such as ESLint rules. `positionIdentifiers` and `dataSets` map every id to the components that offer it, and `routes` and `navigation` every route name and navigation id to the module that holds it, without those that are marked `@private` themselves. `snippetFiles` lists the snippet folders with their report and their English files, and `snippets` maps every snippet key to the folders that define it. `filterFiles`, `directiveFiles` and `aclFiles` list the folders of filters, directives and privileges with their report and the files that register into them, and `filters`, `directives` and `privileges` map every name to the folders that register it, without those that are marked `@private` themselves |

The `.d.ts` contracts follow once they can be type-checked, see "Not covered yet".
All files are marked as generated, so GitHub collapses them in a diff.
Names and lines are sorted by code point, and the files contain no line numbers, so a change to a template only changes the lines of the blocks it touches.

```text
component sw-example-field-set  public  js
  registered src/app/component/index.ts
  source src/app/component/form/sw-example-field-set/index.js
  template src/app/component/form/sw-example-field-set/sw-example-field-set.html.twig

blocks
  sw_example_field_set
    sw_example_field_set_content
    sw_example_field_set_mt_tabs  [from v6.8.0]
    sw_example_field_set_tabs  [until v6.8.0]
```

- The report shows the blocks as a tree, two spaces per level, with the blocks of one parent sorted by name.
- A block that the template declares under several parents is listed under each of them.
- Twig blocks and `<sw-block name="...">` elements share one tree.
  A `.vue` component is found through the file that re-exports it, or through a registration that imports the `.vue` file directly.
  A bound `:name` has no literal name and is left out.

### Extend children and core overrides

The report of a component shows the template it renders.
For an extend child that includes the blocks it inherits, so a block change in a parent changes the reports of its extend children too.
Each block of an extend child carries its origin as the first marker:

| Marker | Meaning |
|---|---|
| `[inherited]` | Taken unchanged from the component it extends |
| `[replaced]` | Redeclared without `{% parent %}`, so the blocks inside the parent block are gone |
| `[keepsParent]` | Redeclared with `{% parent %}` |
| none | A block the child adds inside a block it redeclares |

```text
component sw-example-tile  public  js
  extends sw-example-card
  ...

blocks
  sw_example_card  [inherited]
    sw_example_card_content  [inherited]
      sw_example_card_text  [replaced]
    sw_example_card_header  [keepsParent]
      sw_example_card_title  [inherited]
      sw_example_tile_badge
```

The origin is relative to the direct parent: a grandchild marks a block `[inherited]` whatever its parent did with it.
The inherited blocks of a public child are public, also when the parent is private.
A child is limited to the flag states in which every component of its chain is registered.

The generator merges the templates by the rules of `src/core/factory/template.factory.js`, which differ from plain Twig:

- Only the top-level blocks of a child template replace blocks of the parent.
  A block inside them is a new block at that place, even when the parent has a block of that name elsewhere.
- A top-level block that the parent does not have is dropped, and the blocks directly inside it count as top-level blocks.
  This lets a child wrap its template in a block of its own, which is then no block of the component.
- A redeclaration replaces the whole block.
  `{% parent %}` brings the parent content back, directly in the redeclaration or one block deeper.
- Below a block that a child redeclares, the same template cannot redeclare another block, with or without `{% parent %}`.
- A block the child declares twice uses the first declaration.
  A block the parent has several times is replaced in every place, and `{% parent %}` takes the content of the first one.
- The flag state of a block comes from the place where it renders.
  A `v-if` around a top-level block of a child template has no effect, because only the content of that block is used.

A core `Component.override` has no report of its own yet.
Its template is applied to the component it overrides, as at runtime, so the blocks it adds or removes show up in the report of that component and of its extend children.
Core overrides apply before a child extends the component, ordered by their index.
The runtime applies overrides with the same index in the order they are registered, which the generator cannot know, so it takes them in the order of their file paths.
Unlike an extend template, each top-level block of an override is applied on its own, so a later block can replace one that an earlier block kept or added.

Some blocks of an extend or override template never render: the runtime drops a block that replaces nothing, without a warning.
Such a block is in no report, and `scripts/generate-public-api/read/template/extend-chain.spec/runtime.spec.ts` fails when a template declares one.
The same spec registers every template with the runtime factory and compares the blocks of each component with the snapshot, their origin included.

### Block structure

An override replaces the content of a block, but it runs in the place of the block.
The report shows what that place offers, and which elements make a block unsafe to replace.

```text
blocks
  sw_example_card
    sw_example_card_empty  [after v-if]
    sw_example_card_item  [scope: index, item]

crossings
  <div>  sw_example_card_header -> sw_example_card_footer
  v-if  sw_example_card_title -> sw_example_card_fallback
```

| Marker or line | Meaning |
|---|---|
| `[after v-if]` | The block follows an element with `v-if` or `v-else-if`, so an override may start with `v-else-if` or `v-else` |
| `[scope: <names>]` | The variables of the `v-for` and slot elements around the block, which an override can use |
| `<tag>  <a> -> <b>` | An element opens in block `a` and closes in block `b`, so replacing one of them leaves a tag without its partner |
| `v-if  <a> -> <b>` | A `v-if` chain of block `a` continues in block `b`, so replacing `a` leaves a `v-else` without its `v-if` |

- Only whitespace, comments and the tags of other blocks may stand between the element and the block, as in Vue.
  A `v-else` closes the chain.
- A conditional slot, `<template v-if="..." #name>`, counts for no block: Vue continues it with another slot only.
- A block has the variables of the blocks around it.
  A block the template declares in places with a different context has one line per context.
- `(root)` stands for the template outside of every block.
- A chain is no crossing when the block of the earlier member holds the block of the later one.
- The origin of an extend child comes first, then `[after v-if]`, `[scope: ...]` and the flag state.

The structure is read from the template a component renders, after the merge along its extend chain.
An inherited block has the context of its place in the parent, and a block the child adds has the context of the place it renders in.
`scripts/generate-public-api/read/template/block-structure.spec/compiler.spec.ts` asks the Vue compiler the same questions about every block of the Administration and compares the answers.

The generator also keeps the conditions of the chain a block follows, whether the content of the block continues that chain, and where each variable comes from, for example `v-for products` or `slot sw-data-grid#actions`.
The break check compares them, see "Break check".
The files do not contain them, so an edit to a condition changes no file.

### Members

The report lists what a plugin reaches besides the blocks: the members of the options object, and the slots and template refs of the template.
It also lists what an app or a plugin reaches through the Extension SDK, see "Position identifiers and data sets".
CSS classes are no public API, so the report does not list them.

```text
mixins
  notification, listing

inject
  acl
  factory from repositoryFactory

props
  entity: string
  value?: string  default='medium'

emits
  update:value(...args: any[])

slots
  footer  { item }  block=sw_example_card_footer

data
  pagination: object
    page: any

computed
  hasTitle: any

methods
  onDeleteItem(item: any, itemIndex?: any): any  [bc-change ParameterRemoval v6.8.0 itemIndex]
  onSave(): Promise<any>  [deprecated tag:v6.8.0]

position-ids
  sw-example-card  card  host=mt-card  block=sw_example_card
  sw-example-card-tabs  tabs  host=sw-tabs  block=sw_example_card_tabs  [until v6.8.0]
  sw-example-card-tabs  tabs  host=mt-tabs  block=sw_example_card_mt_tabs  [from v6.8.0]

data-sets
  sw-example-card__item  path=item

refs
  grid  -> sw-data-grid  block=sw_example_card_grid
  rows  -> sw-data-grid-row  list  block=sw_example_card_grid

notes
  unresolved computed ...mapPageErrors(errorConfig)
```

| Section | A line holds |
|---|---|
| `mixins` | The registered mixins on one line, in the order the component applies them |
| `inject` | The local name, and the injected key when it differs |
| `provide` | The provided key |
| `props` | The name with `?` for an optional prop, its type, and its default as the source writes it, or `default=factory` |
| `emits` | The event with the parameters of its validator, `...args: any[]` for the array form |
| `slots` | The name, the props the slot passes, and the block around it |
| `data` | The key, and the keys of a nested object literal indented below it |
| `computed` | The name and the type its getter declares |
| `methods` | The signature. A parameter with a default is optional and shows its default, a destructured one is named `arg<position>`, and a method that returns a promise returns `Promise<any>` |
| `position-ids` | The position identifier, what an extension can add there, the element that carries it, and the block around it |
| `data-sets` | The id of the data set and the path of the data in the component |
| `refs` | The ref, the tag it sits on, with `list` for a ref inside a `v-for`, and the block around it |
| `notes` | What the generator could not read, see below |

The sections stand in this order, with `blocks` and `crossings` between `methods` and `position-ids`.
A name that has one line in each flag state lists the line of the current state first.

- A component lists its own members.
  The members of its mixins and of the component it extends are in their units.
- Only the syntax is read, so code inside a method changes nothing.
  A JavaScript member is `any`.
  A TypeScript member keeps the text of its annotation, and a prop the type argument of `PropType<...>`.
- The prop constructors map to `string`, `number`, `boolean`, `object`, `any[]` and `(...args: any[]) => any`.
  Any other constructor, such as `Criteria`, keeps its name, and `null` in a list of constructors is `null`.
  A list of constructors is printed in code point order, so reordering it changes nothing.
- A method returns a promise when it is `async`, declares a `Promise` return type, or every `return` hands back a promise the source builds: a `.then()`, `.catch()` or `.finally()` chain, a `Promise.*()` call or `new Promise()`.
  A plain call such as `this.repository.save()` may return a promise too, but only the type checker knows, so it does not count.
  A method returns no promise when it declares a type such as `void` or `string[]`, or when every `return` hands back nothing or a value the source builds, such as a literal, an object, an array or a comparison.
- The options object is found behind `wrapComponentConfig`, `defineComponent` and a `const` of the same file.
- `mapPropertyErrors`, `mapCollectionPropertyErrors`, `mapState`, `mapGetters`, `mapWritableState`, `mapActions` and `mapMutations` add the members they list as literals.
  A method keeps its parameters when a helper such as `debounce` wraps the function.
- Slots and refs are read from the template after the merge along the extend chain, so an extend child lists what its parent renders too.
  A slot or a ref in two blocks has one line per block, because a plugin replaces it when it overrides that block.
- A marker in the comment directly above a member follows its line: `[deprecated tag:vX]`, `[bc-change <Kind> vX]` with the parameter it names, and `[private]`.
  The comment can be a JSDoc comment or a `//` line.
  A block shows its markers the same way, behind its context.

A note says that a section may miss members, with the start of the source the generator could not read:

| Note | Meaning |
|---|---|
| `unresolved <section> <source>` | A spread, a computed key or a name that is no literal in that section |
| `unresolved options <source>` | A spread into the options object, a `setup` function, or a source without an options object, such as a native component |
| `dynamic-ref <expression>`, `dynamic-slot <expression>` | A bound `:ref` or a `<slot :name>` |
| `dynamic-position-identifier <expression>`, `dynamic-data-set <expression>` | A position identifier or a data set id that gets its value at runtime |

`scripts/generate-public-api/read/options/option-members.spec/runtime.spec.ts` loads every component of the Administration and compares the names with the options object at runtime.
A section with a note may hold fewer names than the runtime, every other section has to hold the same.

### Position identifiers and data sets

An app or a plugin names a position identifier or a data set through the Extension SDK, without naming the component that offers it.
`ui.componentSection.add({ positionId })` and `ui.tabs(id).addTabItem()` render into a position, and `data.get({ id })`, `data.subscribe()` and `data.update()` use a data set.

- A position identifier is a static `position-identifier` attribute in the template, or a bound one that holds a plain string.
  An empty one and `null` are placeholders and are not listed.
- The second column says what an extension can add there, by the element that carries the id.

  | Kind | Element |
  |---|---|
  | `card` | `mt-card`, `sw-card`, `sw-card-deprecated` |
  | `tabs` | `mt-tabs`, `sw-tabs`, `sw-tabs-deprecated` |
  | `componentSection` | `sw-extension-component-section` |
  | `teaserPopover` | `sw-extension-teaser-popover` |
  | `attribute` | Every other element, which renders nothing for an extension by itself |

  The kind is read from the name of the element alone, the last one of a path.
  A card renders nothing at the id itself: an extension adds its section at `<id>__before` or `<id>__after`, and the plugin code of a finding about the id shows one of those that the component has.
- A host can render positions of its own from the id it gets.
  `mt-card` and `sw-card-deprecated` take the prop `positionIdentifier` and render `<sw-extension-component-section :position-identifier="positionIdentifier + '__before'" />`, and the same for `__after`.
  The component that puts the id on the host offers these positions too, with the path of the elements as host, the line and block of its own element, and the flag states that both have:

  ```text
  sw-product-detail-base-prices  card  host=mt-card  block=sw_product_detail_base_price_card
  sw-product-detail-base-prices__after  componentSection  host=mt-card>sw-extension-component-section  block=sw_product_detail_base_price_card
  sw-product-detail-base-prices__before  componentSection  host=mt-card>sw-extension-component-section  block=sw_product_detail_base_price_card
  ```

  A host hands the id on with a binding of its `positionIdentifier` prop, alone or followed by a string, or, in the flag states without that prop, with `v-bind="$attrs"`, as `sw-card` does to `mt-card` and `sw-tabs` to `mt-tabs`.
  The positions follow every such step, so `sw-chart-card` gives `host=sw-chart-card>mt-card>sw-extension-component-section`.
  An id that a host hands on unchanged sits on the element at the end of the way, `host=sw-chart-card>mt-card`, so its kind is `card`.
  A host that is on its own way again adds nothing more there.
  A host whose prop has a string as its default renders with it when it gets no id, as `sw-order-line-items-grid-sales-channel` does.
  The component that renders such a host without an id offers what the host renders from the default.
  A binding of `positionIdentifier` in a component that does not declare the prop stays a `dynamic-position-identifier` note.
  An id that only falls through to the root element of a component without `v-bind="$attrs"` is not followed.
  So the existing rules guard these positions: a host that stops rendering one removes it from every component that puts an id on that host.
  The finding of each such component names the host, where the change belongs.
  A `@deprecated` block around the element in the template of a host announces the removal for every component that puts an id on that host, like a deprecated block around a position identifier in the component itself.
- A position identifier is read from the template after the merge along the extend chain, like a slot or a ref, and has one line per element and block that carries it.
- A data set is a `publishData({ id, path, scope })` call anywhere in the script of the component, also in the `<script setup>` of a `.vue` file.
  The comment directly above the statement of the call holds its markers: `/** @deprecated tag:vX */` announces its removal.
  A data set that several calls publish has the markers of all of them.
  An `@private` in that comment does not make the data set private, because an extension reads it by its id all the same.
- An extend child runs the script of its parent, so it publishes the data sets of the parent as well.
  It leaves out a data set whose calls all sit in entries of `methods` that the child replaces without calling them with `this.$super()`, as `sw-mail-template-create` does with `createdComponent`.
  A call in a lifecycle hook, or anywhere else outside of `methods`, runs for the child in any case.
- A position identifier carries no comment of its own.
  It goes away with a deprecated block around it, like a slot or a ref.

An extension names neither the component nor the block.
What it adds at a position identifier shows up on every page whose component offers the id, and it reads a data set from whichever component publishes it.
So every component that offers one guards it, and the break check looks at the other components only to tell a move from a removal:

- A component that drops one reports a break, also while another component still offers it, because the extension's content leaves the page of that component.
  `sw-settings-units-content` sits on the list and on the detail page of the units, so a list page without it loses what extensions add there.
- One moves when another component offers it at the head commit that did not offer it at the base commit.
  A move is no finding, even when a third component kept offering it all along.
- One that goes away with its component is a break, also when only one flag state stops registering the component, unless another component still offers it.
  A component that is gone renders no page of its own any more, and the position still renders where the other component sits: `sw-mail-template-create` extends `sw-mail-template-detail`, and folding it into its parent keeps every inherited id on the page that the parent renders.
  The component itself is no finding, so such a change reports nothing.
- A component that starts to offer one reports an addition, unless another component dropped it with the same change.
  A new component, such as a new extend child that inherits the ids of its parent, reports no addition for one that another component already offered.
- `position_kind_changed` compares the elements that carried the position identifier in the component with those that carry it now in the component and in the components it moved to, or in all components when the component is gone.
  A card that the id leaves is no finding of this rule: a card renders nothing at the id itself, and `position_missing` reports `<id>__before` and `<id>__after` that it renders.

The rule only compares who offers a name at both commits, so a reviewer can follow it from the diff.
A component that only one commit has, or that a flag state does not register, is compared with all components of the other commit, because it has no page of its own there.
It cannot tell a real move from a component that drops an id while an unrelated one picks up the same id, and treats both as a move.
A new component counts as one that picks up all its ids, also a new extend child that only inherits them, so a pull request that adds such a component hides a drop of the same id on another page.

`scripts/generate-public-api/read/extension-sdk.spec/sources.spec.ts` searches the text of every source file for both and compares the ids with the snapshot.
The snapshot replaces `src/meta/position-identifiers.json` and `src/meta/data-sets.json`, which listed the ids without their component.

### Services

A service is the object that `Shopware.Service('<name>')` returns.
The generator finds a service by its registration and reads the object behind it from the syntax, without running it.

```text
service exampleSearchService  public  js  untyped  provider
  registered src/module/sw-example/init/services.init.js
  source src/module/sw-example/service/example-search.service.js

properties
  maxResults: any

methods
  getFields(entity: any, forceReload: any): any
  reset(): Promise<any>  [deprecated tag:v6.8.0]
  search(term: any, limit?: any = 25): any
```

- The header line names the service, its visibility, the language of its source, what the `ServiceContainer` interface declares for the name, and how the service is registered.
  `typed` is an entry with a type, `any` an entry with `$TSFixMe` or `any`, and `untyped` a name without an entry.
- `provider` is a call of `addServiceProvider('<name>', <provider>)` or of `Shopware.Service().register('<name>', <provider>)`.
  `api-service` is a class below `src/core/service/api/`.
  The boot sequence creates one instance per file there and registers it under the name the constructor assigns to `this.name`.
- The generator follows the provider to the object: through `new`, through the call of a factory function, and through names and imports, down to a class or an object literal.
  `source` is the file of that class or literal.
  An object that the provider writes itself has the file of the registration as its source.
- A class gives its methods, properties and getters, what its constructor assigns to `this`, and what it inherits along its `extends` chain.
  `private`, `protected`, `#private` and static members are left out, because code that holds the service cannot reach them.
- An object literal gives its keys.
  A key that names a function of the same file, as in `return { search }`, has the signature and the comment of that function.
- A method is printed like the method of a component, and a property with the type the source declares for it.
- A service that is a function has no members, and neither has one whose provider returns nothing.
- Core registers some services twice with the same object, which is one service in the snapshot.

What the generator cannot follow becomes a line under `notes`, and the service stays in the snapshot with its name:

| Note | Reason |
|---|---|
| `unresolved provider ...` | The provider returns something the generator cannot follow, such as a value it gets from a package |
| `unresolved parent ...` | The class extends one that the sources do not declare under that name |
| `unresolved members ...` | An object literal spreads something that is no object literal, or has a computed key |

The Administration has one of these notes today.

### Stores

A store is the object that `Shopware.Store.get('<id>')` returns.
The generator finds a store by its `Store.register` call and reads its definition from the syntax.

```text
store exampleCart  public  ts  typed  setup
  registered src/app/store/example-cart.store.ts
  source src/app/composables/use-example-cart.ts

state
  discount: any
  items: string[]

getters
  total: number

actions
  addItem(item: string): void
  clear(): void
```

- The header line names the store, its visibility, the language of its source, whether `PiniaRootState` has an entry for the id, and the style of its definition.
- An `options` store is given by `state`, `getters` and `actions`.
  The id is the `id` option, or the first argument of `register('<id>', { ... })`.
- A state property has the type the source writes for it: an `as` on its value, or its member in the type that the state function returns or asserts its object to be.
  That type is read when it is a type literal, or an interface or type alias of the same file.
- A getter has the return type it declares, and an action is printed like a method.
  One that the options take from another place, as `actions: { load }` does for an imported `load`, is read from its declaration and carries the markers of that declaration.
- A `setup` store is a function, which usually stands in a composable.
  `source` is the file of that function, and the store has what the function returns.
  A value built by `ref`, `shallowRef`, `reactive`, `shallowReactive` or `readonly` is state, one built by `computed` is a getter, a function is an action, and every other value is state.
  The type of such a value is the type argument of the call, as in `ref<string[]>([])`, or what the function inside `computed` declares to return.
- The keys of an object literal that a setup store spreads, as `...state` or `...toRefs(state)`, are state, also when another file declares the object.
- An unreadable part is a line under `notes`: `unresolved state ...`, `unresolved getters ...`, `unresolved actions ...`, `unresolved members ...` for the object a setup store returns, and `unresolved store ...` for a definition the generator cannot follow.
  The Administration has none of these notes today.

### Modules and routes

A module is what `Shopware.Module.register('<id>', { ... })` registers.
Plugin code opens a route by its name, links to it, names it as the `parentPath` of its own route, and hangs its navigation entries below the id of a core entry.
None of that names the module.

```text
module sw-example  public  js  core
  registered src/module/sw-example/index.js
  source src/module/sw-example/index.js
  entity example
  title sw-example.general.mainMenuItemGeneral
  routes sw.example.* -> /sw/example/*

routes
  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  redirect=sw.example.detail.base  privilege=example.viewer  parentPath=sw.example.index
    sw.example.detail.base  /sw/example/detail/:id/base  -> sw-example-detail-base
  sw.example.index  /sw/example/index  -> sw-example-list  privilege=example.viewer  appSystemView=list

navigation
  sw-example  path=sw.example.index  parent=sw-catalogue  privilege=example.viewer
```

- The header line names the module, its visibility, the language of its source and its `type`.
  `entity` and `title` follow when the manifest sets them, and `routes` gives the prefix of the route names and of the paths.
- A route has the name and the path it has in the router.
  The generator builds both as `src/core/factory/module.factory.ts` does: from `routePrefixName` and `routePrefixPath`, or from the id of the module, and for a child from the name and the path of its parent.
  A `coreRoute` keeps its path.
- A child route stands below its parent, indented once per level.
- After the path follows `-> <component>`, which is `component` or `components.default`.
  `redirect`, `alias`, `privilege`, `parentPath` and `appSystemView` are listed when the route sets them, `coreRoute` for a core route and `propsMapper` for a route with `props`.
- A value that a check of a major flag decides gives one line per flag state.
  The path is the exception, because the paths of the children build on it: it is read as in the current state, with a note.
- A check of a major flag can also decide between two sets of routes or children, and each route exists in the flag states of its set.
  `undefined` stands for no routes.
- The routes or the children that a function of the same file returns are read from the object it returns.
- A navigation entry is listed by its `id`, with its `path`, `parent` and `privilege`.
  An entry without an id is left out, because a plugin cannot name it.
- An unreadable part is a line under `notes`, and the rest of the module is still listed: `unresolved routes ...`, `unresolved navigation ...`, or `unresolved module ...` for an option of the header that is no plain string.
  A spread is noted too, and so is an option that an object takes over from a variable of the same name, because only what the manifest writes itself is read.
  The Administration has no such note today.

A module is private when the comment directly above its registration has an `@private` tag, and its report says so with the line `visibility-source registration`.
Its routes and navigation entries stay public API, because plugin code names them without the module.
Their lines in the report of a private module are marked `[public]`, as those of a position identifier in a private component are.
A single route or navigation entry is private when the comment directly above it says so, and so are the routes below a private route, because a child renders inside its parent.
Many core modules are private, among them `sw-dashboard`, `sw-flow` and `sw-extension`, and plugins open their routes all the same.

`read/admin-modules/runtime-routes.spec/` registers every module of the checkout with the real module factory and compares the routes and navigation ids of the registry with the snapshot, in both directions.
`current.spec.ts` registers the modules with the major flags off and `major.spec.ts` with them on, whatever flags the Jest run has, because a manifest decides its routes while its file loads.
Both fail for an `unresolved` note of a module, so a route or a navigation id that the generator cannot read never goes missing unnoticed.
To fix such a failure, write the route or the navigation entry as an object literal in the manifest, without a spread, an imported object or a function that changes it.
A value that changes in the next major version is written as `Shopware.Feature.isActive('<major flag>') ? <new> : <old>`.
A path cannot be decided that way on its own, so a check of the major flag decides between two sets of routes or children instead.
A route that a major flag decides is therefore written as a conditional expression in the manifest, not added by a function.

### Snippet keys

Plugin code translates a core text by its key, as in `this.$t('sw-order.detail.title')`, and passes a value for every placeholder of the text.
A plugin also overrides a core text with the same key in its own snippet files.
Both depend on the key, and plugin code also on the placeholders.

The snapshot reads the folders that `src/Administration/Snippet/SnippetFinder.php` loads for the Administration: `src/app/snippet`, `src/module/*/snippet` and `src/app/component/*/*/snippet`, each with the folders below it.
`SNIPPET_FOLDERS` in `scripts/public-api-source-files.ts` lists them, and `scripts/public-api-source-files.spec.ts` compares that list with the `SnippetFinder`.
The Administration has 73 of them: `src/app/snippet`, 71 modules and `sw-error-summary`.

```text
snippets sw-example
  source src/module/sw-example/snippet/en.json

keys
  sw-example.detail.messageSaveSuccess  {name}
  sw-example.list.columnName  [deprecated tag:v6.8.0]
  sw-example.list.productsCount  {count}  plural/2
  sw-example.list.steps  {page}  list
  sw-example.list.title
```

- The folder is named after the folder above `snippet`, and `src/app/snippet` is named `app`.
- Only the English snippets count, because the other languages translate the same keys.
  The server merges `en.json` and then `en-GB.json` into the snippets of `en-GB`, so a key of `en-GB.json` wins.
  6.7.0.0 shipped `en-GB.json` files only, so the snapshot of an older commit reads those.
- A key has its levels joined by dots, as plugin code writes it.
- The text itself is never listed, only its named and positional placeholders, sorted, and `plural/<forms>` when `|` splits it into more than one plural form.
  The generator reads the text with the message parser of vue-i18n, so a literal such as `{'@'}` is no placeholder.
- An array of texts, which plugin code reads with `$tm`, is marked `list` and has the placeholders of all its texts.
- A value that is no text, or a text that vue-i18n cannot parse, is a line under `notes`, `no-text <key>` or `invalid-text <key> <error>`, and the key is not listed.
  The Administration has none of these notes today.
- A key that two folders define is listed in both, as `global.sw-admin-menu.textShopwareAdmin` is in `app` and `sw-login`.
- Every snippet key is public API, because a key has no comment that could say `@private`.

JSON has no comments either, so a key gets its marker from the file `deprecated.json` in its folder:

```json
{
    "sw-example.list.columnName": "@deprecated tag:v6.8.0 - Use {@link sw-example.list.columnTitle} instead."
}
```

The value has the grammar of a marker in a comment, see "Markers".
The server does not load `deprecated.json`, because its name is no locale, and neither the snippet validation nor the ESLint rules for snippet files report it.

### Filters, directives and ACL privileges

Plugin code calls a core filter by its name, as in `Shopware.Filter.getByName('date')(value)`, and uses a core directive in its templates by its name, as in `v-tooltip`.
A plugin role names a core privilege as a dependency, as in `dependencies: ['order.viewer']`, and plugin code checks it with `this.acl.can('order.viewer')`.
None of them names the file that registers it.

The snapshot reads the calls of `Shopware.Filter.register`, `Shopware.Directive.register` and `addPrivilegeMappingEntry` in every script below `src/`, and groups them by the folder of the file that makes the call.
`src/app/filter` and `src/app/directive` hold every filter and every directive of the Administration today, and a module registers its privileges in its folder `acl`.
A folder is named after the folder above it, so `src/app/filter` and `src/app/directive` are both named `app`, and `src/module/sw-order/acl` is named `sw-order`.

```text
filters app
  source src/app/filter/date.filter.ts
  source src/app/filter/truncate.filter.ts

signatures
  date(value: string, options?: Intl.DateTimeFormatOptions = {}): string
  truncate(value?: string = '', length?: number = 75, stripHtml?: boolean = true, ellipsis?: string = '...'): any  [private]
```

```text
directives app
  source src/app/directive/tooltip.directive.ts

names
  tooltip
```

```text
acl sw-order
  source src/module/sw-order/acl/index.js

privileges
  order.deleter  category=permissions  parent=orders
    dependency  order.viewer
    privilege  order:delete
  orders.create_discounts  category=additional_permissions
    privilege  order:create:discount
```

- A filter is listed with the signature of the function it registers, when the call holds that function or the same file declares it.
  Otherwise the signature is `(...args: any[]): any`, and the report has the note `unresolved filters <value>`.
- A directive is listed by its name.
  What it does with its binding and its modifiers is not read.
- A privilege is a role of an entry, named `<key>.<role>` as `acl.can` and the dependencies of other roles name it, with the `category` and the `parent` of the entry.
  A `parent` that is `null` is left out.
- Below a privilege follow its `dependencies`, the roles that the role editor selects with it, and its `privileges`, what it grants, one line each, sorted and once each.
  `Shopware.Service('privileges').getPrivileges('media.viewer')` grants what that role grants with its dependencies, and is listed as `getPrivileges(media.viewer)`.
  A list that the role leaves out is empty.
- A `category` or `parent` that is no string literal, a spread in `roles`, `roles` that are no object literal, a role that is no object literal, and a list or an item of a list that is no array literal, string literal or `getPrivileges` call are notes, `unresolved privileges <value>`.
  The Administration has none of these notes today.
- A filter, a directive or a privilege that registers in one flag state only is marked like a member, as in `[from v6.8.0]`.
- The Administration has 13 filters, 7 directives and 171 privileges in 46 folders.

`@private` in the comment directly above the registration makes a filter or a directive private, and a `@deprecated` or `@bc-change` marker there is its marker.
That makes five filters private today, `currency`, `decode-idn-email`, `fileSize`, `truncate` and `unicodeUri`, and the directive `responsive`.
A privilege takes `@private` and its markers from the comment above its role in `roles`, and from the comment above its entry.
For the first call of a chain that is the comment above the statement, and for a later call the comment directly in front of its `.addPrivilegeMappingEntry(`.
A dependency or an item of `privileges` takes its markers from the comment above it in its list.
A privilege of a private module stays public API, because plugin code names it without the module.

`getPrivilegesForAdminPrivilegeKeys` of the privileges service resolves a role: its `privileges`, what its `getPrivileges` calls resolve to, and the privileges and names of its `dependencies` and theirs.
The role editor saves a role with what the roles it selects resolve to, and `acl.can` and the API check what the role saved.
When the role editor loads a role, it resolves its roles again and keeps every saved privilege that they no longer resolve to as a detailed privilege, so a role that was saved before a change keeps what it got.
A role saved later, and a plugin role that depends on a core role, get what the core role resolves to then.
The role editor also selects the dependencies of a role when a user selects the role, and keeps them selected while the role is.

### The Shopware object

The global `Shopware` object is `ShopwareInstance` in `src/core/shopware.ts`, an instance of `ShopwareClass`.
The snapshot has one unit for the object and one for every object below it, named as plugin code writes it.

```text
global Shopware  public  ts  instance
  registered src/core/shopware.ts
  source src/core/shopware.ts

properties
  Example: any
  Utils: any

methods
  Service(serviceName: SN): ServiceContainer[SN]

global Shopware.Example  public  ts  object
  registered src/core/shopware.ts
  source src/core/shopware.ts

methods
  getRegistry(): Map<string, unknown>  [private]
  register(name: string, example: unknown): boolean
```

- A unit lists what its object holds: a function is a method with the signature of its declaration, and every other value a property.
  An object below it is a property here and a unit of its own, so `Shopware.Utils.string` is the property `string` of `Shopware.Utils` and the unit `Shopware.Utils.string`.
- The header line names the unit, its visibility, the language of its source and its shape.
  `instance` is an instance of a class, `object` an object literal, and `class` a class that plugin code uses through its static members.
  `source` is the file that declares the object.
- The units end two objects below `Shopware`, so `Shopware.Utils.string.camelCase` is the deepest member.
  An object further down is a property without members.
- A function, and a class without static members, is no unit.
- A getter of `ShopwareClass` is a property, and what it returns is the unit below it.
  A function or getter that declares to return a class, as `static get instance(): Store` does, gives an instance of that class.
- A member that names what another file declares, as `register: ExampleFactory.register` does, has the signature of that declaration.
  It also has its `@private` tag and its markers, in addition to those in the comment above the member itself.

The generator reads the `Shopware` name in other sources too.
A service whose provider builds `new RepositoryFactory()` for `const RepositoryFactory = Shopware.Classes._private.RepositoryFactory`, or for a class it takes from `const { EntityHydrator } = Shopware.Data`, has the members of that class.

### Flag states

The snapshot covers two flag states: `current`, with the next major flag off, and `major`, with that flag and every flag that names it as its `major` in `feature.yaml` on.
A break behind the major flag would be invisible in a single state.

- The next major flag is the lowest version flag that is still off.
  Once every version flag is on, as between switching `v6.8.0.0` on and adding `v6.9.0.0`, it is the flag after the newest one, `v6.9.0.0`.
  No source checks that flag yet, so both states are the same.
- A version flag that is on by default, such as `v6.7.0.0`, is released, and so is every flag that names it as its `major`, because the PHP side switches that flag on with it.
  A check of a released flag is true in both states.
  The snapshot follows the default here: a merchant can still switch a toggleable flag off, and the snapshot does not cover the branch that then runs.
  The branch of `!feature.isActive('v6.7.0.0')` exists in no state, so deleting it is no change, and a component, service or store that is registered only there is not in the snapshot.
- A block inside a `v-if`, `v-else-if` or `v-else` branch that only one state renders exists in that state only.
  The report marks it `[until v6.8.0]` or `[from v6.8.0]`.
  The marker names the release, so it stays readable in old commits.
- Only `feature.isActive('<flag>')` with `!`, `&&` and `||` is evaluated, in both spellings of a flag, `v6.8.0.0` and `V6_8_0_0`.
  Any other condition can be true in both states.
- A component that is registered inside `if (!Shopware.Feature.isActive('v6.8.0.0'))` exists in the current state only.
  Its report marks the `component` line and its blocks `[until v6.8.0]`.
  The same holds for a service or a store and its members.

### Visibility

Everything without `@private` is public.
A component is private when the comment directly above its `export default`, above the `export { default } from './….vue'` that re-exports its `.vue` file, or directly above its registration, has an `@private` tag.
A `@deprecated` or `@bc-change` marker in one of these comments is the marker of the component, and its report shows it on the `component` line.
When the component goes away, a `@deprecated` marker announces the removal of the position identifiers and data sets it offered too.
A file header comment is no marker of the component.
A private component stays in the snapshot, and its report marks every line `[private]`.
A position identifier and a data set are the exception.
An extension that uses one cannot see whether the component behind it is `@private`, so both are public API in every component.
Their lines in the report of a private component are marked `[public]`, and the break check reports a change to them like one in a public component.
A key inside a `@private` data object is private too.
A service is private when the comment directly above its class, above the function that returns its object, or above the constant that holds that object has an `@private` tag.
The comment above an `export default` of that class, function or constant below it counts too.
A `@deprecated` or `@bc-change` marker in the same comment is the marker of the service.
A store is private when the comment directly above the constant that holds it has an `@private` tag, as in `const exampleStore = Shopware.Store.register(...)`, or the comment above the `export default` of that constant.
The tag on the exported type of a store says nothing about the store.
An object of the `Shopware` object is private when the member that holds it is private, when an object above it is, or when one of the comments that make a service private has the tag.
A member that holds an object that is private by its own comment is private too.
A member of a private object that holds an object below it stays as it is, because that object is only private through the one above.
A comment speaks for a value when it stands directly above the declaration that holds the value: the class or the function itself, a `const`, a property of an object literal or a field of a class.
The comment above the class or the object literal around such a member says nothing about the value, and neither does the comment above a list of exports such as `export { a, b }`.
A getter hands out what it returns, so the comment above it is about reading the getter: `Shopware.Store` is public although `Store.instance` is `@private`.
The report of a private object says where that comes from: `visibility-source export` is its own comment, on its class, its declaration or the member that holds it, and `visibility-source parent` the object above it, which applies only when the object has no such comment.
A private class can make single members public with a `@public` tag in the comment of the member.
The object is public then, and every member without the tag stays private.
`Shopware.Application` is such an object: `getContainer`, `addServiceProvider` and `addServiceProviderDecorator` are public, because plugins cannot avoid them.
`useContext` carries `@public` for the same reason, because it returns the object behind `Shopware.Context`.

### Syntax only

The generator parses every file with the TypeScript parser and builds no type-checked program.
It follows a name itself: an import or a re-export inside `src/`, a `const`, a destructuring, `object.member`, and a function down to the object it returns.
A run therefore takes about three seconds, and the break check reads a commit from git without a checkout and without installed packages.

What only the type checker knows is missing from the snapshot:

- A member without a written type is `any`.
  In November 2026 that was 50% of the public properties, 54% of the return types and 69% of the parameters of the services, the stores and the `Shopware` object, where 77 of 136 services are JavaScript.
- A value from a package is a property without a signature, so `Shopware.Utils.debounce` and `Shopware.Utils.object.cloneDeep` are `any`.
- The type parameters of a method are not printed, so `get(id: Id): PiniaRootState[Id]` does not say what `Id` extends.
- A type is compared as text, so a change inside a type that a signature only names goes unseen.

For such a member the check notices that the name is gone and misses a changed signature.
Whether the `.d.ts` contracts can be built from the syntax alone is open.

### Not covered yet

- A core `Component.override` adds no entry of its own, and the report does not say which blocks come from one.
- A component that keeps its blocks in a `.vue` file cannot be extended, and cannot be overridden with a Twig template.
- A native component declares its members in `<script setup>`, which is not read yet.
  Its report has the note `unresolved options` instead.
- A mixin has no unit of its own, so a member that a mixin loses is not reported.
- A position identifier or a data set id that gets its value at runtime is not listed.
- `index.json` lists no position identifier with a runtime value.
- A changed `path` of a data set shows in the report and is no finding.
- The routes that `src/app/route/index.js` registers without a module are not listed, and neither are the modules of the Storefront plugin and the routes that an app adds at runtime.
- What a function does to a route besides returning it is not read, and `runtime-routes.spec/` fails for its note.
- A changed `privilege`, `parentPath`, `redirect` or `alias` of a route shows in the report and is no finding.
  The same holds for the `path`, the `parent` and the `privilege` of a navigation entry.
- `@bc-change` has no kind that announces `route_parent_changed`, `route_param_missing` or `route_param_required`.
- A filter that moves to another folder and changes its signature in the same change is not compared, because the rules for parameters and return types only compare a member with itself in the same unit.
- A new `@deprecated` above a dependency or an item of `privileges` is no finding.
- The privileges that the Storefront bundle registers for `sw-theme-manager`, and those that apps add at runtime through `addPrivilegeMappingEntries`, are not listed.
- The snippets that the Storefront bundle and plugins add to the Administration are not listed.
- A text that changes and keeps its placeholders and plural forms is no finding, and neither is a key that only another language loses.
- `deprecated.json` takes `@deprecated` only, so a new placeholder cannot be announced for the same key.
  `sw-deprecation-rules/valid-api-markers` does not check it, the generator does.
- The members of a core `Component.override` are missing.
- The keys of `data()` have no types.
- A decorator or a middleware that core adds to a service changes its members at runtime and is not read.
- The functions that every built plugin bundle calls, such as `overrideComponentSetup`, are private in the snapshot.
  A change to them is no break yet.
- A member that an instance of the `Shopware` object inherits from a parent class is listed, but it has no unit below it.
- The types of a service are those the source writes, so an inferred type is `any`.
- A state property whose type is an imported interface, and a value without a written type, are `any`.
- No spec compares the services and the stores with the container and with Pinia at runtime, as `option-members.spec/runtime.spec.ts` does for the options of a component.
- The `.d.ts` contracts are not generated yet.
  They arrive together with the entry points `current.d.ts` and `major.d.ts`, so they can be type-checked from the start.
  Until then, the fixture views `block-contract` and `member-contract` are on the expected-fail list.

The generator stops with an error when it cannot read something:

- a block in a template that no registered component or core override uses
- a block or `{% parent %}` tag in a place the HTML parser cannot see
- a registration or override whose component name, import or index it cannot read
- a component name that is registered twice
- an extend chain that names an unregistered component, loops, or has a child with blocks below a parent without a Twig template
- a core override of an unregistered component, or one that is registered in one flag state only
- a service registration whose name is no string literal, outside `src/app/init-pre/api-services.init.ts` and `src/core/factory/service.factory.ts`, which pass a service on under a name they get at runtime
- a file below `src/core/service/api/` whose default export is no class with a literal `this.name`, or an `index.ts` there that loads the files with another glob
- a service name that two registrations give to two different objects
- a store registration without a literal id, outside `src/app/store/index.ts`, which implements `register`
- a store id that is registered twice
- a module registration without a literal id, or with a manifest that is no object literal of the same file
- a module id that is registered twice
- a snippet file that is no valid JSON, which the server would skip
- a snippet key that two folders define with different placeholders or plural forms, because the server merges all folders in an order that no file decides
- a `deprecated.json` that is no object, gives a key no valid marker, or marks a key that its folder does not define
- two snippet folders with the same name
- a filter or a directive registration without a literal name, and a filter or a directive name that is registered twice
- a privilege entry that is no object literal with a literal `key`, outside `src/app/service/privileges.service.ts`, which passes on the entries that apps send at runtime
- two folders of filters, of directives or of privileges with the same name
- a `src/core/shopware.ts` that no longer exports `ShopwareInstance` as an instance of a class

## Markers

A marker is a comment on the element it announces a change for.
`@deprecated` is for an element that is removed or replaced, so plugins can migrate now.
`@bc-change` is for a planned change to an element that stays.
It is a tag of its own because the extension ESLint preset reports every use of a `@deprecated` element as an error, and here plugins have nothing to migrate to.

```text
@deprecated tag:vX.Y.Z - <text>
@bc-change <Kind> version:vX.Y.Z [<key>:<value> ...]
  <text>
```

```js
/**
 * @bc-change ParameterRemoval version:v6.8.0 parameter:itemIndex
 *   The template stops passing the index. Use this.lineItems.indexOf(item).
 */
onDeleteItem(item, itemIndex) {
```

```twig
{# @bc-change BlockMoved version:v6.8.0 parent:sw_order_detail_state_card_state_select #}
{% block sw_order_detail_state_card_state_history_text %}
```

- A tag counts when it starts a line of a JSDoc comment, a line comment, a Twig comment or an HTML comment.
  A mention inside a sentence is not a marker.
- No punctuation follows the tag name, so `@deprecated:` and `@deprecated,` are reported.
- The version has three parts, as in `coding-guidelines/core/backward-compatibility.md`.
- A value ends at the next space, so it contains none.
  Write a type without spaces, as in `type:string|null`.
- The text of a `@deprecated` is required and follows the version after `- ` on the same line.
- The text of a `@bc-change` starts on the line after the marker.

| Kind | Announces | Keys |
|---|---|---|
| `ParameterRemoval` | A method loses a parameter | `parameter` |
| `NewRequiredParameter` | A method gets a required parameter, or an optional one becomes required | `parameter` |
| `ParameterDefaultValueChange` | The default value of a parameter changes | `parameter`, `default` |
| `ReturnTypeNarrowing` | A method or computed property returns a narrower type | `type` |
| `ReturnTypeWidening` | A method or computed property returns a wider type | `type` |
| `BecomesPrivate` | A public element becomes `@private` | none |
| `BlockMoved` | A block moves under another parent block | `parent` |
| `ScopeVariableRemoval` | A block loses a template variable from a `v-for` or a slot | `variable` |
| `PropBecomesRequired` | An optional prop becomes required | none |
| `PropDefaultValueChange` | The default value of a prop changes | `default` |
| `EmitPayloadChange` | The payload of an event changes | none |
| `RouteParentChange` | A route moves under another parent route, or to the top level | `parent` |
| `RegistryGroupChange` | An ACL privilege moves to another category, which `group` names | `group` |

The first five kinds have the names of the PHP attributes in `src/Core/Framework/Deprecation/BCChange/`.
Their keys are shorter than the PHP arguments, for example `parameter` for `parameterName` and `type` for `newType`.
`BecomesPrivate` is what PHP calls `BecomesInternal`.
`@deprecated tag:vX.Y.Z - Will be private` counts as `@bc-change BecomesPrivate version:vX.Y.Z`, because the Administration used that spelling before the marker existed.
The other kinds exist only in the Administration.
The break check does not use `EmitPayloadChange` and `RouteParentChange` yet, and uses `RegistryGroupChange` for the category of a privilege only.
They can still change until it uses them.

`eslint-rules/deprecation-rules/utils/api-markers.ts` holds the grammar and the kinds.
The ESLint rule `sw-deprecation-rules/valid-api-markers` uses it and reports, in `.js`, `.ts`, `.vue` and `.html.twig` files:

- a typo in the tag name one edit away, such as `@bc-chnage` or `@deprecate`
- a missing or malformed version
- an unknown kind
- a missing key, or a key the kind does not take
- a version that is released already, compared with `SHOPWARE_FALLBACK_VERSION` in `src/Core/Kernel.php`
- an `@experimental` that is not `@experimental stableVersion:vX.Y.Z` with an optional `feature:<NAME>` in ALL_CAPS

Without the rule such a comment would stay a plain comment, and the change would surface as an unannounced break in the major.
`@experimental` is no marker of the public API, the rule only checks it because the PHP test no longer does.

The PHP test `AnnotationTagTest` skips the `.js`, `.ts` and `.html.twig` files below `src/` and `test/`, so each of them has one validator.
It still checks the other files of the Administration, such as `.scss` files and scripts outside the lint run, with its own grammar.
A change to the `@deprecated` grammar has to be made in both places.

The rule checks the format and the version only.
The break check reads the markers of a block and decides with them whether a change is announced, see "Break check".
Nothing reports a marker on an element its kind does not fit.

## Break check

The break check compares the snapshot of a base commit with that of a head commit and reports what changed for plugins.
It generates both snapshots with the generator of the checkout and the major flags of the head commit, and it ignores the committed files.

```bash
composer admin:check-public-api -- [--github] [--report-only] [--json <file>] [--details <url>] <base> <head>
```

The command prints the summary and fails when the change has unannounced breaks.
The `Fix:` line of a break names its change pattern, which [the coding guidelines](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#change-patterns) explain.
`CHANGE_PATTERNS` in `break-check/rules/texts.ts` lists the patterns, and its spec checks that the guidelines have a heading for each.
`--github` adds a GitHub annotation per break on its line in the head commit and writes the summary to the job summary in `GITHUB_STEP_SUMMARY`.
`--report-only` keeps the exit code at 0 when the change has breaks and turns the annotations into warnings.
`--json` also writes the report that the compare page reads.
`--details` prints a link to the page that shows the findings, below the summary and in the job summary, when the change has findings.
A commit the check cannot read still fails the command.

The job `public-api-break-check` in `.github/workflows/admin.yml` runs the check with `--github` on every pull request, between the merge commit and its first parent.
It fails the pull request on an unannounced break, and `admin-check` waits for it.
Its output links the compare page: the stored report of the pull request when it targets trunk, and a comparison of the two commits in the browser otherwise.
On pull requests into trunk, the pipeline also stores the report and links it from the commit status "Public API", see `scripts/generate-public-api/README.md`.

A commit can hold templates that no component uses.
The generator rejects those for the committed snapshot, and the check leaves them out, because it prints no snapshot.

### Rules for blocks

`break-check/rules/block-rules.ts` holds one rule per kind of change.
A rule compares the blocks of one component in one flag state, and its text says what an override of the block notices.

| Rule | Group | Reported when | An override notices |
|---|---|---|---|
| `block_missing` | Break | A block is gone | It replaces nothing and renders nothing |
| `block_moved_parent` | Break | A block left a block that still exists, or entered one that existed before | Overrides of that block without `{% parent %}` render without it or drop it |
| `element_crosses_block` | Break | A new element crossing | Replacing either block leaves a tag without its partner |
| `if_chain_crosses_block` | Break | A new `v-if` crossing | Replacing the first block leaves a `v-else` without its `v-if` |
| `block_if_context_lost` | Break | A block lost `[after v-if]`, and its content continued the chain | An override that starts with `v-else-if` or `v-else`, as the content of the block did, no longer compiles |
| `block_scope_missing` | Break | A block lost a variable | An override that uses the variable fails at render time |
| `block_added` | Addition | A new block | Nothing, plugins can rely on it from now on |
| `block_if_neighbour_lost` | Info | A block lost `[after v-if]`, and its content did not continue the chain | Nothing, unless it starts with `v-else-if` or `v-else` on its own |
| `block_if_chain_changed` | Info | The conditions of the chain before a block changed | Its `v-else` may render under another condition |
| `block_scope_source_changed` | Info | A variable comes from another `v-for` expression or slot | The variable may hold another value |
| `crossing_resolved` | Info | A crossing is gone | Nothing |

- A block that only got a new block around it did not move, and neither did one whose parent is gone: every existing override renders as before.
  The blocks inside a moved block are not reported.
- A crossing that the base commit has already is no finding.
- A block continues a chain when its content starts with the `v-else-if` or `v-else` of that chain.
  Plugins copy that into their override, so losing the chain breaks them.
  Most blocks with `[after v-if]` only stand behind a conditional element, and an override has no reason to continue that chain.
  In the history of the Administration this second case is far more common, and reporting it as a break would mostly raise false alarms.
- `block_if_chain_changed` and `block_scope_source_changed` compare text.
  A changed condition can be the same condition under a new name, so they never fail the check.
- A removed block with exactly one new block under the same parent gets a `Possible rename`.
- Only components that both commits register are compared, in the flag states both register them in.
  A component that comes or goes is not reported yet, and neither is a component that becomes `@private`.
  Its position identifiers and data sets are the exception, because an extension uses them without the component.

### Rules for members

`break-check/rules/member-rules.ts` builds one rule per kind of member for a member that is gone and one for a new member, from the table of kinds in `model/members.ts`.
The rules below those are about what only one kind has.

| Rule | Group | Reported when | A plugin notices |
|---|---|---|---|
| `<kind>_missing` | Break | A mixin, injection, provided value, prop, event, slot, data key, computed property, method or template ref is gone, or a member of a service or a store | Its override reads `undefined`, or `$super` throws |
| `position_missing`, `dataset_missing` | Break | A position identifier or a data set is gone | What it adds there is no longer rendered, or it receives no data |
| `<kind>_added` | Addition | A new member, except a ref | Nothing, plugins can rely on it from now on |
| `prop_now_required` | Break | An optional prop became required | Templates that do not pass it fail prop validation |
| `param_missing` | Break | A method lost a parameter | Overrides that read the parameter get `undefined`, and the parameters behind it receive the wrong values |
| `param_now_required` | Break | A new parameter without a default behind the existing ones, or a parameter that lost its default | Calls with the old arguments leave it `undefined` |
| `param_added` | Addition | A new optional or rest parameter behind the existing ones | `$super` calls with explicit arguments do not pass it on |
| `method_signature_changed` | Break | A method starts or stops returning a promise, its parameters changed their order, or a new parameter stands in front of an existing one | The return value is a Promise, or values arrive in the wrong place |
| `method_param_renamed` | Info | A parameter has another name at the same position | Nothing |
| `ref_target_changed` | Break | A ref sits on another tag, or moved into or out of a `v-for` | Methods it calls on the ref are gone |
| `position_kind_changed` | Break | A position identifier no longer sits on a kind of element that renders at the id, for example after a move from tabs to a card | What it adds for that kind is no longer rendered |
| `type_changed` | Break | The declared type of a prop, a property or a state property changed | Values it passes or reads may no longer fit |
| `return_type_changed` | Break | The declared type of a computed property or a getter, or the return type of a method or an action changed | Code that uses the value may no longer fit |
| `type_widened` | Info | An untyped member got a type, a typed one lost it, or a prop got a `PropType` on the constructors it had | Nothing |
| `prop_default_changed` | Break | An optional prop lost its default, or its default value changed | Templates that do not pass it get `undefined` or another value |
| `param_default_changed` | Break | An optional parameter lost its default, or its default value changed | Calls that do not pass it get `undefined` or another value |
| `visibility_became_private` | Break | A member of the options object became `@private` | Its code may change in any release |
| `deprecation_added`, `bc_change_added` | Info | A member got a new marker | Nothing yet, the upgrade notes should name it |

- Parameters are matched by name, and a destructured one by its pattern, because a caller passes them by position.
  A finding names a destructured parameter by its pattern too, for example `method:load/param:{id}`, which a marker writes as `parameter:{id}`.
  A parameter that keeps its name but stands at another position receives the value meant for another one.
  A parameter with a new name at the same position is a rename, and calls pass it the same value.
  A method that is no function in the source, such as an imported one, has no parameters to compare.
- `type_changed` and `return_type_changed` compare the text of the declaration.
  Whether another type still fits needs the type checker, so every other text fails the check until a reviewer has checked it.
  A method with two declared return types is compared by `return_type_changed` only, also when one of them is a `Promise`.
- A method starts or stops returning a promise only when the source shows it on both sides.
  `return this.httpClient.get(...)` that gains a `.then()` or becomes `async` is no finding, because the call may already return a promise.
- A `PropType` on the constructors a prop had is `type_widened`, because Vue checks a value against the same constructors as before.
  Another constructor or another `PropType` is `type_changed`.
- The defaults compare the text of the value, also when it names a `const` of the same file.
  A factory has no value to compare, so only a factory that goes away is reported.
- A nested data key follows its object.
  An object that comes or goes is reported once, without its keys, and a key that goes away is announced by a marker on an object around it too.
- An extend child is compared with the members it inherits along its extend chain.
  An override that the child drops is no change, and a member that the parent loses is reported once, on the parent.
  A method that only returns `this.$super()` of itself also returns a promise when the method it overrides does.
  A data key of the child replaces the whole object it inherits under that key.
- A removed member with exactly one new member of the same kind that differs in the name only gets a `Possible rename`.
- A removed member has no line in the head commit.
  The finding points to the option that held it, and for a slot or a ref to the closest block around it that is left.
- `position_kind_changed` compares the kinds of "Position identifiers and data sets", so a migration from `sw-tabs` to `mt-tabs` or from `sw-card` to `mt-card` is no finding.
  A position identifier that only gains a kind is no finding either, and neither is one that leaves an `attribute` element.
- A data set that another method publishes is the same data set, and a removed one points to the start of the script.
- A position identifier or a data set that moves to another component is neither gone nor new, see "Position identifiers and data sets".
- The id of a member is `<kind>:<name>`, with the kinds `mixin`, `inject`, `provide`, `prop`, `emit`, `slot`, `data`, `computed`, `state`, `getter`, `property`, `method`, `action`, `position`, `dataset` and `ref`.
  A nested data key is named by its path, `data:pagination.limit`, and a parameter below its method, `method:onDeleteItem/param:itemIndex`.
- The arguments of an event and the props of a slot are not compared yet.
- The break check does not validate markers yet: a `@bc-change` that names a parameter the method does not have is reported as `bc_change_added`.

### Rules for services, stores and the Shopware object

The rules for members apply to the members of a service, of a store and of an object of the `Shopware` object too.
A service and an object of the `Shopware` object have the kinds `property` and `method`, and a store the kinds `state`, `getter` and `action`.
Every rule for the parameters, the result and the return type of a method also runs on an action, and its text names the action.
A finding says how plugin code reaches the member, `Shopware.Service('<name>').<member>`, `Shopware.Store.get('<id>').<member>` or the path of the object such as `Shopware.Utils.string.<member>`, where a finding about a component names `$super`.
`break-check/plugin-use.ts` holds these wordings.

`break-check/unit-changes.ts` reports a service, a store or an object of the `Shopware` object as a whole:

| Rule | Group | Reported when | A plugin notices |
|---|---|---|---|
| `service_missing`, `store_missing` | Break | A service or a store is gone, in both flag states or in one | `Shopware.Service('<name>')` returns `undefined`, and `Shopware.Store.get('<id>')` throws |
| `service_added`, `store_added` | Addition | A new service or store | Nothing, plugins can rely on it from now on |
| `visibility_became_private` | Break | A public service or store became `@private` | Its code may change in any release |
| `global_missing` | Break | The object above still holds the member, but the snapshot can no longer read the object behind it | A change to a member of that object passes the check unnoticed |
| `global_added` | Addition | The snapshot can read the object behind a member from now on | Nothing, plugins can rely on its members from now on |

- A `@deprecated` marker on the unit announces its removal, and `@bc-change BecomesPrivate` announces `visibility_became_private`.
- A service or a store that is private in the base commit, and a new private one, are listed as `Private`.
- A removed unit has no line in the head commit, so its finding has none.
  The finding about a removed member points to the class or object literal of a service, and to the option or the function of a store.
- A service is compared with the members it inherits from its parent classes.
  A change that several services share through a class is reported once, on the class closest to the root of the chain, as in `class:ApiService/property:httpClient`, and the finding lists the services under `Also affects`.
  Its text names the services as `<instance of ApiService>`.
  A change that only one service has stays on the service, and so does a change to a service that overrides the member.
  A class has no entry in the snapshot. Two classes of one name report nothing, and their services keep their own findings.
- A getter that becomes a state property, or the reverse, is a member that is gone and a new one.
- An object of the `Shopware` object comes, goes and becomes private with the member that holds it, and that member reports it.
  One that is gone is `property_missing` on the object above it, a new one is `property_added` there, and one that becomes private is `visibility_became_private` on the member that holds it.
  The object is reported as a whole only when both commits have that member as public API of a public object.
  An object that becomes private takes the objects below it along, so it is one finding, as an object that is gone is.
  That is the case when the snapshot can no longer read the object, for example after `string: Object.assign({}, { ... })`, so its members would drop out of the check.
  The members of an object are compared when both commits have the object.
- A member of a private class that loses its `@public` tag is `visibility_became_private`.
- The id of a unit is `service:<name>`, `store:<id>` or `global:<path>`, and a member stands below it, as in `service:acl/method:can`, `store:notification/action:createNotification` and `global:Shopware.Component/method:register`.
- A marker that a service or a store gets is not reported yet, while one on a member is `deprecation_added` or `bc_change_added`.

### Rules for modules and routes

A module is reported as a whole like a service or a store, with `module_missing`, `module_added` and `visibility_became_private`.
Plugin code names a route and a navigation id without the module, so the break check looks for both in all modules.

| Rule | Group | Reported when | A plugin notices |
|---|---|---|---|
| `route_missing` | Break | No module has a public route of that name any more | `$router.push({ name })`, a link or a `parentPath` with that name finds no route |
| `route_added` | Addition | A new route | Nothing, plugins can rely on it from now on |
| `route_parent_changed` | Break | A top-level route became a child, or a child a top-level route | A `routeMiddleware` only gets top-level routes, and a child renders inside its parent |
| `route_param_missing` | Break | The path of a route lost a parameter, also by a rename | The value plugin code passes for it is ignored |
| `route_param_required` | Break | The path of a route requires a parameter that is new, or that lost its `?` or `*` | `$router.push({ name })` without it fails with "Missing required param" |
| `route_path_changed` | Info | The path changed, and no parameter got lost or newly required | Links and bookmarks with the old path no longer open the route |
| `route_component_changed` | Info | The route renders another component | Overrides of the old component no longer apply to the page |
| `navigation_missing` | Break | No module has a public navigation entry with that id any more | Its own entries with that `parent` lose their place in the main menu |
| `navigation_added` | Addition | A new navigation id | Nothing, plugins can rely on it from now on |

- A route or a navigation entry that moves to another module is no finding, and it is compared with what it is there.
  That also holds for a private module, because its routes and navigation entries stay public API.
- A module that is private in the base commit, and a new private one, are listed as `Private`.
  Their routes and navigation entries are reported like those of a public module.
- A route or a navigation entry that is `@private` itself is listed as `Private`, and one that becomes `@private` is `visibility_became_private`.
- A module that is gone reports `module_missing` and every route and navigation entry it took with it.
  A `@deprecated` marker on the module announces all of them.
- A route that is gone takes the routes below it along, and a `@deprecated` marker on it announces theirs too.
- The path of a child builds on the path of its parent, so a change to the path is reported once, on the route that makes it.
  A route below it reports only what it changes beyond that, such as a parameter of its own.
- The name of a child builds on the name of its parent too, so a route that moves between the top level and a child usually gets another name and reports `route_missing` and `route_added`.
  `route_parent_changed` only sees a route that keeps its name on the way, for example a child `base` of `detail` that becomes the top-level route `'detail.base'`.
- A removed route or navigation entry points to the registration of the module.
- The id of a module is `module:<id>`, and a route or a navigation entry stands below it, as in `module:sw-order/route:sw.order.detail` and `module:sw-order/navigation:sw-order`.

### Rules for snippet keys

Plugin code names a snippet key without its folder, so the break check looks for a key in all folders, as it does for a route in all modules.
A folder that comes or goes is no finding of its own.

| Rule | Group | Reported when | A plugin notices |
|---|---|---|---|
| `snippet_missing` | Break | No folder has the key any more | `$t` shows the key instead of a text |
| `snippet_added` | Addition | A new key | Nothing, plugins can rely on it from now on |
| `snippet_param_added` | Break | The English text has a placeholder it did not have | Plugin code passes no value for it, and the text has a gap |
| `snippet_param_missing` | Info | The English text lost a placeholder | A plugin text that overrides the key and uses the placeholder shows nothing for it |
| `snippet_list_changed` | Break | A text became a list of texts, or a list a text | `$t` shows the key of a list, and `$tm` returns a text instead of a list |
| `snippet_plural_forms_changed` | Info | The text has another number of plural forms | A count can select another form, a caller without a count gets the first form, and a plugin text that overrides the key has other forms |

- `{count}` and `{n}` are no new placeholder in a text that had plural forms before, because `$t` fills them with the plural count that its callers pass.
- A key that moves to another folder is no finding, and it is compared with what it is there.
- A `@deprecated` marker in `deprecated.json` announces `snippet_missing`.
  Callers cannot know a new placeholder, so the fix of `snippet_param_added` keeps the old key with its text and adds the new text under a new key.
- A removed key points to the first English file of its folder in the head commit.
- The id of a folder is `snippets:<name>`, and a key stands below it, as in `snippets:sw-order/snippet:sw-order.detail.title`.

### Rules for filters, directives and privileges

Plugin code names a filter, a directive and a privilege without its folder, so the break check looks for each of them in all folders of its kind, as it does for a snippet key.
A folder that comes or goes is no finding of its own.

| Rule | Group | Reported when | A plugin notices |
|---|---|---|---|
| `filter_missing` | Break | No folder registers the filter any more | `Shopware.Filter.getByName` returns `undefined`, and calling it throws |
| `filter_added` | Addition | A new filter | Nothing, plugins can rely on it from now on |
| `directive_missing` | Break | No folder registers the directive any more | Vue cannot resolve the directive in a plugin template, so it does nothing there |
| `directive_added` | Addition | A new directive | Nothing, plugins can rely on it from now on |
| `privilege_missing` | Break | No entry has the role any more | A plugin role that depends on it no longer gets its privileges, and the role editor no longer offers it |
| `privilege_added` | Addition | A new role | Nothing, plugins can rely on it from now on |
| `privilege_parent_changed` | Info | The entry of the privilege has another `parent` | The role editor lists the privilege under another parent |
| `privilege_category_changed` | Break | The entry of the privilege has another `category` | A plugin entry with the same key and the old category no longer extends it, so the privileges it adds to the role are not granted |
| `privilege_dependency_missing` | Break | The role lost a dependency that it no longer resolves to | A role saved from now on, and a plugin role that depends on the privilege, no longer get the dependency and what it grants |
| `privilege_grant_missing` | Break | The role lost an item of `privileges` that it no longer resolves to | A role saved from now on, and a plugin role that depends on the privilege, lack it |
| `privilege_dependency_indirect`, `privilege_grant_indirect` | Info | The role lost a dependency or an item of `privileges`, but still resolves to it through its other items | Nothing, the role resolves to the same privileges |
| `privilege_dependency_added`, `privilege_grant_added` | Info | The role has a new dependency or a new item of `privileges` | Nothing, a role saved from now on gets more rights |

- A filter has the rules of a method for its parameters and its return type, such as `param_missing` and `return_type_changed`.
- The privileges service merges a plugin entry into the entry of core with the same `category` and `key`.
  An entry with the old category stays an entry of its own, and the service finds the role of core first, so the privileges the plugin adds are lost.
  The `parent` only decides where the role editor lists the privilege, and the service ignores it, so `privilege_parent_changed` fails no check.
- A `category` that the snapshot cannot read is a note of the folder, and `privilege_category_changed` does not compare it.
- A category changes without a break only in the major: keep the entry in the old category while the major flag is off, mark that entry `@bc-change RegistryGroupChange` with the next major as `version` and the new category as `group`, and register it in the new category only with the flag on.
  The marker counts from the current state, so it sits on the entry that the flag keeps.
- A dependency or an item of `privileges` that a role no longer lists is compared with what the role resolves to at the head, through the roles of all ACL folders, as `_getPrivilegesWithDependencies` resolves it.
  That visits every role once, the dependencies before the privileges in the order of the source, and adds the name of a role only when it reaches the role through dependencies alone.
  A role that registers in several places is resolved with the items of all of them.
  A privilege that moves into a role it depends on, a dependency that another dependency selects, and a `getPrivileges` call and the privileges it resolves to that replace each other are no break.
  A `getPrivileges` call still counts as resolved when the role resolves to every privilege that its role resolved to at the base commit.
- The lists of a role are compared with the items of all places of the role.
  The finding names the item below the privilege, as in `acl:sw-product/privilege:product.editor/grant:product_media:create` and `acl:sw-product/privilege:product.creator/dependency:product.editor`.
- A filter, a directive or a privilege that becomes `@private` is `visibility_became_private`, and one that is `@private` itself is listed as `Private`.
- A filter, a directive or a privilege that moves to another folder is no finding.
- A removed filter, directive or privilege points to the first registration of its folder in the head commit when one file registers into that folder.
  In a folder with several files that could be another file than the one that held it, so the finding has no line then.
- The id of a folder is `filters:<name>`, `directives:<name>` or `acl:<name>`, and a member stands below it, as in `filters:app/filter:date`, `directives:app/directive:tooltip` and `acl:sw-order/privilege:order.viewer`.

### Groups

The rule of a finding names the change, and its group says what the change counts as.

| Group | Meaning |
|---|---|
| `Break` | An unannounced break. Only this group fails the check |
| `Addition` | New public API |
| `Allowed` | A change that a marker on the block or the member announced |
| `Private` | A change to a component, service, store, module or object of the `Shopware` object that is private in the base commit, or to a private member of a public one |
| `Info` | A change that a reviewer may want to look at |

A marker announces a change when it sits in the Twig comments directly before the `{% block %}` tag, in the comment directly above the member, for a privilege also above its entry, for an item of a role above the item, or for a snippet key in `deprecated.json`:

| Marker | Announces | Rule of the finding |
|---|---|---|
| `@deprecated tag:vX.Y.Z` | `block_missing`, `<kind>_missing` | `deprecated_removal` |
| `@deprecated tag:vX.Y.Z` for the key in `deprecated.json` | `snippet_missing` | `deprecated_removal` |
| `@deprecated tag:vX.Y.Z` above a dependency or an item of `privileges` of a role | `privilege_dependency_missing`, `privilege_grant_missing` | `deprecated_removal` |
| `@deprecated tag:vX.Y.Z` on a block, for the blocks inside it and for a slot or a ref inside it in every place | `block_missing`, `slot_missing`, `ref_missing` | `deprecated_removal` |
| `@bc-change BlockMoved` with the new `parent` | `block_moved_parent` | `announced_change` |
| `@bc-change ScopeVariableRemoval` with the `variable` | `block_scope_missing` | `announced_change` |
| `@bc-change ParameterRemoval` with the `parameter`, on the method | `param_missing` | `announced_change` |
| `@bc-change NewRequiredParameter` with the `parameter`, on the method | `param_now_required` | `announced_change` |
| `@bc-change PropBecomesRequired`, on the prop | `prop_now_required` | `announced_change` |
| `@bc-change PropDefaultValueChange` with the new `default` without spaces, `undefined` for a removed one, on the prop | `prop_default_changed` | `announced_change` |
| `@bc-change ParameterDefaultValueChange` with the `parameter` and the new `default`, on the method | `param_default_changed` | `announced_change` |
| `@bc-change BecomesPrivate`, on the member | `visibility_became_private` | `announced_change` |
| `@bc-change ReturnTypeNarrowing` or `ReturnTypeWidening` with the new `type` without spaces, on the method or computed property | `return_type_changed` | `announced_change` |
| `@bc-change RegistryGroupChange` with the new category as `group`, on the entry or the role of a privilege | `privilege_category_changed` | `announced_change` |

The marker counts from the version it names on.
A change that happens in the major state only counts as announced when the marker names that major, also when the marker comes with the same pull request.
Any other change counts as announced only when the base commit has the marker already.
The command takes the version the base branch releases next from the major flag: `v6.8.0.0` gives `6.7`.

An extend child inherits the blocks of its parent, so a change to the parent shows up in the child too.
It is reported once, on the parent, and the finding lists the children under `Also affects`.
The services of a class are reported the same way, see "Rules for services".
A public child of a private parent keeps its own finding, because the change is a break for the child only.
For the same reason a private service keeps its own finding apart from the one of its public class.
A component that becomes `@private` with the change was public API until then, so its findings keep their group.

A break made on purpose needs an entry in `public-api-accepted-breaks.json` beside `public-api/`, which has a code owner:

```json
[
    {
        "rule": "block_missing",
        "element": "component:sw-example-card/block:sw_example_card_title",
        "reason": "The card is rebuilt for the new navigation, agreed in https://github.com/shopware/shopware/discussions/1"
    }
]
```

Only the entries a change adds accept its breaks, so an old entry never accepts a later break.
The check lists an accepted break under `Allowed`, with its reason after `Accepted:`.
An added entry that names no break of the change fails the check, as does an entry without one of the three keys.
The compare page only applies the entries when it shows a stored report, not when it compares in the browser.

### Summary

`classifyChanges` in `break-check/break-check.ts` returns the findings as data, and `printFindings` in `break-check/print-findings.ts` prints them as the summary of the break check.
A finding has a group, a rule such as `block_moved_parent`, the id of its element, the flag states it applies to, an explanation, and optionally a fix, a possible rename, the extend children or services it also affects and the location in the head commit.

```text
Public API check failed: 1 unannounced break.

Break (1)
  block_moved_parent  component:sw-example-card/block:sw_example_card_title  current, major
    The block moved from sw_example_card_header to sw_example_card, so ...
    Fix: pattern "Block move". Keep the block under sw_example_card_header while v6.8.0.0 is off, ...
    At: src/app/component/base/sw-example-card/sw-example-card.html.twig:4
```

- The first line is the verdict: `Public API check failed: <n> unannounced break(s).` or `Public API check passed: no breaks.`
- The groups follow in the order `Break`, `Addition`, `Allowed`, `Private`, `Info`, each with its count.
  Empty groups are left out.
- A finding line is `<rule>  <element id>  <states>`.
  Below it, indented four spaces, follow the explanation, `Fix:`, `Possible rename:`, `Also affects:` and `At:`, each only when the finding has it.

The element id names the owner first and the element below it, for example `component:sw-example-card/block:sw_example_card_list_item/scope:item`.
A crossing is named `crossing:<tag>@<opening block>><closing block>`, with `v-if` as the tag of a chain.
A finding about a service or a store as a whole has the id of the unit alone, `service:acl`.
The owner and the kind of the element below it, `component` and `block` in this example, decide which unit kind the finding belongs to.

`explainChanges` returns the same findings for a view that shows one finding at a time.
Each has a `detail` beside what the summary prints:

- `headline`: what changed, in a sentence that names the element, such as `The parameter itemIndex is gone`.
- `atBase`: the file and the line of the element at the base commit.
- `isGone`: the element has no line at the head commit, so `at` is the line of what held it.
- `marker`: the comment that the fix adds, as the source writes it: `{# @bc-change ... #}` in a template and `/** @bc-change ... */` in a script.
- `example`: plugin code that the change breaks, with the index of the line that no longer works.

Only a break has a headline, a marker and an example, and each only when there is one.
A break that no marker announces has no marker, and a mixin has no example, because a plugin uses its members in no one way.

`check-public-api --json` writes the findings with their detail, and for breaks and announced changes also the changed code.
The compare page shows them, see `scripts/generate-public-api/README.md`.

## Fixtures

Each folder in `scripts/generate-public-api/testing/__fixtures__/` is one case: a small source tree before and after a change, and the output expected for it.

| Path | Content |
|---|---|
| `case.json` | A description of the case, the version the base branch releases next, and the major flags |
| `before/`, `after/` | Minimal Administration source tree at the base and at the head commit |
| `expected/before/`, `expected/after/` | The snapshot files for each tree |
| `expected/findings.json` | The findings the break check returns for the change |
| `expected/findings.txt` | How the break check prints these findings |

A source tree holds only what its case is about.
The script part of a component stays empty unless the case covers it, even where the template uses a prop or a method.
This keeps the expected snapshot of a case free of unit kinds that are designed later.

The `expected/` folders are written by hand and are the specification the generator is built against.
`testing/fixtures.spec.ts` checks that `printFindings` prints `findings.json` as `findings.txt`, so the two files cannot drift apart.
The expected snapshots hold whole files with every unit kind, while the generator covers one kind at a time.
`fixtures.spec.ts` therefore compares each case several times:

- Once per unit kind.
  The comparison takes the kind's sections of the `.api.md` reports, its members of the `.d.ts` contracts, its keys in `index.json` and the findings on its elements, and ignores the rest.
- Once as `complete`, which compares every file and all findings.

The blocks have four unit kinds, because they are built in four steps:

| Unit kind | Compares |
|---|---|
| `block-tree` | The block names, their parents, their flag states and their origin in an extend child in the reports, and the block names in the index |
| `block-contract` | The blocks, their context and the crossings in the `.d.ts` contracts |
| `block-structure` | The crossings, and the `v-if` chain and scope markers of the blocks, in the reports |
| `block-findings` | The findings on blocks and crossings |

The other markers of a block line, such as `[after v-if]` and `[scope: item]`, belong to `block-structure`, and the other facets of `Block<>` to `block-contract`.
The comparison moves them out of the block tree into a section `block-context` and a member `blockContext`, which exist only in the comparison.

The members have three unit kinds:

| Unit kind | Compares |
|---|---|
| `component-members` | The sections `inject`, `props`, `emits`, `slots`, `data`, `computed`, `methods`, `position-ids`, `data-sets` and `refs` in the reports |
| `member-contract` | The members of a component besides its blocks in the `.d.ts` contracts |
| `member-findings` | The findings on props, computed properties, methods, position identifiers, data sets and refs |

A service, a store, an object of the `Shopware` object, a module and a folder of snippets, filters, directives or privileges have two unit kinds each:

| Unit kind | Compares |
|---|---|
| `service-units` | The header of a service in the reports, its entry in the index, and the findings about the service as a whole |
| `service-members` | The sections `properties` and `methods` of a service in the reports, and the findings on its properties and methods |
| `store-units` | The header of a store in the reports, its entry in the index, and the findings about the store as a whole |
| `store-members` | The sections `state`, `getters` and `actions` of a store in the reports, and the findings on those members |
| `global-units` | The header of an object of the `Shopware` object in the reports, and its entry in the index |
| `global-members` | The sections `properties` and `methods` of such an object in the reports, and the findings on its properties and methods |
| `module-units` | The header of a module in the reports, its entry in the index, and the findings about the module as a whole |
| `module-members` | The sections `routes` and `navigation` of a module in the reports, and the findings on its routes and navigation entries |
| `snippet-units` | The header of a snippet folder in the reports and its entry in the index |
| `snippet-members` | The section `keys` of a snippet folder in the reports, and the findings on its keys |
| `filter-units` | The header of a filter folder in the reports and its entry in the index |
| `filter-members` | The section `signatures` of a filter folder in the reports, and the findings on its filters and their parameters |
| `directive-units` | The header of a directive folder in the reports and its entry in the index |
| `directive-members` | The section `names` of a directive folder in the reports, and the findings on its directives |
| `privilege-units` | The header of an ACL folder in the reports and its entry in the index |
| `privilege-members` | The section `privileges` of an ACL folder in the reports, and the findings on its privileges |

A unit kind belongs to components, to services, to stores, to the objects of the `Shopware` object, to modules, or to the folders of snippets, filters, directives or privileges, and it only reads the outlines, index entries and findings of those.
The `methods` section of a service is therefore no part of `component-members`.

A unit kind can only list a part that some case expects.
No case has mixins, provided values or notes, so `read/options/option-members.spec/snapshot.spec.ts` covers those sections.

`testing/expected-failures.ts` lists what cannot pass yet, in two lists:

- `views` names a unit kind, or `complete`, that no case passes yet.
  It marks the cases that expect something of that view.
  A case that expects nothing of it, as a service case does of the blocks, has to pass it already.
- `comparisons` names single comparisons such as `block-moved/block-findings`, for a view that other cases pass already.

The spec runs every listed comparison with `it.failing`, so the run is green while they fail and turns red as soon as one of them passes.
An entry that names no view or comparison is an error, and so is a comparison whose view is listed already.
So is a section, member, key or element kind of a unit kind that occurs in no expected output, because it would compare nothing.

To build the next part:

1. Add its fixture cases, and its unit kind to `UNIT_KINDS` in `testing/fixture-runner.ts` when it is a new one.
   A new unit kind goes into `views` of `testing/expected-failures.ts`.
2. Implement it behind `generateSnapshot` in `snapshot/snapshot.ts` and `classifyChanges` in `break-check/break-check.ts`.
   `read/build-model.ts` reads the sources into the model of `model/model.ts`, and the printers turn the model into files, so a new part adds to the model and to each printer.
3. Once some cases pass the kind, remove it from `views` and list the cases that still fail in `comparisons`.
   The part is done when its entries are gone.
4. Run `composer admin:generate-public-api` and commit the changed files in `public-api/`.

Run the comparisons in `src/Administration/Resources/app/administration`:

```bash
npx jest --collectCoverage=false scripts/generate-public-api
```

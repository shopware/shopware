---
name: shopware-storefront-component
description: >-
  Create or migrate Shopware Storefront Twig UX components following all best practices.
  Use when creating new storefront components, migrating legacy Twig templates or JS plugins
  to the new component system, adding JavaScript interactivity with ShopwareComponent,
  working with files in views/components/ directories, or when asked about storefront
  components, twig components, ShopwareComponent, CVA, or the component system.
---

# Shopware Storefront Components

Available since Shopware 6.7.11.0. Components live in `views/components/` and combine Symfony UX Twig Components with Shopware-specific SCSS and JS handling.

## Directory structure

```
views/components/
  Namespace/
    ComponentName.html.twig       # required
    ComponentName.scss            # optional
    ComponentName.js              # optional
    ComponentName.stories.json    # optional (Storybook)
```

Or index-based (all files in a subdirectory, same component name):

```
views/components/Namespace/ComponentName/
    index.html.twig
    index.scss
    index.js
```

Both produce `<twig:Namespace:ComponentName />`.

**Naming rules:**
- Component names are UpperCamelCase
- Shopware core uses `Sw` namespace: `<twig:Sw:Button>`
- Extensions use bundle name: `<twig:MyPlugin:Button:Primary>`
- Cannot mix index naming with PHP class components

## Twig template

```twig
{# views/components/Sw/ProductCard.html.twig #}

{% props
    product,                                            {# required — no default #}
    layout = 'default',                                 {# optional with default #}
    allowBuyAction = config('core.cart.wishlistEnabled'), {# feature flags as props #}
    slots = [],                                         {# always include for slot support #}
%}

{% set cardCVA = cva({
    base: 'sw-product-card card',
    variants: {
        layout: {
            default: 'is--layout-default',
            horizontal: 'is--layout-horizontal',
        },
    }
}) %}

{% set attributeDefaults = {
    class: cardCVA.apply({ layout }),
} %}

<div {{ attributes.defaults(attributeDefaults) }}>

    {% block media %}
        <twig:Slot name="media">
            {# default media content #}
        </twig:Slot>
    {% endblock %}

    <div {{ attributes.nested('body').defaults({ class: 'sw-product-card__body card-body' }) }}>

        {% block title %}
            <twig:Slot name="title">
                <h2 class="sw-product-card__title">{{ product.translated.name }}</h2>
            </twig:Slot>
        {% endblock %}

        {% block content %}{% endblock %}

    </div>

</div>
```

### Props
- camelCase, with defaults wherever possible
- Read feature flags via `config()` as default values — never inline in template logic
- Never rely on parent context or global Twig variables directly

### Blocks
- Only for logical sections: `media`, `title`, `price`, `actions`, `content`
- Don't prefix block names with the component name — they are auto-namespaced
- Don't wrap every element speculatively; blocks must have a defined purpose
- Button-like components must include `{% block content %}{% endblock %}` as a default slot

### Slots
- Use verbose syntax only — never self-closing:
  ```twig
  {# ✅ correct #}
  <twig:Slot name="media"></twig:Slot>

  {# ❌ wrong #}
  <twig:Slot name="media" />
  ```
- Always declare `slots = []` prop on components that expose slots
- Combine slots with blocks for both programmatic (Twig override) and CMS extension:
  ```twig
  {% block media %}
      <twig:Slot name="media">
          {# default content #}
      </twig:Slot>
  {% endblock %}
  ```

### Attributes & CVA
- Always use `attributes.defaults(attributeDefaults)` on the root element — never hardcode HTML attributes, including `class`
- Name the defaults variable `attributeDefaults`
- Use `attributes.nested('child-name')` for child elements
- CVA must always have a `base` key; `variants` map to CSS modifier classes
- Use CVA only when a class depends on a prop.
  Static classes go directly into `attributeDefaults`:

  ```twig
  {# ✅ correct #}
  {% set attributeDefaults = {
      class: 'sw-product-manufacturer',
  } %}

  {# ❌ wrong: CVA without variants adds nothing #}
  {% set manufacturerCVA = cva({
      base: 'sw-product-manufacturer',
  }) %}
  ```

### Avoid attribute bleed

`attributes` contains everything the caller passed, such as `class`, `id` and `data-*`.
Render it on the root element only.
Exception: caller attributes may be deliberately forwarded to an inner element with `attributes.only(...)` or `attributes.without(...)`.
This fits wrapper components that render different inner elements, where different attributes make sense.
Every other element reads `attributes.nested('name')`, which callers target with the `name:` prefix.
Do not use `attributes.render('class')`: it does not remove the class, so every call returns the caller's class again.

```twig
{# ❌ wrong: the caller's class and attributes also land on the dialog and the button #}
<div class="{{ modalCVA.apply({ size }, attributes.render('class')) }}" {{ attributes.defaults(attributeDefaults) }}>
    <div class="{{ modalDialogCVA.apply({ scrollable }, attributes.render('class')) }}">
        <twig:Sw:Button {{ ...attributes.defaults(closeButtonAttributes) }} />

{# ✅ correct: root gets the caller's attributes, children only their nested ones #}
{% set attributeDefaults = {
    class: modalCVA.apply({ size }),
} %}

<div {{ attributes.defaults(attributeDefaults) }}>
    <div {{ attributes.nested('dialog').defaults({ class: modalDialogCVA.apply({ scrollable }) }) }}>
        <twig:Sw:Button {{ ...attributes.nested('close-button').defaults(closeButtonAttributes) }} />
```

Callers then target inner elements explicitly:

```twig
<twig:Sw:Content:Modal class="my-modal" dialog:class="my-dialog" />
```

Using `attributes` more than once is fine for alternative roots in separate `{% if %}` / `{% else %}` branches, because only one of them renders.

On a child component tag, spread the attributes with `...`.
Keys matching the child's props become props.
A `<twig:…>` tag compiles to a component call that needs key/value pairs, not a rendered attribute string.
Without `...` the template fails with a Twig syntax error.

```twig
<div {{ attributes.nested('content').defaults({ class: 'sw-filter-item__content' }) }}></div>
<twig:Sw:Button {{ ...attributes.nested('button').defaults({ variant: 'filter' }) }} />
```

### With JS interactivity — add to `attributeDefaults`:
```twig
{% set jsOptions = { layout } %}

{% set attributeDefaults = {
    class: cardCVA.apply({ layout }),
    'data-component': 'Sw:ProductCard',
    'data-component-options': jsOptions|json_encode,
} %}
```

## JavaScript component

```js
// ComponentName.js — no imports needed, ShopwareComponent is global

export default class ProductCard extends ShopwareComponent {

    static options = {
        layout: 'default',
    };

    init() {
        this.el.addEventListener('click', this.onClick.bind(this));
    }

    destroy() {
        // Always clean up listeners
        this.el.removeEventListener('click', this.onClick.bind(this));
    }

    onClick(event) {
        window.Shopware.emit('ProductCard:Click', { element: this.el });
    }
}
```

- `this.el` — root DOM element the component is attached to
- `this.options` — static defaults merged with `data-component-options`
- Automatic init on all matching `[data-component]` elements, including dynamically added ones
- No bundling or imports required

**Event system:**
```js
// Emit
window.Shopware.emit('MyComponent:Action', payload);

// Subscribe
window.Shopware.on('MyComponent:Action', (payload) => { ... });

// Interceptable event (allows extensions to modify data before processing)
// Emitter:
const { data } = window.Shopware.emitInterception('MyComponent:PreSubmit', { data });

// Interceptor in extension:
window.Shopware.intercept('MyComponent:PreSubmit', (payload) => {
    payload.data.extra = 'value';
    return payload; // must return
});
```

**Mutation observation** (opt-in):
```js
init() {
    this.initializeObserver({ childList: true, attributes: true, subtree: true });
}
onContentUpdate(mutationRecord) { ... }
onAttributeUpdate(mutationRecord) { ... }
```

## SCSS

```scss
// ComponentName.scss

.sw-product-card {
    // Override Bootstrap via its CSS variables — never hardcode values Bootstrap owns
    --bs-card-spacer-y: 1rem;
    --bs-card-border-color: var(--bs-border-color);

    // Own CSS custom properties — always sw- prefix
    --sw-product-card-media-height: 200px;
}

// Flat BEM — no nesting
.sw-product-card__media {
    height: var(--sw-product-card-media-height);
}

.sw-product-card__title {
    font-size: $font-size-lg;
}

// CVA modifier classes
.sw-product-card.is--layout-horizontal {
    .sw-product-card__body { flex-direction: row; }
}

// Spacing and sizing

// ✅ correct - use spacing variables
.sw-product-card__description {
    padding: var(--spacer-md);
    margin-bottom: var(--spacer-xl);
}

// ❌ wrong - using arbitrary values
.sw-product-card__description {
    padding: 15px;
    margin-bottom: 40px;
}

// Colors

// ✅ correct - use color variables
.sw-product-card__description {
    background-color: var(--bs-gray-100);
}

// ❌ wrong - using hard coded colors
.sw-product-card__description {
    background-color: #bcc1c7;
}

// Prefer native CSS

// ✅ correct - use native CSS when possible
.sw-product-card__description {
    background-color: var(--bs-gray-100);
}

// ❌ wrong - using SCSS variables when there is a direct CSS alternative
.sw-product-card__description {
    background-color: $bs-gray-100;
}
```

### Expose CSS variables for component prop custom values

When there is a component prop containing an "arbitrary" value that would result in an inline styling,
a CSS custom property should be exposed instead. The CSS custom property can then be used in the actual SCSS file of the component.
The CSS custom poperty must also follow the `--sw-{component-name}-{thing}` naming scheme.

```twig
{# ✅ correct - expose CSS variable and use it in the SCSS file #}
{% props 
    customHeight = 250,
%}

{% set attributeDefaults = {
    style: '--sw-component-name-height: ' ~ customHeight ~ 'px;'
} %}

<div {{ attributes.defaults(attributeDefaults) }}>
```

```scss
// ✅ Use @property with "inherits: false" to avoid accidental overwrites with nested Twig components
@property --sw-component-name-height {
    syntax: '*';
    inherits: false;
}

// ✅ Apply styling using the custom property
.sw-component-name {
    height: var(--sw-component-name-height);
}
```

```twig
{# ❌ wrong - use custom value directly in inline CSS #}
{% props 
    customHeight = 250,
%}

{% set attributeDefaults = {
    style: 'height: ' ~ customHeight ~ 'px;'
} %}

<div {{ attributes.defaults(attributeDefaults) }}>
```

### Child components

Every component has its own root class, its own child classes and its own SCSS file.
This also applies when the component is only used inside one parent.

```twig
{# ❌ wrong: ReviewItem.html.twig uses a child class of the parent as root class #}
<article class="sw-product-reviews__item">
    <h3 class="sw-product-reviews__item-title">

{# ✅ correct: ReviewItem.html.twig has its own root class and its own children #}
{% set attributeDefaults = {
    class: 'sw-product-review-item',
} %}

<article {{ attributes.defaults(attributeDefaults) }}>
    <h3 class="sw-product-review-item__title">

{# ✅ correct: Reviews.html.twig sets its own child class on the tag, when it has to style or position the child #}
<twig:Sw:Product:ReviewItem class="sw-product-reviews__item" :review="review" />
```

```scss
// Reviews.scss: only `.sw-product-reviews` and `.sw-product-reviews__*`
.sw-product-reviews__item {
    margin-bottom: var(--spacer-md);
}

// ReviewItem.scss: only `.sw-product-review-item` and `.sw-product-review-item__*`
.sw-product-review-item__title {
    margin-bottom: var(--spacer-xs);
}
```

**Rules:**
- Root class: `sw-{component-name}`, children: `sw-{component-name}__{element}`
- The root class is never a BEM child class of another component: `sw-product-review-item`, not `sw-product-reviews__item`.
- One SCSS file per component. It styles only the classes of that component, never the inner elements of a child component.
- When a parent has to style or position a child component, it sets its own BEM child class on the tag: `<twig:Sw:Product:ReviewItem class="sw-product-reviews__item" />`.
- Prefer CSS custom properties over SCSS variables for runtime-customisable values
- No deep selector nesting — flat BEM selectors
- Override Bootstrap via `--bs-*` variables, not by targeting Bootstrap selectors directly
- **SCSS variables: never guess variable names.** Before writing any `$variable`, look it up:
  - **`$sw-*` theme variables** (including any added by the active theme): read `var/theme-variables.scss` — auto-generated by the ThemeCompiler, always reflects the current theme
  - **Bootstrap-derived variables** (`$font-size-*`, `$spacer-*`, `$gray-*`, etc.): read `src/Storefront/Resources/app/storefront/src/scss/skin/shopware/abstract/variables/`
  - If a variable is not found in either location, use a CSS custom property (`--sw-*`) instead — it is always safe and runtime-customisable
- Use spacer variables insted of arbitrary values for paddings and margins.
- Use color variables instead of hard-coded colors.
- Prefer native CSS functions and variables over SCSS.
- Expose CSS variables for component prop custom values instead of manual inline styling.

## Theme registration

Component files are **not** included automatically — they must be referenced in `theme.json`:

```json
{
    "style":  ["@Storefront", "@Components"],
    "script": ["@Storefront", "@Plugins", "@Components"]
}
```

Specific file: `"@Components:MyPlugin/Button/Primary.scss"` (namespaced: `"@Components:MyPlugin/Button/Primary.scss"`)

## PHP class component (plugins only)

Only when PHP business logic is genuinely needed. Prefer anonymous (Twig-only) components.

```php
// views/components/Button/Primary.php
#[AsTwigComponent()]
class Primary
{
    public string $label = 'Click me!';
}
```

Register in `services.php`:
```php
$services->set(Primary::class)->autoconfigure(true);
```

## Bootstrap usage

Component user interface should be build upon Bootstrap components. (Buttons, Modals, Dropdowns etc.)

```twig
{# ✅ correct #}
{# Use Bootstrap button with additional selector for styling or JS #}
<button class="btn btn-primary sw-custom-button">
</button>

{# ❌ wrong #}
{# Building a button from scratch #}
<button class="sw-custom-button">
</button>

{# ✅ correct #}
{# Use additional sw- classes #}
<div class="sw-order-card card">
    <div class="sw-order-card__body card-body">
        <button class="sw-order-card__action btn btn-primary">
            Go somewhere
        </button>
    </div>
</div>

{# ❌ wrong #}
{# Using only generic Bootstrap classes #}
<div class="card">
    <div class="card-body">
        <button class="btn btn-primary">
            Go somewhere
        </button>
    </div>
</div>
```

**Rules:**
- Only use custom implementation when there is no sufficient Bootstrap component available.
- When using Bootstrap component or helper classes, always add additional `sw-` classes to allow selection via CSS or JS.

## Accessibility

**Rules:**
- Components must follow the WCAG 2.1 AA accessibility guidelines.
- Prefer native HTML or Bootstrap components over custom implementation.
- Prefer native HTML over aria attributes.
- All interactive elements (such as buttons) must have a descriptive native label, text or `aria-label`.
- Avoid using `aria-label` on generic elements without any `role`.
- Focusable elements must not be a child of an `aria-hidden` element.
- Focusable elements must not be obstructed or hidden by other elements and their focus state must always be visible.
- Never remove the focus styling from focusable elements.
- Avoid changing the focus order. Only use `tabindex="0"` or `tabindex="-1"` for either activating or deactivating the focus.

## Stories (Storybook)

Declare Twig blocks in argTypes as `blocks.<blockName>` text controls (sharing names with props is allowed). In `args`, omit the block to keep its default, provide raw HTML to override it, or use `""` to clear it. Block values do not evaluate Twig syntax, overriding an outer block replaces all nested blocks, and all markup is filtered before rendering.

```json
{
    "title": "Sw/Product/Card",
    "parameters": {
        "server": { "id": "Sw:Product:Card" },
        "template": "<twig:Sw:Product:Card :product=\"product\" />",
        "slots": [
            { "name": "media", "description": "Product image slot." }
        ]
    },
    "argTypes": {
        "layout": { "control": "select", "options": ["default", "horizontal"], "description": "Card layout." },
        "blocks.title": { "control": "text" },
        "blocks.price": { "control": "text" }
    },
    "stories": [
        {
            "name": "Default",
            "args": {
                "product": {},
                "layout": "default",
                "blocks.title": "<strong>Product title</strong>"
            }
        }
    ]
}
```

## Migrating legacy templates

When converting a `storefront/component/*.html.twig` or JS plugin:

1. Create `views/components/Namespace/ComponentName.html.twig`
2. Convert Twig `{% block %}` tree into `{% props %}` + focused blocks on logical sections
3. Add `attributes.defaults(attributeDefaults)` on root, move hardcoded classes into `attributeDefaults` and use CVA for prop-dependent classes
4. Replace `data-plugin="true"` with `data-component="Namespace:ComponentName"`
5. Move SCSS from `app/storefront/src/scss/` to component directory; flatten nesting to BEM; one SCSS file per component
6. Convert JS plugin class (`PluginBaseClass`) to `ShopwareComponent` subclass (`init`/`destroy`)
7. Register `@Components` in the theme's `theme.json` style and script arrays

## Checklist

- [ ] Files in `views/components/Namespace/` with consistent names
- [ ] `{% props %}` at top; `slots = []` included on slottable components
- [ ] Root element uses `attributes.defaults(attributeDefaults)` — no hardcoded HTML attributes
- [ ] `attributes` rendered on the root only, unless deliberately forwarded with `attributes.only(...)` or `attributes.without(...)`
- [ ] Child elements use `attributes.nested('name')`, never `attributes.render('class')`
- [ ] CVA with `base` used only for prop-dependent classes; no CVA without `variants`
- [ ] Blocks only for meaningful logical sections
- [ ] Slots use verbose `<twig:Slot name="..."></twig:Slot>` syntax
- [ ] JS: `destroy()` removes all event listeners; no imports
- [ ] SCSS: flat BEM, `sw-` CSS custom props, Bootstrap vars used for overrides, all `$variables` looked up in `var/theme-variables.scss` or `src/Storefront/Resources/app/storefront/src/scss/skin/shopware/abstract/variables/` before use
- [ ] Own root class, never a BEM child class of a parent; own SCSS file that styles only the component's own classes
- [ ] Parent styles a child component only through its own BEM child class set on the `<twig:…>` tag
- [ ] Used Bootstrap components over custom implementation
- [ ] Ensures Accessibility rules are met

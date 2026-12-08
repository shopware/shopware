# JavaScript Component System

## Introduction

For Twig components that have to implement interactive functionality via JavaScript, we introduce a corresponding JavaScript component system, which can be seen as the successor of the former JS plugin system. There are some parts which will seem familiar if you already know the plugin system, but some parts were changed and improved.

### Major differences between plugin and component system.

1. **Automatic initialization**
    If the component is implemented properly it will automatically be initialized on the corresponding elements. Even if the DOM tree changes and elements are added or removed, the component will automatically be initialized on added elements or destroyed for removed elements. No more manual re-initialization of plugins that have to work in conjunction after dynamic DOM changes.

2. **No registration needed**
    The component system uses native ES module loading that does everything for you, if you follow the conventions. The script will automatically be loaded and initialized on corresponding elements just based on the component's name.

3. **Better events instead of overrides**
    The current override technique of the plugin system was not reintroduced to the component system, as it showed some major flaws, as overrides could only happen once which can lead to conflicts between different Shopware extensions. Instead there is a central event system which is easier to use and offers a more robust public interface. In addition, it offers special interception events, for example, to manipulate request data before it is sent.

## Overview

The JavaScript component system consists of two main parts:

1. **Shopware** - A new global singleton which acts as a central entry point.
2. **ShopwareComponent** - The abstract base class for all components.

## Component Architecture

### Base Component Class

All components extend from the `ShopwareComponent` base class, which provides:

- **Automatic initialization** based on CSS or data attribute selectors.
- **Lifecycle management** with init, destroy, and update methods.
- **Option merging** from data attributes and constructor parameters.
- **Mutation observation** for reactive updates to attributes or child elements.

### Global Shopware Instance

The `Shopware` class acts as a singleton that:

- Manages component loading via ES modules.
- Handles automatic component discovery and initialization.
- Provides methods for component communication.
- Provides a central event system for cross component communication.

## Creating Components

### Basic Component Structure

The component has to extend the `ShopwareComponent` class, which is globally available. The name of the component class does not have to follow a particular pattern, but the name of the script file should have the same name as your Twig component and should be located right beside the template file.

```javascript
export default class MyComponent extends ShopwareComponent {

    // Define default options
    static options = {
        foo: 'bar',
        test: false
    };

    // Component initialization logic
    init() {
        // e.g. registering event listeners.
        this.setupEventListeners();
    }

    // Cleanup logic when component is destroyed
    destroy() {
        // e.g. remove event listeners.
    }

    // Handle content changes
    onContentUpdate(mutationRecord) {}

    // Handle attribute changes
    onAttributeUpdate(mutationRecord) {}

    // Custom methods
    setupEventListeners() {
        this.el.addEventListener('click', this.handleClick.bind(this));
    }

    handleClick(event) {
        // Custom logic
    }
}
```

### Automatic Initialization

Components don't have to be registered manually. If the script file of your component follows the rules of the Twig component directory structure, they are automatically loaded via ES module loading.

Shopware generates an importmap for all components based on the Twig component tag name. On initialization, Shopware will search for all elements with a `data-component` attribute and will try to load the corresponding script file, if necessary. Just make sure to add the data attribute, including the tag name of your Twig component, to the root element of your component.

```Twig
<div data-component="MyCustomNamespace:MyComponent"></div>
```

When the script is loaded, Shopware will automatically initialize the component class on all elements matching the selector. This also applies to elements that might be added later. You do not need to do this manually. Shopware will observe the DOM tree and initialize components also on elements that are dynamically added to the document.

## Build and dev server

Component scripts/styles are built with Vite from `Resources/views/components/` and then loaded via import map at runtime.

From project root:

```bash
# Full storefront build
composer build:js:storefront
```

For local development with live reload:
```bash
composer storefront:dev-server
```

When the dev server is running, Shopware serves component JS/CSS from the Vite server. When it is stopped, Shopware falls back to published production assets.

## Component Configuration

### Data Attributes

Components can be configured through a data attribute named `data-component-options`. For example, you can pass information form Twig into your component. The options should be passed as a JSON string.

```Twig

{% set componentOptions = {
    foo: "bar"
    test: true
} %}

<div data-component="MyCustomNamespace:MyComponent"
     data-component-options="{{ componentOptions|json_encode }}">
</div>
```

The passed options are merged with the default options that you define as a static property in your component class.

## Directory Structure & Component Script Loading

Component scripts are automatically loaded via ES module loading. Your component script should have the same name as the Twig file of your component and should be placed in the same directory. During the component build, Shopware collects component script/style files and generates build artifacts plus an import map reference for runtime loading. Just make sure that an element within your component template has the `data-component` attribute set.

Example structure:

```
views/
  components/
    MyCustomNamespace/
      MyComponent.html.twig
      MyComponent.js
      MyComponent.scss
```

`MyCustomNamespace` is an optional directory of your own choice to group related components. You can nest such directories or leave them out.
Each directory becomes a segment of the component name.

If you are using the index naming of anonymous components, the corresponding style and JS files must follow the same pattern. This naming provides the possibility to use the directory name as the component name.

```
views/
  components/
    MyCustomNamespace/
        MyComponent/
            index.html.twig
            index.js
            index.scss
```

Styles can be either `*.scss` or `*.css` per component. A component may define only one style source (`MyComponent.scss` or `MyComponent.css`, never both).

Both of the above described structures will still result in a component which can be called with:

```Twig
<twig:MyCustomNamespace:MyComponent>
```

### Component Names in Extensions

The names above apply to the Storefront itself, whose components are grouped in `views/components/Sw/`. In a plugin or another bundle, the bundle name is added in front of the component name automatically. For a plugin this is the plugin name, and a bundle that a plugin adds with `getAdditionalBundles()` uses its own name.

Place the components directly in the `Resources/views/components/` directory of the bundle:

```
MyPlugin/src/Resources/views/
  components/
    MyCustomNamespace/
      MyComponent.html.twig
      MyComponent.js
```

```Twig
<twig:MyPlugin:MyCustomNamespace:MyComponent>
```

The `data-component` attribute uses the same full name, `MyPlugin:MyCustomNamespace:MyComponent`.

Do not add a directory named after the bundle, such as `views/components/MyPlugin/`.

## Twig Component Integration

To integrate the script with your corresponding Twig component you have to ensure that the desired element within your component template has the necessary data attributes.

You can build the options individually from your Twig component properties and other data, or use a separate property for the JS options.

```twig
{# views/components/MyCustomNamespace/MyComponent.html.twig #}

{% props
    foo = "bar",
    custom = true,
    jsOptions = {},
%}

<div data-component="MyCustomNamespace:MyComponent"
     data-component-options='{{ jsOptions|json_encode }}'>

    {# Some component logic ... #}
</div>
```

If you want to have an even more component-style approach, you can simply pass through the Twig component properties to your JavaScript component.

```twig
{# views/components/MyCustomNamespace/MyComponent.html.twig #}

{% props
    foo = "bar",
    custom = true,
%}

<div data-component="MyCustomNamespace:MyComponent"
     data-component-options='{{ this.props|json_encode }}'>

    {# Some component logic ... #}
</div>
```

## Component Communication

### Event System

To react to actions from other components, there is a new central event system available which can be accessed via the global `window.Shopware` singleton.

In your component you can emit events to inform others about an action and pass additional data via the event.

```javascript
// MyComponent.js

export default class MyComponent extends ShopwareComponent {

    // ...

    doSomething() {
        const message = 'Hello World!';

        window.Shopware.emit('MyComponent:DoSomething', { message });
    }
}
```

Other components can then subscribe to this event to react on that.

```javascript
// SomeOtherComponent.js

export default class SomeOtherComponent extends ShopwareComponent {

    init() {
        window.Shopware.on('MyComponent:DoSomething', ({ message }) => {
            this.el.innerText = message;
        });
    }
}
```

Of course, you can also register to events from anywhere else, also from outside of the component system. For example, if you just want to extend the logic of an existing component.

Messages between components go over this event system. `window.Shopware` is an `EventEmitter`, so a listener registered with `window.Shopware.on()` never receives a DOM `CustomEvent`, and nothing reports the missed event. A DOM event remains the tool for DOM and legacy plugin interop, such as `Sw/Media/EmbedVideo.js` and the cookie consent plugin.

### Event Interception

In addition to the normal asynchronous events, there is a separate event type which expects a return value that gets further processed within the component. These events make it even easier to extend a components logic and offers a bunch of different use cases, like manipulating request data before it gets send.

For example the BuyButton component offers an event `BuyButton:PreSubmit` which is interceptable, as it is called via `awaitCancelableInterception()`. It is triggered when a user clicks the buy button of a product.

```javascript
// BuyButton.js

export default class BuyButton extends ShopwareComponent {

    // ...

    async onFormSubmit(event) {
        event.preventDefault();

        const data = await window.Shopware.awaitCancelableInterception('BuyButton:PreSubmit', {
            productId: this.options.productId,
            form: this.el,
            requestUrl: this.el.getAttribute('action'),
            formData: window.Shopware.serializeForm(this.el),
        });

        if (!data) {
            return;
        }

        // Sends `data.formData` to `data.requestUrl`.
    }
}
```

`awaitCancelableInterception()` is the variant of `emitInterception()` for events before a request or a navigation, see the [Event Conventions](#event-conventions).
It resolves after the tasks of the interceptors finished, and rejects when one of them fails.

You can see that the event `BuyButton:PreSubmit` offers the opportunity to manipulate the `formData` before it gets sent. From any other script you can intercept this event and work with the arguments send via the event.

```javascript
// Intercept the buy button event
window.Shopware.intercept('BuyButton:PreSubmit', (data) => {

    data.formData.append('foo', 'bar');

    return data;
});
```

Don't forget to return the data again, so the component logic can work with it.
An interceptor that returns nothing keeps the data, including the changes it made in place.

`BuyButton:PreSubmit` is emitted for every buy button on the page, including those of product cards in a slider.
Compare `data.productId` to change only the request of one product.
Set `data.cancel` to `true` to stop the request, for example to replace the buy action with your own.

```javascript
// Requests a quote for one product instead of adding it to the cart.
window.Shopware.intercept('BuyButton:PreSubmit', (data) => {
    if (data.productId !== quoteProductId) {
        return data;
    }

    data.cancel = true;
    requestQuote(data.formData);

    return data;
});
```

The buy button then sends no request, emits no `BuyButton:Submit` and does not wait for `data.tasks`.
Interceptors with a lower priority still run, so check `data.cancel` before you start work for a request that is not sent.

Push a promise onto `data.tasks` to finish asynchronous work before the product is added.
The request is read from `data` after the tasks, so a task can still change it.

```javascript
window.Shopware.intercept('BuyButton:PreSubmit', (data) => {
    data.tasks.push(saveConfiguration().then((configurationId) => {
        data.formData.set('configurationId', configurationId);
    }));

    return data;
});
```

Remove an interceptor with `removeInterceptor()` when your component is destroyed, just like a listener registered with `on()`.

```javascript
export default class MyComponent extends ShopwareComponent {

    init() {
        this.onPreSubmit = this.onPreSubmit.bind(this);
        window.Shopware.intercept('BuyButton:PreSubmit', this.onPreSubmit);
    }

    destroy() {
        window.Shopware.removeInterceptor('BuyButton:PreSubmit', this.onPreSubmit);
    }

    onPreSubmit(data) {
        if (data.productId === this.options.productId) {
            data.formData.append('foo', 'bar');
        }

        return data;
    }
}
```

There can be multiple subscribers to a single event. They will all be executed in the order as they are registered. You can change the order by passing a priority parameter as an optional third option, when registering an event. By default all subscribers have the priority `0`. The higher the priority the earlier the subscriber is called in the chain. Also negative values are possible to move a subscriber further down the chain.

```javascript
// Another interceptor to the buy button event
window.Shopware.intercept('BuyButton:PreSubmit', (data) => {

    data.formData.delete('foo');
    data.formData.append('bar', 'baz')

    return data;
}, -10);
```

### Event Conventions

The events of the core components follow these conventions, and the events of your own components should follow them, too.

- **Payloads are objects.**
  Pass one object instead of several arguments, so fields can be added without breaking listeners.
- **Payloads name their source where listeners must tell producers apart.**
  Elements of a product carry its `productId`.
  Controls that an element renders itself, such as the pagination of a product listing, carry the `elementId` of that element.
  A form carries its `form` element.
  Listeners compare the source and ignore events of other products and elements.
  Page-wide events, such as the filter events and `Cart:Change`, name no source.
- **State that other elements depend on is reported on initialization.**
  Report it with `emitQueued()`, so the components initialized in the same run receive it, too.
- **Interceptions before a request or a navigation offer `cancel` and `tasks`.**
  Set `cancel` to `true` to stop the request, for example to replace it with your own.
  Push promises onto `tasks` to finish asynchronous work first; a rejected task stops the request.
  Emit them with `awaitCancelableInterception()`, which adds both, waits for the tasks and resolves `null` when an interceptor cancels.
  Use `emitCancelableInterception()` when the component has to decide before the tasks finish, as `Sw:Form` does to keep the native submit of the browser;
  it returns the data at once, and the component waits for `Promise.all(data.tasks)` itself.
  Interceptions that only change a value, such as `Pagination:PreChange` and `Form:BeforeRequest`, offer neither.

### Events of the Product Elements

Elements placed next to each other in a product layout work together through these events.
Every payload carries the `productId`, so an element only reacts to the product it belongs to.

| Event | Kind | Payload | Description |
|-------|------|---------|-------------|
| `BuyButton:PreSubmit` | interception | `{ productId, form, requestUrl, formData, cancel, tasks }` | Emitted before the product is added to the cart. |
| `BuyButton:Submit` | emitted | `{ productId, form, requestUrl, formData }` | Emitted when the buy button sends the product to the cart. |
| `BuyButton:Disable` | listened to | `{ productId }` | Hides the buy button of the product and ignores its submits. |
| `BuyButton:Enable` | listened to | `{ productId }` | Shows the buy button of the product again. |
| `QuantitySelector:Change` | emitted | `{ productId, quantity }` | Emitted when the quantity of the product changes, and queued once on initialization. |
| `VariantSelection:PreChange` | interception | `{ productId, switched, options, url, cancel, tasks }` | Emitted before the page navigates to the selected variant at `url`. |
| `VariantSelection:Change` | emitted | `{ productId, switched, options, url }` | Emitted right before the page navigates to the selected variant. |
| `ReviewFilters:Change` | emitted | `{ productId, params }` | Emitted when the sorting or the language filter of the reviews changes. |
| `ReviewForm:Submitted` | emitted | `{ productId, form }` | Emitted when the customer saved a review. |

An element that disables the buy button while it initializes should use `emitQueued()`, because the buy button may not be initialized yet.

```javascript
window.Shopware.emitQueued('BuyButton:Disable', { productId });
```

### Events of the Listing Elements

The product listing, its controls and the filter panel work together through these events.
The sorting, the layout switch and the pagination carry the `elementId` of the listing that renders them.
The pagination of the product reviews carries the `elementId` of the reviews element in the same way.
Filter events are page-wide, because the filter panel is a separate element and all listings of a page show the same products.

| Event | Kind | Payload | Description |
|-------|------|---------|-------------|
| `Listing:PreLoad` | interception | `{ elementId, params, cancel, tasks }` | Emitted before the listing loads; added `params` are sent, but not written to the browser history. |
| `Listing:Loaded` | emitted | `{ elementId, el, params }` | Emitted after the listing replaced its content; `el` is the new listing element. |
| `Pagination:PreChange` | interception | `{ elementId, scope, page }` | Emitted before the page changes. |
| `Pagination:Change` | emitted | `{ elementId, scope, page }` | Emitted when a page is selected. |
| `FilterSorting:Change` | emitted | `{ elementId, sorting }` | Emitted when the sorting of the listing changes. |
| `LayoutSwitch:Change` | emitted | `{ elementId, paramName, layout }` | Emitted when the layout of the listing changes. |
| `Filter:Init` | emitted | `{ paramName, value, label }` | Queued on initialization by every filter that is active from the URL; multi-select filters add `option`, range filters add `unit`. |
| `Filter:Change` | emitted | `{ paramName, value, label }` | Emitted when a filter changes; multi-select filters add `option`, `activeOptions` and `removedOptions`, range filters add `unit`. |
| `Filter:Remove` | emitted | `{ paramName, option }` | Emitted when an active filter is removed, also as `Filter:Remove:{paramName}`. |
| `Filter:ResetAll` | emitted | `{}` | Emitted when all active filters are removed. |
| `BooleanFilter:PreChange`, `MultiSelectFilter:PreChange`, `RangeFilter:PreChange`, `RatingFilter:PreChange` | interception | Same as `Filter:Change` | Emitted before the filter of that type changes. |
| `BooleanFilter:Change`, `MultiSelectFilter:Change`, `RangeFilter:Change`, `RatingFilter:Change` | emitted | Same as `Filter:Change` | Emitted together with `Filter:Change`. |
| `MultiSelectFilter:PreSearch` | interception | `{ paramName, searchTerm }` | Emitted before the options of a multi-select filter are searched. |
| `MultiSelectFilter:Search` | emitted | `{ paramName, searchTerm }` | Emitted when the options of a multi-select filter were searched. |

### Events of Forms

Every payload carries the `form` element, so a listener only reacts to its own form.

| Event | Kind | Payload | Description |
|-------|------|---------|-------------|
| `Form:PreSubmit` | interception | `{ form, tasks, cancel }` | Emitted before the form is serialized and submitted. |
| `Form:BeforeRequest` | interception | `{ form, action, method, formData }` | Emitted right before the AJAX request is sent. |
| `Form:Submit` | emitted | `{ form, action, method, formData }` | Emitted when the AJAX request is sent. |
| `Form:Response` | emitted | `{ form, payload }` or `{ form, html }` | Emitted with the JSON or HTML response of a successful AJAX request. |
| `Form:Error` | emitted | `{ form, error }` or `{ form, response, payload }` | Emitted when the submission failed. |
| `Form:ValidationFailed` | emitted | `{ form, invalidFields }` | Emitted when the validation blocked the submission. |

### Cart Events

| Event | Kind | Payload | Description |
|-------|------|---------|-------------|
| `Cart:Change` | emitted | `{}` | Emitted after the off-canvas cart changed the cart, for example after a product was added. |

### Method Calling

Besides the event system you can also access other component instances directly, or call methods for all active instances of a component.

```javascript
// Call a method on all instances of a component
Shopware.callMethod('MyCustomNamespace:MyComponent', 'refresh');

// Get all instances of a component
const instances = Shopware.getComponentInstances('MyCustomNamespace:MyComponent');

// Get a specific instance by element
const instance = Shopware.getComponentInstanceByElement('MyCustomNamespace:MyComponent', element);
```

### Mutation Observation

Components can observe DOM and attribute changes on their elements and children. The component base class offers an optional mutation observer that can be started separately if needed.

You can call `initializeObserver()` in your component to start the observer and pass the desired observer configuration. If you want to use this, there are two additional lifecycle methods available to react to content and attribute changes.

```javascript
class ReactiveComponent extends ShopwareComponent {
    init() {
        // Enable observation for content and attribute changes
        this.initializeObserver({
            childList: true,
            attributes: true,
            subtree: true
        });
    }

    onContentUpdate(mutationRecord) {
        // Handle content changes
        this.refreshContent();
    }

    onAttributeUpdate(mutationRecord) {
        // Handle attribute changes
        this.updateFromAttributes();
    }
}
```


## API Reference

### ShopwareComponent

#### Static Properties

| Property | Description |
|----------|-------------|
| `options` | Default component options |

#### Instance Properties

| Property | Description |
|----------|-------------|
| `el` | The DOM element the component is attached to |
| `componentName` | The registered name of the component |
| `options` | Merged component options |

#### Methods

| Method | Description |
|--------|-------------|
| `init()` | Override for your custom component initialization |
| `destroy()` | Override for custom component cleanup |
| `onContentUpdate(mutationRecord: MutationRecord)` | React to content changes |
| `onAttributeUpdate(mutationRecord: MutationRecord)` | React to attribute changes |
| `dispatchEvent(eventName: string, detail: Record, options: EventOptions = { cancelable: true, bubbles: true, composed: false })` | Dispatch a custom browser event on the root element of your component. |

### Shopware

#### Methods

| Method | Description |
|--------|-------------|
| `getComponent(name)` | Get a component class |
| `getComponentInstances(name)` | Get all instances of a specific component |
| `getComponentInstanceByElement(name, element)` | Get a component instance of a specific element |
| `emit(eventName, ...args)` | Emit a global event |
| `emitQueued(eventName, ...args)` | Emit a global event, executed at a safe time prior to control returning to the browser's event loop. |
| `on(eventName, callback)` | Subscribe to a global event |
| `intercept(eventName, callback, priority)` | Intercept an interception event |
| `removeInterceptor(eventName, callback)` | Remove an interceptor registered with `intercept()` |
| `emitInterception(eventName, ...args)` | Emit an interceptable event |
| `emitCancelableInterception(eventName, data)` | Emit an interceptable event with `cancel` and `tasks` before a request or a navigation; returns `null` when cancelled |
| `awaitCancelableInterception(eventName, data)` | Like `emitCancelableInterception()`, and waits for the tasks; resolves `null` when cancelled and rejects when a task fails |
| `callMethod(name, methodName, ...args)` | Call a method on all instances of a component |

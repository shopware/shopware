// TODO: Add information about Playwright E2E tests later

# Testing Overview

## Introduction

The Shopware Administration uses **Jest** as the primary testing framework for unit and component tests. This document provides a basic overview of the testing infrastructure and common patterns.

For normative test rules, see [Administration testing](../../../../../../../coding-guidelines/administration/testing.md).

For detailed examples and advanced topics, see the [official Shopware Jest testing documentation](https://developer.shopware.com/docs/guides/plugins/plugins/testing/jest-admin.html).

## Technology Stack

- **Jest** - Core testing framework
- **Vue Test Utils** - Vue.js component testing utilities
- **@vue/vue3-jest** - Vue 3 component transformer
- **TypeScript Support** - Full TypeScript support for test files

## Test File Location

Test files are co-located with the components they test:

```text
src/app/component/base/sw-button/
├── index.js
├── sw-button.html.twig
└── sw-button.spec.js          # Test file
```

**Naming Convention:** `[component-name].spec.js` or `[component-name].spec.ts`

## Running Tests

```bash
# Run all tests
composer run admin:unit

# Watch mode for development
composer run admin:unit:watch

# Generate component imports (required before first run)
npm run unit-setup
```

## Basic Test Structure

### Component Tests

```javascript
import { mount } from '@vue/test-utils';

async function createWrapper(options = {}) {
    return mount(await wrapTestComponent('sw-your-component', { sync: true }), {
        props: {
            // Component props
        },
        ...options,
    });
}

describe('src/app/component/your-component', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();
        await flushPromises();
    });

    afterEach(async () => {
        if (wrapper) {
            await wrapper.destroy();
        }
    });

    it('should render correctly', () => {
        expect(wrapper.vm).toBeTruthy();
    });
});
```

### Service Tests

```javascript
import Sanitizer from 'src/core/helper/sanitizer.helper';

describe('core/helper/sanitizer.helper.js', () => {
    it('should sanitize HTML correctly', () => {
        const result = Sanitizer.sanitize('<script>alert("xss")</script>Hello');
        expect(result).toBe('Hello');
    });
});
```

## Key Testing Utilities

- **`wrapTestComponent()`** - Resolves Shopware components with template inheritance
- **`flushPromises()`** - Ensures all async operations complete
- **`global.activeAclRoles`** - Set ACL permissions for tests
- **`it.activeFeatureFlags([…])`** and **`it.deprecated(…)`** - Run a test with or without a major flag, see [Feature flags](#feature-flags)

## Common Mocking Patterns

### Repository Factory

```javascript
const responses = global.repositoryFactoryMock.responses;

responses.addResponse({
    method: 'Post',
    url: '/search/product',
    status: 200,
    response: { data: [/* mock data */] }
});
```

### Services

```javascript
beforeAll(() => {
    Shopware.Service.register('customService', () => ({
        method: jest.fn(() => Promise.resolve('result'))
    }));
});
```

### Component Stubs

```javascript 
    stubs: {
        'sw-icon': true,
        'sw-button': true,
        // Add other stubs as needed
    }
```

## Feature flags

A test declares the major flags it runs with, see the [Jest helper ADR](../../../../../../../adr/2026-08-06-administration-jest-feature-flag-helpers.md):

```js
it.activeFeatureFlags(['v6.8.0.0'])('renders the new markup', async () => {
    // …
});

// @deprecated tag:v6.8.0 - The test will be removed with the old markup.
it.deprecated('v6.8.0.0')('renders the old markup', async () => {
    // …
});
```

The major deletes every `it.deprecated(<major>)` test by the marker directly above it, or above a `describe()` around it.
A marker in the file header, next to `@sw-package`, counts as the marker of every `it.deprecated()` test of its major in the spec.

`sw-deprecation-rules/deprecated-test-shape` checks that

- an `it.deprecated(<major>)` test has a marker of that major;
- a test that still runs after a major neither uses a deprecated member that this major removes from the code its spec tests, nor mounts that code when it is a deprecated component, also not in a `beforeEach()` or `beforeAll()` around it;
- an `it.deprecated(<major>)` test that reads a deprecated member asserts its deprecation with `toHaveTriggered()`, unless the spec allows it with `allowDeprecation()`;
- no test decides a major flag by hand, with a local `feature` or `$feature` fake, `global.activeFeatureFlags = […]`, a replaced or mocked `Feature.isActive`, `Feature.init()`, or an `if (Feature.isActive('v6.8.0.0'))` in the test.

Named flags like `DOCUMENT_GENERATION_REWORK` are no major flags, so a test may still set them by hand.
A fake that answers every flag but a named one, like `(flag) => flag !== 'DOCUMENT_GENERATION_REWORK'`, still turns on the major flags.
The code a spec tests is the code in its directory that it is named after, like `document.api.service.js` for `document.api.service.spec.js`, or else the component whose `index` file sits in that directory.

## Deprecations

In core's own Jest run, a test fails when it runs into a deprecation that it neither asserts nor allows, unless the [deprecation baseline](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#deprecation-baseline) lists it.
A test that means to reach a deprecation asserts it with `toHaveTriggered()`:

```js
import { deprecations } from 'test/_helper_/deprecations';

// @deprecated tag:v6.8.0 - The test will be removed with the old usage of sw-loader.
it.deprecated('v6.8.0.0')('renders the legacy loader', async () => {
    await createWrapper();

    expect(deprecations).toHaveTriggered('The old usage of "sw-loader" is deprecated');
});
```

`allowDeprecation()` in a `beforeEach` lets every test of its `describe` run into a deprecation.
It belongs in the spec of the deprecated code itself:

```js
import { allowDeprecation } from 'test/_helper_/deprecations';

beforeEach(() => {
    allowDeprecation('The component "sw-empty-state" is deprecated');
});
```

`sw-deprecation-rules/restrict-allow-deprecation` checks that

- the argument is a string or RegExp literal, or a `const` of one in the same file;
- it matches a message that a guard or a `deprecated` option in `src/` reports;
- every message it matches is reported from the directory of the spec, or for a split spec in `<name>.spec/`, from the directory that holds that folder.

Lint reads each message from the source.
A guard's message keeps a placeholder for each value of its template literal.
A `deprecated` option gives the first line the runtime reports, like `The component "sw-empty-state" is deprecated and will be removed in Shopware v6.9.0.0.`, without the comment and the `Used in:` path below it.
A string matches when the message contains it, like that whole first line, but not across a placeholder.
A RegExp is tested on the message with the literal text `${…}` for each placeholder.

A spec that runs into a deprecation of other code asserts it with `toHaveTriggered()`, or that code guards its use, see [Using deprecated APIs](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#using-deprecated-apis).
Where neither fits, like in a spec that mounts every condition type, a disable comment says why in at least 20 characters:

```js
// eslint-disable-next-line sw-deprecation-rules/restrict-allow-deprecation -- mounts every condition type, including the deprecated ones
allowDeprecation('The component "sw-condition-time-range" is deprecated');
```

## Coding Guidelines

See [Administration testing](../../../../../../../coding-guidelines/administration/testing.md).

## Configuration

- **Jest Config:** `jest.config.js` loads `_jest.config.ts` (the `_` prefix keeps Jest from auto-detecting a second config file)
- **Compatibility Entrypoints:** Jest keeps `.js` entrypoints for Node 20 compatibility
- **Test Setup:** `test/_setup/prepare_environment.js`
- **Test Pattern:** `src/**/*.spec.{js,ts}`

## Additional Resources

- [Jest Admin Testing Guide](https://developer.shopware.com/docs/guides/plugins/plugins/testing/jest-admin.html) - Comprehensive guide with detailed examples
- [Vue Test Utils Documentation](https://vue-test-utils.vuejs.org/) - Official Vue.js testing utilities
- [Jest Documentation](https://jestjs.io/) - Jest framework documentation

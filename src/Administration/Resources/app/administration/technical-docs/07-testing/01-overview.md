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
- **`global.activeFeatureFlags`** - Enable feature flags for tests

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

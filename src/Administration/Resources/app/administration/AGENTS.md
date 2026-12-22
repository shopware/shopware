# Shopware 6 Administration - AGENTS.md

> **Full Documentation**: See `technical-docs/` for comprehensive guides
> **Specific Areas**: See AGENTS.md in `src/core/`, `src/app/`, `src/module/`
> **Skill**: For Admin JS/TS/Vue/Jest work, follow `shopware-admin-js` (`.agents/skills/shopware-admin-js/SKILL.md`) — it carries the mandatory coding + test rules.

## File Structure
```
technical-docs/     # Full technical documentation
src/
├── core/               # Vue indepedent code, Framework, repositories, services (AGENTS.md)
|   ├── application.ts  # Application bootstrap
|   └── shopware.ts     # Global Shopware object in window
├── app/                # Vue specific code, UI, components, stores (AGENTS.md)
│   ├── init/           # Boot sequence
│   ├── component/      # Global components
│   └── store/          # Pinia stores
└── module/             # Business modules (AGENTS.md)
test/                   # Only setup files, helper and mocks for tests
```

## Technologies
```
# Core
TypeScript          # Main programming language
JavaScript          # Was used in legacy code
Vue 3               # Components get compiled to Vue 3 components
Twig.JS             # Templating engine to allow extensible Vue components
Pinia               # State management
Vue Router          # Routing
Axios               # HTTP client
Vite                # Build tool
Jest                # Testing framework
Meteor              # Design system
```

## Special differences to regular Vue projects

- **Component Factory and Runtime Vue Components**: The application uses a component factory that allows dynamic extensibility. This factory creates real Vue components at runtime, which is why the project does not use Single File Components (SFCs). Instead, components are registered dynamically, enabling plugins and extensions to modify or extend existing components seamlessly.
  - **Reference**: See `src/Administration/Resources/app/administration/technical-docs/03-extensibility/` for details on the component factory and extensibility.

- **Special Boot Sequence**: The boot process is tailored to the Shopware ecosystem. It includes steps such as `initState`, `registerConfig`, and `initializeFeatureFlags`. The sequence dynamically imports core modules like `core/shopware.ts` and `app/main.ts`, initializes the dependency injection container, and sets up services and plugins. The Twig shell is used to inject runtime configurations before the Vue.js application is bootstrapped.
  - **Reference**: See `src/Administration/Resources/app/administration/technical-docs/02-architecture/01-boot-process.md` for a detailed overview of the boot sequence.

- **Global Shopware Object**: A global `Shopware` object is created during the boot process. This object acts as the central point for accessing services, factories, and the dependency injection container. It is initialized in `core/shopware.ts` and is available throughout the application.
  - **Reference**: See `src/Administration/Resources/app/administration/technical-docs/02-architecture/03-module-system.md` for more information on the global Shopware object.

## Meteor design system

The UI is built with [Meteor](https://meteor.shopware.com).
Its documentation has the current components, tokens, icons and content guidelines (wording, messaging, glossary), and is available to agents through the Meteor MCP server at `https://meteor.shopware.com/mcp`.

The documentation always describes the latest Meteor release, which can be newer than the version in `package.json`.
If it does not match a component, check the release notes ("What's new") between the two versions and suggest the update, unless it is a major one.

- Use Meteor components; do not add new usages of `sw-*` components that are deprecated in favor of one.
- Do not use components that Meteor marks as experimental.
- When Meteor has no fitting component, reuse the custom component that already covers the concept, such as an icon button, and extend it when it lacks something.
- Build a concept that has no component yet once, as its own component, instead of as markup and styles inside each component that needs it.
- Use Meteor design tokens instead of hard-coded values and do not override them; prefix Administration-own tokens with `--sw-`.
- Use icons from the Meteor icon kit.
- Write snippet text along the content guidelines and use glossary terms exactly.

## Coding guidelines
- Write Jest tests for new features and for bug fixes that change behaviour; style-only, snippet and docs-only changes follow the Definition of Done in the root `AGENTS.md`
  - Locate tests in the same folder as the code they are testing, using the `.spec.ts` suffix.
  - Split big tests (500+ lines) into a `.spec/` directory named after the original spec. Each file in that directory must cover a logical scenario or behavior group, similar to how related tests are grouped with `describe` blocks, for example `sw-component-name.spec/validation.spec.ts`. See `adr/2026-05-06-split-large-administration-test-files.md`.
- When using feature flags in Jest tests, you must consult `adr/2026-08-06-administration-jest-feature-flag-helpers.md`
- Use TypeScript for all new code
- Do NOT introduce breaking changes to public APIs without prior discussion
- Model new code on these reference implementations, not on the code next to it, which often predates our current rules:
  - Component with spec: `src/app/component/media/sw-media-folder-thumbnail/`
  - Composable with spec: `src/app/composables/use-theme.ts`
  - Pinia store with spec: `src/app/store/tabs.store.ts`
- Use the provided linting and formatting scripts (see below)
- Give every new Jest test a doc comment tagged `@regression`, `@behavior` or `@characterization`, see `technical-docs/11-code-quality/04-test-annotations.md`
- Existing ESLint violations live in `eslint-suppressions.json`, which may only shrink: fix every violation your change adds, see `technical-docs/11-code-quality/01-lint-gate.md`
- `npm run lint:fallow` reports unused files, exports and dependencies.
  Tag reported exports that extensions use with `@public`, see `technical-docs/11-code-quality/02-unused-code.md`

## Scripts
Run the composer commands in the root of the repository. These commands are wrapper scripts around the NPM scripts.
In a Docker environment prepend `docker compose exec web ...`.

```bash
# Linting
composer eslint:admin # Run ESLint
composer eslint:admin:fix # Run ESLint with --fix
composer fallow:admin # Run Fallow
composer fallow:admin:prune # Remove fixed entries from the Fallow baseline
composer stylelint:admin # Run Stylelint
composer stylelint:admin:fix # Run Stylelint with --fix

composer format:admin # Format code with Prettier
composer format:admin:fix # Format code with Prettier and --write

# Tests
composer admin:unit # Run unit tests
composer admin:unit:watch # Run unit tests in watch mode

# Single jest test, run inside "src/Administration/Resources/app/administration" folder
npx jest --collectCoverage=false src/core/factory/http.factory.spec.js # Example single test run
# All jest tests without coverage for better readability, run inside "src/Administration/Resources/app/administration" folder
npx jest --collectCoverage=false

# Build
composer build:js:admin # Build the administration
```

**See**: `src/Administration/Resources/app/administration/technical-docs/` for architecture, patterns, and detailed guides

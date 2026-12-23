# Type check

> Status: Stable

`npm run lint:types` checks the Administration with TypeScript 7 and [`@vue/content-mapper`](https://www.npmjs.com/package/@vue/content-mapper).
The content mapper hands TypeScript the template and the script of every `.vue` file, so templates are type-checked, too.

## Two TypeScript versions

| Version | Location | Used by |
|---|---|---|
| 5 | `node_modules/typescript` | ESLint, Jest, `ts-node`, `ts-morph`, the public API scripts and `vue-tsc` in the extension tooling |
| 7 | `build/typescript-7/node_modules/typescript` | `npm run lint:types` |

TypeScript 7 no longer has the JavaScript API that the tools in the first row need.
It lives in its own package, so `node_modules/.bin/tsc` stays TypeScript 5.
Never call a bare `tsc` in a script, `scripts/type-check-toolchain.spec.ts` fails on it.

The `postinstall` script of the Administration installs the TypeScript 7 toolchain.
An install without development dependencies, such as `--omit=dev`, leaves it out.
To install it by hand, run `npm ci --prefix build/typescript-7`.

## Configuration

`tsconfig.json` serves the TypeScript 5 tools and the editor.
`build/typescript-7/tsconfig.json` extends it and only changes the module settings and adds the content mapper.
Path mappings belong in `tsconfig.json`, both versions read them from there.

## Global components and directives

Templates use most components without an import, because `Shopware.Component` registers them globally.
`src/global-components.d.ts` tells the type check which components and directives exist:

| Registered component | Type |
|---|---|
| Single-file component | Its real type, with props, events and slots |
| Meteor component (`mt-*`) | Its real type from `@shopware-ag/meteor-component-library` |
| Component with a Twig template, `Component.extend` | `TwigComponent`, which accepts every prop, event and slot |

A `TwigComponent` only proves that the name exists.
Extensions can change a Twig component at runtime, so a stricter type would be a guess.
The Meteor wrappers `mt-card`, `mt-datepicker`, `mt-tabs` and `mt-text-editor` have Twig templates, so they are loose, too.

The file is generated.
Run `composer admin:generate-global-components` after you add, remove or migrate a component or directive.
`scripts/generate-global-components/generate-global-components.spec.ts` fails while the file is stale.
A new directive also needs the type of its value in `DirectiveValues` in `src/template-types.d.ts`, the same spec fails without it.

## The content mapper is an alpha version

It is pinned to an exact version, because any new version can report other errors.
Update it on its own, and run `npm run lint:types` with it.

When the content mapper fails on a file, TypeScript reports `TS18069`, `TS18070` or `error vue7:` and leaves out all other type errors.
Fix that error first, more errors may follow.

`lint:types` passes `--runExternalCode`, because TypeScript 7 only starts a content mapper with that flag.

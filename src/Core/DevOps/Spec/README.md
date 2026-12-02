# Spec tooling

Tooling for the behaviour specs under [`specs/`](../../../../../specs/README.md), as described in [the guideline](../../../../../coding-guidelines/core/spec-driven-development.md).

- `spec:check` checks that the specs are well-formed and that their examples are verified by tests.
- The spec reader shows the specs in the browser and updates while someone edits them.

Both use one TypeScript core, so the reader shows exactly what the check sees.
The reader's interface is built with Vue 3 and the [Meteor component library](https://meteor.shopware.com), so it looks and behaves like the Administration, including its light and dark theme.

## Running the reader

The reader only reads files, so it needs neither a database nor a running shop.
It needs Node.js 22.18 or newer.

On a machine with Node.js:

```bash
composer spec:reader
# or
cd src/Core/DevOps/Spec && npm ci && npm run reader
```

Open http://localhost:5180.

Inside the docker-dev container, `composer spec:reader` works the same way:

```bash
docker compose exec web composer spec:reader
```

In a container, `localhost` and port 5180 are not reachable from the host.
There the reader listens on all interfaces and on the storefront watcher's proxy port (`STOREFRONT_PROXY_PORT`, 9998 by default), which docker-dev publishes under the same number, so the printed URL works on the host.
While the storefront watcher runs, that port is taken; set `SPEC_READER_PORT` to another published port.

| Variable | Default | Purpose |
|---|---|---|
| `SPEC_READER_HOST` | `localhost`, `0.0.0.0` in a container | Interface to listen on; use `0.0.0.0` to share the reader in a local network |
| `SPEC_READER_PORT` | `5180`, `STOREFRONT_PROXY_PORT` in a container | Port to listen on |
| `SPEC_READER_SOURCE_URL` | `https://github.com/shopware/shopware/blob/trunk/{path}#L{line}` | Link template for test files and other linked files, e.g. `vscode://file/home/me/shopware/{path}:{line}` |

## What the reader shows

- **Overview**: every registered domain with its areas and specs, their status and how many examples are verified.
- **Spec**: the rendered spec.
  Each rule links the examples that name it, and each example lists the tests that verify it.
  Rules without an example and examples without a test are marked.
- **Gaps**: rules without an example, examples without a test, open questions, specs in discovery and problems in the spec files.
  It works as the agenda of a spec session.

The reader watches `specs/` and updates the open page when a file changes.
Tests are not watched; use "Rescan tests" after adding a spec reference to a test.

## Layout

| Path | Contents |
|---|---|
| `core/` | Parsing specs and domains, scanning tests for references, the check; tests in `*.test.ts` |
| `cli/spec-check.ts` | The command behind `composer spec:check`; `--verbose` lists the tests per example, `--format=json` prints the model |
| `reader/` | The Vue app built with Meteor components; `spec-model-plugin.ts` serves the model at `/api/model` and announces changes with the event from `events.ts` |
| `reader/pages/`, `reader/components/` | The overview, gaps, domain and spec pages, and the pieces they share |
| `reader/lib/markdown.ts` | Renders a spec and connects it with the model: tests per example, examples per rule, links between them |

## Development

```bash
npm ci
npm test            # node --test
npm run typecheck   # vue-tsc
```

The scripts run with Node's built-in TypeScript support, so there is no build step.

# Shopware 6

Shopware is an open-source e-commerce platform with API-first architecture exposing three distinct APIs (Admin, Store, Sync) alongside a built-in Twig-based storefront.
It uses a custom Data Abstraction Layer instead of a traditional ORM, an event-driven extension system replacing decorators, and Flow Builder for business automation.

## Project Structure

```
shopware/
├── src/
│   ├── Core/                     # Business logic & framework
│   ├── Administration/           # Admin UI
│   ├── Storefront/               # Frontend
│   └── Elasticsearch/            # Search integration
├── tests/                        # Test suites
└── bin/console                   # CLI commands
```

## Technology Stack

- **Backend**: PHP 8.2+, Symfony 7, Doctrine DBAL 4
- **Frontend Admin**: Vue 3, Pinia + Vuex, Vite, TypeScript
- **Frontend Storefront**: Twig, Bootstrap 5, Webpack 5
- **Database**: MySQL 8+ / MariaDB 10.11+
- **Search**: OpenSearch 2 / Elasticsearch 8
- **Cache**: Redis (optional), Symfony Cache
- **Testing**: PHPUnit, PHPStan, Jest, Playwright

## Shopware Architecture

### NOT Standard Symfony/Doctrine
- **NO Doctrine ORM** - Uses custom Data Abstraction Layer (DAL)
- **NO QueryBuilder** - Use `Criteria` API instead
- **NO Doctrine Annotations** - Use `EntityDefinition` classes
- **NO Doctrine Repositories** - Use `EntityRepository` with DAL

### Extension Pattern Priority
1. **Prefer Events** - EventSubscriberInterface for most extensibility
2. **Use Decorators Only When** - Event timing doesn't fit

### Three Distinct APIs
- `/api/` - Admin API (full CRUD, admin operations)
- `/store-api/` - Store API (customer-facing, storefront)
- `/api/_action/sync` - Sync API (bulk operations)

## AI Skills

This repo ships Agent Skills under `.agents/skills/`, with `.claude/skills` as a symlink for Claude Code compatibility.
Skills normally match their `description` against the task — best-effort and model-decided, **not guaranteed** — while skills with unattended CI twins require explicit invocation.
The mandatory steps below are therefore stated here, in the always-loaded file, so they apply even when no skill is triggered.

### Definition of Done — mandatory for every significant change

Before you commit or hand work back:
- **Behaviour change ⇒ tests are required.** Admin JS/TS/Vue → follow `shopware-admin-js`; PHP → `shopware-phpunit-tests`.
  Twig-only template changes follow the rule below. Style-only, snippet/translation, and docs-only changes do not need tests;
  still add one when it is useful and follows an established pattern.
- **Twig-only template changes ⇒ never add PHP integration tests just to render or assert Twig output.**
  A direct render without a Storefront request can cache empty request-dependent Twig globals in the shared test kernel and break unrelated later tests.
  Run the Storefront Twig lint; use browser/acceptance coverage when the rendered behaviour needs testing.
- **Behaviour described by a spec in `specs/`? → follow `shopware-spec-implement`.**
  Never weaken or remove an agreed example to make code pass; a spec change needs human review.
  Run `composer spec:check`.
- **Writing a PR title or description? → follow `shopware-pr-hygiene`** — the Shopware PR template is required, not a generic one.
- **Behavioural change, feature, deprecation, or config change? → check `shopware-release-docs`** for RELEASE_INFO / UPGRADE entries.
- **The Administration public API check reports a break? → follow the change pattern its `Fix:` line names**, see [change patterns](coding-guidelines/administration/feature-flags-and-deprecations.md#change-patterns).
  Never make a finding go away by regenerating the snapshot, removing a marker or changing the check.
  A break on purpose is a human decision: stop and ask, and never add an entry to `public-api-accepted-breaks.json` yourself.
- **Touching `.github/workflows/`, `.github/actions/`, or `.github/bin/`? → follow [`.github/AGENTS.md`](.github/AGENTS.md)** — a CI job must never report success without proving the work ran.
- **Asked to commit changes? Commit with a conventional message incl. scope**, e.g. `feat(administration): …`. Never commit without explicitly beeing told to do so.
- **After review feedback or CI failures**, create a follow-up commit; do not amend or force-push unless explicitly asked.
- **Lint every file you touched** per the File Linting table below.

When a task matches a skill, open `.agents/skills/<name>/SKILL.md` and follow it **before** implementing.

### Guidance Skills

- `shopware-knowledge-capture` — saving durable knowledge; routing it to AGENTS, coding guidelines, README, ADR, skills, or local notes.
- `shopware-spec-discovery` — drafting and sharpening behaviour specs under `specs/`.
- `shopware-spec-implement` — implementing an agreed behaviour spec test-first, see `coding-guidelines/core/spec-driven-development.md`.
- `shopware-change-scope` — root-cause analysis, boyscouting, and cleanup scope.
- `shopware-release-docs` — release notes, upgrade notes, developer-facing changelog decisions.
- `shopware-pr-hygiene` — PR templates, conventional titles, review follow-up commits.
- `shopware-php-code` — PHP architecture, API schema, migrations, deprecations, BC-sensitive code.
- `shopware-admin-js` — Administration JavaScript, TypeScript, Vue, ACL, Jest.
- `shopware-experience-studio-icons` — Experience Studio SVG illustrations, shared visual style, YAML illustration declarations, and Meteor fallbacks.
- `shopware-phpunit-tests` — PHPUnit test structure, fixtures, feature flags, coverage, data providers.

Skills can have an optional unattended twin via [GitHub Agentic Workflows](https://github.com/githubnext/gh-aw) at `.github/workflows/<name>.md` + `.github/aw/<name>-policy.md`. Editing or compiling these workflows requires the `gh aw` CLI extension; the current pin lives in [`.github/aw/README.md`](.github/aw/README.md) → "Pinning".

To add a new skill (interactive or unattended), follow the checklist in [`coding-guidelines/core/agent-skills.md`](coding-guidelines/core/agent-skills.md).

## Subtree Guidance

- PHP/server code: use the `shopware-php-code` skill when the task touches PHP architecture, API schema, migrations, deprecations, or BC-sensitive code.
- Administration JS/TS/Vue code: detailed guidance starts at `src/Administration/Resources/app/administration/AGENTS.md`; use the `shopware-admin-js` skill for Admin coding rules.
- Administration UI and snippet text: the Meteor MCP server provides the current components, tokens, icons and content guidelines, see `src/Administration/Resources/app/administration/AGENTS.md`.
- PHPUnit tests: use the `shopware-phpunit-tests` skill.
- CI workflows, composite actions, and automation scripts: local rules in `.github/AGENTS.md`, rationale and examples in `coding-guidelines/core/ci-workflows.md`.
- More specific nested `AGENTS.md` files add local rules for their subtree.

## Coding Guidelines

**MANDATORY**: All code must follow the guidelines in `coding-guidelines/`.

### Writing Markdown

This rules apply to every file with the ending `*.md`.

- Put a blank line before and after every heading
- Put only one sentence into one line.
  Add a line break after the sentence ends.
  If a sentence is getting too long, it is possible to add a line break after a comma or semicolon.
- Indent continuation lines inside list items to align with the item's content (2 spaces for - ), instead of relying on lazy continuation lines.
- Do not add a line break in the middle of a sentence, without a punctuation sign before it.
- Add an empty line before a code example enclosed with code fences.

## Snippets & Translations

German snippets differ in register between the two UIs.
The Administration addresses the user informally ("Du"), the Storefront formally ("Sie").
Keep each domain consistent when adding or editing `de` snippets.

Snippet files are named by language, not locale: `en.json` / `de.json` in the Administration, `storefront.en.json` / `storefront.de.json` in the Storefront.
Locale-specific names such as `en-GB.json` or `storefront.de-DE.json` are the legacy scheme;
do not create them, and do not use them in tests, fixtures, or examples unless the test deliberately covers the legacy loader.

Pluralized snippets use two forms, `singular | plural`, when the zero case reads the same as the plural case.
Only add the explicit three-form `zero | singular | plural` variant when the zero case needs its own wording (for example "No products").

```json
"buttonAddProducts": "Add {count} product | Add {count} products"
```

## File Linting

**MANDATORY**: All code must be linted according to the following table.

| File Type              | Check Command                 | Fix Command                                  |
|------------------------|-------------------------------|----------------------------------------------|
| **PHP** (.php)         | `composer cs`                 | `composer cs-fix`                            |
| **PHP** (types)        | `composer phpstan`            | N/A - must fix manually                      |
| **JS/TS/Vue** (Admin)  | `composer eslint:admin`       | `composer eslint:admin:fix`                  |
| **JS/TS** (Storefront) | `composer eslint:storefront`  | `composer eslint:storefront:fix`             |
| **SCSS**               | `composer stylelint`          | `composer stylelint:[admin\|storefront]:fix` |
| **Twig** (Storefront)  | `composer ludtwig:storefront` | `composer ludtwig:storefront:fix`            |
| **Snippets**           | `composer translation:lint`   | Manual fix required                          |
| **Prettier** (Admin)   | `composer format:admin`       | `composer format:admin:fix`                  |
| **Dead code** (Admin)  | `composer fallow:admin`       | N/A - remove the unused code                 |
| **GitHub Actions**     | `composer lint:actions`       | `composer lint:actions:fix`                  |
| **Specs** (`specs/`)   | `composer spec:check`         | Manual fix required                          |
| **Spec tooling** (`src/Core/DevOps/Spec`) | `npm --prefix src/Core/DevOps/Spec run typecheck` and `npm --prefix src/Core/DevOps/Spec test` | Prettier with the Administration config |
| **JS/TS** (`.github`)  | `composer lint:github-scripts` | `composer lint:github-scripts:fix`          |

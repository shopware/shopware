# Spec-driven development

Knowing what to build, and proving that what was built does what we agreed, is the key to modern software engineering and AI automation.
A behaviour spec is where product, UX and engineering agree on the expected behaviour before code is written.
It lives in the repository next to the code, and its examples run as tests.

The decision is recorded in [the ADR](../../adr/2026-12-02-spec-driven-development.md).
The specs themselves live in [`specs/`](../../specs/README.md).

## The flow

```mermaid
graph LR
    D["Discovery<br/>PM, UX, engineering<br/>research, prototypes"]
    S["Spec agreed<br/>reviewed spec change"]
    I["Implementation<br/>human or agent<br/>tests first"]
    V["Validation<br/>spec:check, CI,<br/>fixed review rules"]
    R(["Released"])
    D --> S --> I --> V --> R
    I -. "spec is wrong or unclear" .-> D
    V -. "behaviour does not match" .-> I
```

1. **Discovery.**
   PM, UX and engineering work out the problem and the solution together.
   Prototypes are cheap, so use them to test ideas before committing to them.
   The spec starts here with status `exploring` and grows along with the prototypes.
2. **Spec agreed.**
   The examples are concrete enough that someone who was not in the discovery can implement them.
   The spec moves to `agreed` in a change that a human reviews.
3. **Implementation.**
   A human or an agent writes failing tests for the examples first, then the code.
   The implementation does not change the meaning of an `agreed` example.
4. **Validation.**
   `composer spec:check` proves that every example has a test, and CI proves that the tests pass.
   Human review focuses on spec changes and on the [fixed review rules](#what-always-needs-a-human), not on every line of code.
5. **Released.**
   Once every example has a test, the spec moves to `implemented`.

When implementation finds that an example is wrong, incomplete or contradicts another one, it goes back to discovery.
It does not get fixed in the code and explained in the PR description.

## What goes where

| Artifact | Answers | Written by | Lives in |
|---|---|---|---|
| Behaviour spec | What can someone do, which rules hold, what does it look like in concrete cases? | Product, UX and engineering together | `specs/<domain>/<area>/<feature>.md` |
| ADR | Which technical option did we choose, and why not the others? | Engineering | `adr/` |
| Module principles | Which technical rules must the code keep, and which test pins each one? | Engineering | for example [ContentSystem principles](../../src/Core/Framework/ContentSystem/docs/principles/README.md) |
| Design spec and prototypes | How does it look and feel: layout, colours, icons, wording, shortcuts? | UX | where it already lives; the spec links to it |
| Research and evidence | Why do we believe this is the right problem and solution? | Product, UX | where it already lives; the spec links to it |
| Reference docs | How does the code work? | Engineering | next to the code |

A spec states behaviour, not implementation.
When an example needs a class or table name to be understood, the rule probably belongs in an ADR or a principle file.
A spec links to principles and ADRs instead of repeating them.
The same holds for the design: a spec states what a user can do and learn, and links to the design that shows how, see [Behaviour or design](#behaviour-or-design).

## Spec status

| Status | Meaning | `spec:check` | Changed by |
|---|---|---|---|
| `exploring` | Discovery is ongoing; examples may change at any time. | not checked for coverage | anyone |
| `agreed` | Product, UX and engineering agreed on the examples; implementation may start. | a missing test is a warning | reviewed change |
| `implemented` | Every example has a test. | a missing test is an error | reviewed change |
| `retired` | The capability was removed; the file stays as a record. | a test that still references it is an error | reviewed change |

## Writing a spec

Start from [`specs/_template.md`](../../specs/_template.md).

### Where a spec lives

A spec sits at `specs/<domain>/<area>/<feature>.md`, as described in [`specs/README.md`](../../specs/README.md#layout).

- The **domain** is a product domain a merchant would recognise, such as `content` or `checkout`.
  It is not a team, a `#[Package]` or a code namespace, so a reorganisation does not move specs.
- The **area** is a coherent part of the domain, such as `experience-studio`.
- The **feature** is one capability per file.
- `specs/<domain>/README.md` registers the domain and lists its areas.
- A feature that spans several domains lives in the domain where its user starts, and links to related specs of the other domains.

### How big a spec is

A spec describes a feature with its own rules, not a pull request, a ticket or a single configuration item.

- **Cut by feature, not by change.**
  A pull request adds or changes examples in one or more existing specs.
  It only creates a new spec when it introduces a new feature.
- **Describe the rules all items share, not each item.**
  Individual presets, element types or filters are declared in their own files, and those declarations are their reviewed description.
  The spec for layout presets states how every preset behaves; it does not describe the category page preset.
  When product cares which items exist, state that as one rule.
- **Merge examples that differ only in data.**
  Two examples that only swap one preset or element for another are one example.
- **Split a spec that has several goals.**
  A spec whose goal needs "and" to cover unrelated users or problems, or that grows past about 25 examples, is probably two features.
- **Split off what is not decided yet.**
  When the rules of one part all wait for the same open decision, such as what a workspace is, that part is a spec of its own.
  The rest can then be agreed and built without it.
- **Keep the delivery plan out.**
  Stages, milestones and the order of pull requests belong in the ticket.
  A spec says what is true once the feature exists, and its out-of-scope section says what is not part of it.
- **Keep elements out of the features that use them.**
  The layout presets spec does not describe the filter panel, even though a preset contains one.
  Each element with business rules of its own gets its own spec.

### Contents of a spec

- **Goal.**
  Who needs what, in two to four sentences.
  State the requirement from the user's perspective: what a merchant, shopper or integrator needs to do or to know, and what that gives them.
  Do not argue from the current state of the application.
  "Today these tasks are spread over a wizard and a modal" describes the application, not the user, and it is wrong the day the feature ships, while the spec stays as the record of what was decided.
  Write "Merchants need to do every task right on the item, and to know what a change affects before they confirm it" instead.
  What exists at the moment belongs in the linked ticket or research, and in an open question when it affects a rule.
- **Business rules.**
  Numbered `R1`, `R2`, … within the file.
  Add a "Why" line when the reason is not obvious.
  The reason is what stops a later change from removing the rule by accident.
- **Examples.**
  Each example is a level-three heading that starts with its ID, followed by Given, When and Then lines.
  Use concrete values ("Summer Shoes", "page 99"), not placeholders.
  Describe what someone outside the code can observe: a merchant in the Administration, a shopper in the Storefront, a client of the Store API.
- **Terms** is optional.
  It defines the words of the feature, so that each rule and example uses the same word for the same thing.
- **Out of scope** prevents someone from building what nobody asked for.
- **Open questions** must be empty before a spec moves to `agreed`, or each must say why it does not block.
  Number them `Q1`, `Q2`, … within the file, so that a rule, a review comment or a meeting note can refer to "ES-OVERVIEW Q4".
  A question keeps its number: remove an answered question, do not renumber the others, and give a new question the next number that was never used.

### Behaviour or design

Most features of the Administration and the Storefront are visible, so "is it visual?" does not tell behaviour from design.
A design spec or a prototype is often the starting point of a spec, and copying its details makes the spec a second design document.
Ask three questions of every rule and example:

1. **If design changes this, is a user's need unmet, or is only the spec wrong?**
   When the status moves from a coloured dot to a badge, no merchant loses anything.
   When the usage count stops including the products that fall back to the default template, the default looks unused and someone deletes it.
2. **Can the rule name what the user can do or learn, without naming the widget?**
   "Before deleting, the merchant learns how many products are still assigned" is behaviour.
   "The confirming button is red and reads Delete template" is the design of that behaviour.
3. **Who owns the decision?**
   Layout, order, colours, icons, exact wording and shortcuts belong to UX and live in the design spec.
   Link it in the front matter and name it under out of scope, do not copy it.

Interaction is behaviour when users rely on it: that the editor returns to the list as it was left, or that a selection is cleared when the view changes.
A detail of the design becomes a rule when a need depends on it, for example a legal text that must be shown word for word; the rule's "Why" line then says so.

A spec that fixes the design pays for it.
Every design iteration becomes a reviewed spec change, its examples can only be verified by asserting layout in a browser, and the rules that matter are hard to find between the ones that do not.

### Language

Product, UX, engineering and agents read a spec, and English is a second language for many of them.
Write a spec in plain English, as [Simplified Technical English](https://en.wikipedia.org/wiki/Simplified_Technical_English) does for technical manuals.

- **Write short sentences.**
  A sentence in a goal or a rule has 25 words at most, and a Given, When or Then line has 20 words at most.
  Each sentence says one thing.
- **Say who does what.**
  Use the active voice and the present tense: "The Overview shows the status", "The merchant deletes the page".
  Do not write "the status is shown" or "they are told".
- **Use one word for one thing.**
  When the spec calls something an "item", it is an "item" in each rule and each example, not a "layout", an "entry" or an "element".
  Define the words of the feature in a `## Terms` section and use them exactly as defined.
- **Use the words a merchant uses.**
  Use simple verbs: show, list, open, select, add, remove, delete, ask, tell.
  Do not use words from the code or from tech writing, such as "entity", "state", "persist", "toggle", "handle", "support", "surface" or "ensure".
- **Put the condition first.**
  Write "When the merchant selects a view, the Overview clears the search", not "Selecting a view clears the search".
- **Repeat the noun.**
  Write "the merchant" again instead of "they" or "it" when more than one person or thing is in the sentence.
- **Keep the sentence structure simple.**
  Do not use semicolons, brackets or dashes to add a second thought; write a second sentence.
  Use a list when a sentence names more than three things that each need an explanation.
- **Leave out filler.**
  Do not write "in order to", "seamlessly", "simply" or "as needed".

Read each rule aloud once.
When it does not sound like something you would say to a merchant, rewrite it.

### Questions to clarify

A draft is underspecified until these questions are answered or explicitly out of scope.
Ask them during discovery; an answer becomes a rule, an example, an out-of-scope line or an open question.

| Topic | Ask |
|---|---|
| Users and permissions | Who does this: merchant, shopper, API client, app? What happens without the permission? |
| Errors and limits | What happens on invalid input, missing data, an empty list, the largest realistic amount? |
| Languages and channels | Does it differ per language, currency, sales channel or customer group? |
| Lifecycle | What happens on update, delete, deactivation, or when something it depends on disappears? |
| Extensibility | Can apps or plugins add to it or change it, and what must they not be able to break? |
| Existing behaviour | Does it replace or change something merchants already rely on, such as stored data or shared links? The answer becomes a rule or an example about what happens to it, not a reason in the goal. |
| Observability | How does the user notice success or failure? |

### Before a spec moves to `agreed`

The spec's reviewers check the spec itself, the way tests check code.

- [ ] The goal names who needs what, from the user's perspective, without describing the solution or the current state of the application.
- [ ] Every rule has at least one example, or says why it cannot have one.
- [ ] Every example names its rules on a `Rule:` line.
- [ ] Examples use concrete values and describe what someone outside the code observes.
- [ ] The spec is written in plain English, as described in [Language](#language): short active sentences, one word for one thing.
- [ ] No example names a class, method, table or other implementation detail.
- [ ] No rule or example fixes layout, order, colour, icon, exact wording or shortcut, unless a user's need depends on it, as described in [Behaviour or design](#behaviour-or-design).
- [ ] Each example could fail: it states an outcome that a wrong implementation would not produce.
- [ ] The questions to clarify are answered, out of scope, or recorded as open questions.
- [ ] Every open question says why it does not block.
- [ ] The spec has the size of one feature, as described in [How big a spec is](#how-big-a-spec-is).

`composer spec:check` checks the structural points; the reviewers judge the rest.

### IDs

- A spec ID is uppercase words joined by hyphens, starting with a short code for the area, for example `ES-PRESETS` for the layout presets of the Experience Studio.
- IDs do not encode the path, so a spec can move to another domain or area without touching its tests.
- An example ID is the spec ID plus a three-digit number, for example `ES-PRESETS-013`.
- IDs are never renumbered or reused.
  To remove an example, delete it and remove the references in its tests in the same PR.
  To change an example's meaning, delete it and add a new one with the next free number.
  Rewording that keeps the meaning keeps the ID.

## Verifying examples with tests

A test claims that it verifies an example by referencing the example ID.

PHPUnit:

```php
#[Group('spec:ES-PRESETS-013')]
public function testRejectsCircularReference(): void
```

Jest:

```ts
it('inserts a preset at the root through a single insert-preset mutation @spec:ES-PRESETS-003', async () => {
```

Playwright:

```ts
test('Merchant inserts the media and text preset', { tag: '@spec:ES-PRESETS-003' }, async ({ AdminPage }) => {
```

Run all tests of one example with `vendor/bin/phpunit --group spec:ES-PRESETS-003`, `jest -t @spec:ES-PRESETS-003` or `playwright test --grep @spec:ES-PRESETS-003`.

A reference only counts where the test runner can select a test with it:

- In PHPUnit, the `#[Group]` attribute sits on a test method or on the test class.
- In Jest and Playwright, the tag sits in the title or the tag option of an `it`, `test` or `describe` call, not in the test body.
- References in comments and in skipped tests (`it.skip`, `xit`, `describe.skip`, `test.fixme`, `it.todo`) do not count.

The check reads the test files as text and does not run them.
A test that is skipped at runtime, for example with `markTestSkipped()`, still counts, so CI has to show that the tests ran and passed.

Choose the lowest test level that can observe the behaviour, as described in [the test pyramid ADR](../../adr/2023-02-13-follow-test-pyramid.md).
A rule about rendered Storefront markup that needs a real browser, such as a breakpoint, belongs in a Playwright test.
Do not add PHP integration tests only to render Twig output, as [AGENTS.md](../../AGENTS.md) explains.

An example may have several tests, for example one per layer.
A test should only reference an example when it fails if the example does not hold.
A test that merely touches the same code does not count.

### `composer spec:check`

The check reads every spec under `specs/` and every test that references an example.

- It fails when a test references an example that no spec declares, which catches a removed or renamed example.
- It fails when an `implemented` spec has an example without a test, and warns for an `agreed` spec.
- It fails on malformed specs: missing front matter, duplicate IDs, examples that do not belong to the file's spec ID.
- It fails on an open question without an ID, and on an open question ID that is used twice.
- It fails on a spec outside `specs/<domain>/<area>/<feature>.md`, under an unregistered domain, or in an area the domain does not list.
- It warns when a rule of an `agreed` or `implemented` spec has no example, and fails when an example names a rule the spec does not declare.
- It warns when a goal argues from the current state of the application with a phrase such as "today", "currently" or "no longer".
  The list of phrases is short, so a goal without a warning can still describe the application instead of the user; the reviewers judge that.

Use `composer spec:check -- --verbose` to list every example with the tests that verify it, and `--format=json` to get the whole spec model.
The check is implemented in [`src/Core/DevOps/Spec`](../../src/Core/DevOps/Spec/README.md), which it shares with the spec reader.

## Changing a spec

A spec is the contract of what is implemented, so changing it changes what the product does.

- A spec change always needs a human reviewer, see [What always needs a human](#what-always-needs-a-human).
  The spec does not record who agreed on it; the git history does.
- An agent may propose a spec change, but it never weakens or removes an `agreed` example to make its own code pass.
  When an example cannot be met, the agent stops and reports why.
- Commit a spec change separately from the code that implements it.
  A reviewer then sees the decision and its implementation as two steps.
- A spec-only PR uses the `docs` type with the area as scope, for example `docs(experience-studio): agree category page presets spec`.

## What always needs a human

The following changes always need a human reviewer, however the code was written.
The list is fixed on purpose: whether a change is risky is not a decision we leave to the agent that wrote it.

- Behaviour specs (`specs/`)
- Public contracts: Store API and Admin API schemas, events, extension points, the Administration public API snapshot
- Authentication, authorization and ACL privileges
- Payment and checkout calculations
- Data models and migrations
- ADRs and module principle files

Everything else is validated primarily by automated checks: tests derived from the spec, static analysis, and the security, performance and architecture checks of `sw-review`.

## Working on a spec together

Product and UX do not need GitHub or a development setup to work on a spec.
A spec session works offline, with one person at the keyboard:

1. Someone with a local Shopware checkout starts the spec reader with `composer spec:reader` and shares the screen.
   How to run it in the container is described in [the reader's README](../../src/Core/DevOps/Spec/README.md#running-the-reader).
2. The reader's gaps page is the agenda: open questions, rules without an example, examples without a test and specs in discovery.
3. The person at the keyboard refines the spec with an agent, using `shopware-spec-discovery`.
   The reader updates the open page with every change, so everyone reads the rendered spec, not the Markdown source.
4. After the session, the person commits the spec change, and it goes through review like any other change.

How spec changes reach review is still open for the pilot, because product and UX do not work in pull requests and the repository is public.

## Working with agents

- [`shopware-spec-discovery`](../../.agents/skills/shopware-spec-discovery/SKILL.md) helps turn an idea, a ticket or a prototype into an `exploring` or `agreed` spec.
- [`shopware-spec-implement`](../../.agents/skills/shopware-spec-implement/SKILL.md) implements an `agreed` spec test-first and keeps the spec, tests and code in step.

## Measuring the pilot

The Experience Studio is the pilot area.
Next to the time from ticket to PR, the pilot tracks:

- **Idea to validated feature**: time from the first `exploring` commit of a spec to the release that contains all its examples verified.
- **Rework from requirements**: PRs and commits that change an `agreed` example after implementation started, and bugs whose root cause is a missing or wrong example.

Both can be read from the git history of `specs/` and from issue labels.

## Planned CI enforcement

These are not wired up yet and are tracked as follow-ups of the pilot:

- Run `composer spec:check` in CI.
- Add the paths of [What always needs a human](#what-always-needs-a-human) to `.codeowners` as required reviewers.
- Let `sw-review` flag a PR that changes an `agreed` example in the same PR as code, and check the diff against the examples it references.

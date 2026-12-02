---
title: Spec-driven development with executable behaviour specs
date: 2026-12-02
area: framework
tags: [process, testing, agents, specs, experience-studio]
---

## Context

Coding agents write a growing share of our code, and writing code is no longer the bottleneck.
The bottlenecks are now on both sides of it:

- **Knowing what to build.**
  Features usually start without a well-defined ticket.
  Discovery is where PM, UX and engineering need to think critically together, and its result is often scattered across tickets, chats and documents.
- **Knowing that what was built is right.**
  When a human has to read every line of AI-written code, review becomes the new queue.
  An agent that is only measured by green tests can also loosen the expectation instead of fixing the code.

We already have the parts for engineering rules.
ADRs record technical decisions, and the Content System keeps [principle files](../src/Core/Framework/ContentSystem/docs/principles/README.md) whose rules are each pinned by a test.
What we lack is the same for product behaviour: a versioned record of what merchants and shoppers can do, which PM, UX and engineering agree on together, and which runs as tests.

## Decision

We introduce behaviour specs as the handover from discovery to development.

- A spec is a Markdown file under `specs/<domain>/<area>/<feature>.md` with YAML front matter (`id`, `title`, `status`, `links`), a goal, numbered business rules, Given/When/Then examples, out of scope and open questions.
- The domain is a product domain a merchant would recognise, such as `content`, `catalog` or `checkout`.
  `specs/<domain>/README.md` registers it with its title and its areas, and `spec:check` rejects specs outside a registered domain and area.
- Every example has a stable ID, for example `ES-PRESETS-013`.
  Tests reference it with `#[Group('spec:…')]` in PHPUnit and `@spec:…` in Jest and Playwright.
  We do not introduce Gherkin or a BDD runner; examples are verified in the test stacks we already have.
- `composer spec:check` fails when a test references an unknown example, and when an `implemented` spec has an example without a test.
- A spec moves through `exploring`, `agreed`, `implemented` and `retired`.
  A spec is the contract of what is implemented, so every change to an `agreed` or `implemented` spec needs human review.
- A fixed list of change types always needs a human reviewer: specs, public contracts, auth and ACL, payment, data models and migrations, ADRs and principles.
  The agent that wrote a change does not decide whether it needs a human.
- Two agent skills support the flow: `shopware-spec-discovery` drafts and sharpens specs, and `shopware-spec-implement` implements an agreed spec test-first without changing its examples.
- A local spec reader (`composer spec:reader`) shows the specs, their gaps and the tests behind each example, and updates while a spec is edited.
  It lets product, UX and engineering work on a spec in a shared session without GitHub or a development setup of their own.
  The check and the reader share one TypeScript implementation under `src/Core/DevOps/Spec`, so they cannot disagree about a spec.

The Experience Studio and the Content System are the pilot area, starting with [layout presets](../specs/content/experience-studio/layout-presets.md).
The process is described in [coding-guidelines/core/spec-driven-development.md](../coding-guidelines/core/spec-driven-development.md).

### Alternatives considered

- **Gherkin `.feature` files with Behat or playwright-bdd.**
  Directly executable, but every step needs a step definition, it adds a toolchain, and business rules that are not UI flows read poorly as steps.
  We can still generate Gherkin from the Markdown examples later if a team wants it.
- **Specs in tickets or an external tool.**
  They are not versioned with the code, an agent cannot read them reliably, and nothing checks that the code still matches them.
- **GitHub Spec Kit.**
  Spec Kit drives one feature from idea to code inside an agent session: a spec, a plan and tasks per feature, which are per-change artifacts unless a team decides otherwise.
  We need the opposite emphasis: long-lived specs organised by product domain, examples linked to tests and checked deterministically, and human review of spec changes.
  Spec Kit links no requirement to a test, its per-feature folders are shaped like pull requests, and it would bring its own CLI and a second `specs/` layout next to our skills.
  We adopted two of its ideas instead: a fixed set of questions to clarify a draft, and a quality checklist for a spec before it is agreed.
- **Specs next to each module.**
  Close to the code, but a feature often spans Core, Administration and Storefront, and PM and UX should not need to know the code layout to find a spec.
- **Owners per domain or spec, and approval by the product owner.**
  Names and teams go stale, and keeping them current is overhead that nobody checks.
  The spec is the contract of what is implemented; who agreed on it does not change that, and the git history records it.
- **Domains by team (`#[Package]`) or by code namespace.**
  Team areas move with reorganisations, and code namespaces are technical and group unrelated features.
  Product domains are stable and readable for PM and UX.

## Consequences

- PM and UX work in pull requests on Markdown files in the repository.
  This needs onboarding, and the pilot should show whether it works for them.
- Reviews shift from reading every line of code towards reviewing spec changes and the fixed list of sensitive changes.
  This only holds once CI runs `spec:check` and `.codeowners` requires a human reviewer for spec changes, which are follow-ups of the pilot.
- A spec has to be cut by feature, not by pull request.
  A first pilot spec followed the listing presets PR and mixed three features: two individual presets, the filter panel element and listing pagination.
  Cut by feature, the layout presets spec has 15 examples, all verified by existing tests across the server, the API and the Administration.
- Writing specs for existing features after the fact surfaces untested behaviour.
  The first backfill of the filter panel found a rule, that shared filter links keep narrowing the listing, which a test's docblock states but no test asserts.
- Next to the time from ticket to PR, the pilot measures the time from idea to validated feature and the rework caused by unclear or wrong requirements.

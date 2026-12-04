---
name: shopware-spec-discovery
description: >
  Draft or sharpen a Shopware behaviour spec under specs/. Use when the user says
  "write a spec", "draft a spec for this feature", "turn this ticket into a spec",
  "what should this feature do", "let's do discovery", "help me define the requirements",
  "spec this prototype", "backfill a spec for this existing feature", or asks to add,
  reword, or review examples, business rules, or open questions of a spec. Not for
  implementing an agreed spec (use shopware-spec-implement), ADRs, or PR text.
license: MIT
---

# Shopware Spec Discovery

Help product, UX and engineering agree on behaviour before code is written.
Read [coding-guidelines/core/spec-driven-development.md](../../../coding-guidelines/core/spec-driven-development.md) first; it defines the format, IDs and statuses.

## Your role

You are the critical counterpart in discovery, not a scribe.
The human decides what the product does; you make sure the spec is complete, concrete and testable.

## Workflow

1. **Find the starting point.**
   Read the idea, ticket, prototype or existing code the user points to.
   Check `specs/README.md` for an existing spec of the capability, and extend it instead of creating a second one.
   Decide the feature boundary as described under "How big a spec is" in the guideline: a spec covers a feature, not a pull request or a single preset, element or filter.
2. **Ask before you write.**
   Go through "Questions to clarify" in the guideline and ask the ones whose answers would change the rules or examples.
   Ask a few at a time, most important first; do not invent answers.
   Write each answer back into the spec as a rule, an example, an out-of-scope line or an open question.
3. **Draft from the template.**
   Copy `specs/_template.md` to `specs/<domain>/<area>/<feature>.md` with status `exploring`.
   Pick the domain and area from `specs/README.md` and the domain's `README.md`; propose a new domain or area to the user instead of inventing one.
   Write rules with a "Why" line, and examples with concrete values that someone outside the code can observe.
4. **Challenge the draft.**
   For each rule, look for the example that would break it: empty input, the boundary value, a second language, a second sales channel, missing permissions, an app or plugin extending it.
   Add the missing examples or record them as open questions.
5. **Link, do not copy.**
   Link research, designs, prototypes and ADRs in the front matter.
   When a rule is technical (classes, tables, caching), propose it for an ADR or a principle file instead.
6. **Check it.**
   Run `composer spec:check` (inside the app container) and fix every error and every "rule has no example" warning.
   Walk through "Before a spec moves to `agreed`" in the guideline and report each point that does not hold yet.
   Name every example with a `Rule:` line.

## Backfilling a spec for existing behaviour

- Derive rules from what the product should do, not from what the code happens to do.
  Ask the user when the code's behaviour might be accidental.
- Reference existing tests with `#[Group('spec:<ID>')]` or `@spec:<ID>` only when the test fails if the example does not hold.
- Report examples without a test as gaps; do not tag a loosely related test to make the coverage look complete.

## Rules

- Never move a spec to `agreed` or `implemented` yourself; a human does that in a reviewed change.
- Never renumber or reuse example IDs.
- Keep implementation details out of examples.
- Follow the Markdown rules in `AGENTS.md`.

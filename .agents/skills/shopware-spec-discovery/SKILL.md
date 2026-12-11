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
   Write the goal as the requirement of its user: who needs to do or know what, and what that gives them.
   Never justify the goal with the current state of the application ("Today …", "currently …", "… only offers …"), even when the ticket, the prototype or the code you started from is written that way.
   Turn each such sentence into the need behind it: "Today nothing says what a change affects" becomes "Merchants need to know what a change affects before they confirm it".
   Write rules with a "Why" line, and examples with concrete values that someone outside the code can observe.
4. **Separate behaviour from design.**
   A ticket with a design spec or a prototype tempts you to transcribe it; do not.
   Ask the three questions under "Behaviour or design" in the guideline of every rule and example.
   Write what the user can do or learn, and leave out the widget, the order, colours, icons, exact wording and shortcuts.
   Link the design in the front matter and name it under out of scope.
   Leave stages and milestones in the ticket, and propose a spec of its own for a part whose rules all wait for the same open decision.
5. **Challenge the draft.**
   For each rule, look for the example that would break it: empty input, the boundary value, a second language, a second sales channel, missing permissions, an app or plugin extending it.
   Add the missing examples or record them as open questions.
6. **Write plain English.**
   Follow "Language" in the guideline: sentences of 25 words at most, active voice, present tense, the condition first, one word for one thing.
   Say who acts: "The Overview shows …", "The merchant selects …".
   Do not write like a product announcement or a technical paper; write what you would say to a merchant.
   Read the finished spec once only for its language, and rewrite each sentence that needs a second reading.
7. **Link, do not copy.**
   Link research, designs, prototypes and ADRs in the front matter.
   When a rule is technical (classes, tables, caching), propose it for an ADR or a principle file instead.
8. **Check it.**
   Run `composer spec:check` (inside the app container) and fix every error, every "rule has no example" warning and every warning about the goal.
   Walk through "Before a spec moves to `agreed`" in the guideline and report each point that does not hold yet.
   Name every example with a `Rule:` line.

## Backfilling a spec for existing behaviour

- Derive rules from what the product should do, not from what the code happens to do.
  Ask the user when the code's behaviour might be accidental.
- Write the goal as the user's requirement here as well, not as a description of the feature that exists.
- Reference existing tests with `#[Group('spec:<ID>')]` or `@spec:<ID>` only when the test fails if the example does not hold.
- Report examples without a test as gaps; do not tag a loosely related test to make the coverage look complete.

## Rules

- Never move a spec to `agreed` or `implemented` yourself; a human does that in a reviewed change.
- Never renumber or reuse example IDs.
- Give each open question an ID (`Q1`, `Q2`, …), keep the IDs of the other questions when you remove an answered one, and refer to a question by its ID.
- Keep implementation details out of examples.
- Keep the design out of rules and examples, unless a user's need depends on it.
- Write short, active sentences with the words a merchant uses, and use one word for one thing.
- Keep the current state of the application out of the goal; it states what the user needs.
- Follow the Markdown rules in `AGENTS.md`.

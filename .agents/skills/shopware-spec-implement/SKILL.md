---
name: shopware-spec-implement
description: >
  Implement a Shopware behaviour spec from specs/ test-first. Use when the user says
  "implement this spec", "implement ES-PRESETS", "make example ES-PRESETS-013 pass",
  "close the spec gaps", "add tests for the uncovered examples", or points to a spec
  file or example ID and asks for code. Also use when a change touches behaviour that
  an agreed spec describes. Not for drafting or changing a spec (use
  shopware-spec-discovery), or for PR text.
license: MIT
---

# Shopware Spec Implement

Turn the examples of an `agreed` spec into tests and code, without changing what was agreed.
Read [coding-guidelines/core/spec-driven-development.md](../../../coding-guidelines/core/spec-driven-development.md) first.

## Workflow

1. **Read the spec and its links.**
   Read the whole spec, including out of scope and open questions, and the principle files and ADRs it links.
   Run `composer spec:check -- --verbose` (inside the app container) to see which examples already have tests.
2. **Stop on unclear examples.**
   If an example is ambiguous, contradicts another example or a principle, or cannot be met, stop and report it.
   Do not resolve it in code and do not edit the example.
3. **Write failing tests first.**
   For each example in scope, write a test at the lowest level that can observe the behaviour, and reference the example ID:
   `#[Group('spec:<ID>')]` in PHPUnit, `@spec:<ID>` in Jest and Playwright test titles or tags.
   Follow `shopware-phpunit-tests` or `shopware-admin-js` for the test itself.
   Run the tests and confirm they fail for the right reason.
4. **Implement.**
   Follow `shopware-php-code`, `shopware-admin-js` or `shopware-storefront-component` for the code.
   Make the tests pass without changing them to fit the code.
   If the code area you are working in has a principle file, or coding guidelines, check it for rules that apply to the implementation.
5. **Validate.**
   Run `composer spec:check`, the touched test suites, and the linters from the File Linting table in `AGENTS.md`.
6. **Report.**
   List each example in scope with the tests that verify it, any example you could not meet and why, and every change that falls under "What always needs a human" in the guideline.

## Rules

- Never edit, weaken, renumber or delete an example of an `agreed` or `implemented` spec.
  Propose a spec change to the user instead; it changes the contract and needs human review.
- Never tag a test with an example it does not verify.
- Do not change a spec's status; a human does that in a reviewed change.
- When you also need a spec change, keep it in a separate commit from the code.

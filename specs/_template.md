---
# Copy to specs/<domain>/<area>/<feature>.md.
# Unique, uppercase, never reused. Prefix of every example ID in this file.
id: AREA-CAPABILITY
title: Capability name
# exploring | agreed | implemented | retired
status: exploring
links:
  # Research, interviews, prototypes, designs, tickets, ADRs. Link, do not copy.
  - https://example.com
---

# Capability name

## Goal

Who has which problem, and what changes for them once this exists.
Two to four sentences, no solution details.

## Business rules

Each rule states one thing that is always true.
Add a "Why" line when the reason is not obvious, because the reason is what keeps the rule from being changed by accident.

- **R1** A rule.
  Why: the reason.

## Examples

Each example is concrete and observable from the outside: what a merchant, shopper or API client does and sees.
Every rule needs at least one example, and every example names its rules on a `Rule:` or `Rules:` line.
Do not describe classes, methods or tables.
Never renumber or reuse an ID; retire an example by deleting it, and add a new one with a new ID.

### AREA-CAPABILITY-001: A short sentence that states the outcome

Rule: R1

- Given a starting state
- When someone does something
- Then something observable happens

## Out of scope

What this spec deliberately does not cover, so nobody builds it by accident.

## Open questions

Questions that must be answered before the spec can move to `agreed`.

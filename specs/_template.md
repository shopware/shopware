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

Who needs what, and what they can do once this exists.
State the need from the user's perspective, so it stays true after the feature shipped.
Do not argue from how the application works at the moment ("Today, merchants have to …"); link the ticket or research that describes it instead.
Two to four sentences, no solution details.

## Terms

Optional.
Define the words of this feature, and use each word for one thing only.

- **Term**: what it means.

## Business rules

Each rule states one thing that is always true: what a user can do or learn.
Leave out the widget, order, colour, icon, wording or shortcut that shows it, and link the design instead.
Write short sentences in the active voice that say who does what: "The merchant deletes the page", "The list shows the status".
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
Each question has a number that it keeps: remove an answered question, and do not renumber the others.
Say which rules the question blocks, or why it does not block.

- **Q1** A question?
  Blocks R1.

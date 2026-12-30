---
title: Restrict unsafe Twig object methods
issue: GHSA-p2rr-2xvw-f4qh
---

# Core

* Changed Twig method access to block direct magic-method and deserialization calls, including on extension-provided objects.
* Changed Twig method restrictions to cover Closure factories and rebinding, iterator callback sorting, and Symfony string regular-expression replacements while preserving Twig arrow callbacks, implicit string conversion, and method-named array keys.

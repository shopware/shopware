# 6.6.10.34 (upcoming)

## Security Fixes

### Twig restricts unsafe object methods

Twig templates can no longer call magic methods starting with `__`, or `unserialize()`, on objects.
Move object initialization into PHP and pass the initialized objects to templates.
Direct calls to `Closure::fromCallable()`, `bind()`, `bindTo()` and `call()` are also restricted.
Pass arrow functions directly to supported Twig filters or collection methods instead of calling `__invoke()`.
Direct `uasort()` and `uksort()` calls on `ArrayIterator` and `ArrayObject` are restricted.
Use the result of the Twig `sort` filter with an arrow function to sort values.
Sort by key in PHP before passing data to templates.
Direct `replaceMatches()` calls on Symfony string objects are restricted.
Move regular-expression replacements into PHP and pass the result to templates.

# 6.6.10.32 (upcoming)

## Security Fixes

### API association compatibility

Admin API and Store API requests, and app scripts using `services.repository` or `services.store`, ignore requested associations that are not visible in the caller's API scope, including their nested criteria.
Selections in `fields` that traverse a non-visible association are also ignored.
Valid selections and associations or fields added by server code are preserved.
If no field selections remain, the normal read behavior applies, with API response visibility still enforced.
These selections are ignored silently, including in debug mode.
Starting with 6.8, these requests fail with HTTP 400 and `FRAMEWORK__ACCESSOR_NOT_ALLOWED`; remove non-visible associations and field selections that traverse them before upgrading.
Filters, sorting and aggregations retain their existing validation.
App permissions do not grant additional association visibility through `services.store`.

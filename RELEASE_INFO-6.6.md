# 6.6.10.34

## Security Fixes

### Apps publish assets only to their own asset directory

Shopware now publishes the assets of an App only to the App's own directory below `public/bundles`.
Installing or updating an App fails with status code `400` in these cases:

- `FRAMEWORK__INVALID_ASSET_DIRECTORY`: the App name does not resolve to a directory of its own.
- `FRAMEWORK__ASSET_DIRECTORY_IN_USE`: a bundle, a plugin or another App already uses that directory.
  A plugin counts even when it is not installed, so remove it from the shop to install or update the App.
- `FRAMEWORK__INVALID_ASSET_PATH`: a file in `Resources/public` resolves to a path outside that directory.

`bin/console assets:install` skips an App in these cases and prints a warning.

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

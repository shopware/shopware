# 6.6.10.34

## Security Fixes

### Apps publish assets only to their own asset directory

Shopware now publishes the assets of an App only to the App's own directory below `public/bundles`.
Installing or updating an App fails with `400` in these cases:

- `FRAMEWORK__INVALID_ASSET_DIRECTORY`: the App name does not resolve to a directory of its own, that directory name starts with a dot, or the name contains control or format characters or invalid UTF-8.
- `FRAMEWORK__ASSET_DIRECTORY_IN_USE`: a kernel bundle (this includes the additional bundles of active plugins), the Installer, a plugin known to the shop (also an inactive or uninstalled one), or another App already publishes its assets to that directory, for example an App `MyApp` and an App `MyAppBundle`.
- `FRAMEWORK__INVALID_ASSET_PATH`: a file in `Resources/public` resolves to a path outside that directory, or its path contains control or format characters or invalid UTF-8.

Shopware runs these checks before it installs or updates the App.
An installed App can no longer be updated once a plugin whose name resolves to the App's asset directory is added to the shop, even if the plugin is not installed.
To install or update the App again, remove the plugin from the shop first.
`bin/console assets:install` skips an installed App that fails one of these checks with a warning, publishes the assets of all other Apps and bundles, names the skipped Apps at the end, and still exits successfully.
Activating or updating a plugin fails with `FRAMEWORK__INVALID_ASSET_PATH` as well when a file in the `Resources/public` directory of the plugin or of one of its bundles resolves to such a path.
An update that changes no asset file does not re-check files that an earlier Shopware version already published.
Deleting an App never removes the asset directory of a kernel bundle (this includes the additional bundles of active plugins), the Installer, a plugin or another installed App.
The files that an earlier Shopware version published for an App into such a directory therefore stay in place when the App is deleted.
Apps that keep their files inside their own directory are not affected.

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

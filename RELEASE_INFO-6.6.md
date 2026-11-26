# 6.6.10.34

## Security Fixes

### App asset validation

Fixed an app vulnerability that could publish executable files and web server configuration to the public filesystem.
App assets are now validated before publication.
Apps may publish stylesheets, scripts, source maps, JSON, WebAssembly, web manifests and fonts, and every file type of `shopware.filesystem.allowed_extensions`, which also limits public media uploads.
Script and server configuration files are rejected regardless of this configuration, also when the script extension is not the last one of the file name.
Unsupported files are skipped and logged; regenerating the assets of active apps also removes previously published copies.
Theme asset directories of apps must be located inside the app; other directories are skipped and logged.

App authors must use supported file types.
HTML is not allowed by default, so apps that ship HTML pages, for example a bundled PDF viewer or an iframe page, must serve them from their own server.
A shop that changed `shopware.filesystem.allowed_extensions` changes what apps may publish as well.
Extensions added through `MediaFileExtensionWhitelistEvent` do not apply to app assets.
If your shop needs HTML files from apps, add `html` to `shopware.filesystem.allowed_extensions` and serve the public filesystem from a separate domain or with a `Content-Security-Policy: sandbox` header.

Operators must clean up files that were published before the update:

- Run `bin/console assets:install --force` and `bin/console theme:compile` without `--keep-assets` after the update.
- Delete unsupported files from the `bundles/` directories of inactive or removed apps.
  Asset installation only regenerates active apps.
- Delete directories in `theme/` that no sales channel uses anymore.
  Compiling a theme writes a new directory, and the scheduled task `theme.delete_files` removes the old one only after a grace period.
- Apply the cleanup to every storage that serves the public filesystem, for example a remote bucket, and purge CDN and proxy caches.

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

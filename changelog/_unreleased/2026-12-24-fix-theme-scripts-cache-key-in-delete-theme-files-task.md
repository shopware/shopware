---
title: Fix theme scripts cache key in delete theme files task
issue: #24680
---
# Storefront
* Changed `Shopware\Storefront\Theme\ScheduledTask\DeleteThemeFilesTaskHandler::run` to invalidate `theme_scripts_<hash>` instead of `theme_scripts_theme/<hash>`, so the `theme.delete_files` task no longer fails with an invalid cache key after deleting the first unused theme directory.

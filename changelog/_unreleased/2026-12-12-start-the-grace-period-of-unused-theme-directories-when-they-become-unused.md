---
title: Start the grace period of unused theme directories when they become unused
issue: 21010
---
# Storefront
* Changed `Shopware\Storefront\Theme\ScheduledTask\DeleteThemeFilesTaskHandler` so it no longer deletes an unused theme directory as soon as its files are older than 24 hours, which caused cached pages to reference missing CSS and JS files. An unused directory is now marked with a `.retired` file and only deleted once that marker is at least 24 hours old.

---
title: Fix ScriptLoader loading invalid cache paths
issue: #11585
---
# Core
* Changed `Shopware\Core\Framework\Script\Execution\ScriptLoader` to no longer load an invalid app twig scripts cache path from the cached app-scripts state, if the cache path for the app twig scripts has been changed in the meantime
* Changed `Shopware\Core\Framework\Script\Execution\Script` to no longer accept `$twigOptions` in the constructor, added `setTwigOptions()` instead
* Added `$version` parameter and `getAppVersion()` to `Shopware\Core\Framework\Script\Execution\ScriptAppInformation`

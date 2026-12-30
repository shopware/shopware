---
title: Harden the Store API base URL and domain verification
issue: GHSA-hqxv-fg5x-fwvr
---
# Core
* Changed `shopware.system_config.default` in the core `shopware.yaml` to declare `core.store.apiUri` with the value `https://api.shopware.com`. A value stored in the database is ignored, and `POST /api/_action/system-config` and `POST /api/_action/system-config/batch` reject a different value with `400 SYSTEM__MANAGED_SYSTEM_CONFIG_CANNOT_BE_CHANGED`.
* Changed `Shopware\Core\System\SystemConfig\SystemConfigService::getDomain()` to only return the statically configured values that belong to the requested domain.
* Changed `Shopware\Core\Framework\Store\Services\FirstRunWizardService::verifyLicenseDomain()` to only write a verification file with a plain `.html` or `.txt` file name and alphanumeric content of at most 1 KiB. Other files fail the verification without being written.
___
# Upgrade Information
## Custom Store API host is configured in `shopware.yaml`
The system config key `core.store.apiUri` can no longer be changed via the system config APIs, and a value stored in the database is ignored.
To use a Store API host other than `https://api.shopware.com`, set it in the `shopware.yaml` of your project:

```yaml
shopware:
    system_config:
        default:
            core.store.apiUri: 'https://store-api.example.com'
```

# Core Layer - AGENTS.md

> **Detailed Docs**: `technical-docs/04-data-layer/` for Repository/Entity patterns

## Critical Rules

### Dependency Flow (STRICT)
```
Modules → App → Core  ✅
Core → App/Module     ❌ NEVER (breaks architecture)
```

### Access Pattern
```ts
// ✅ ALWAYS - Enables decoration/override
Shopware.Component, Shopware.Service(), Shopware.Store

// ❌ NEVER - Bypasses plugin system
import AsyncComponentFactory from 'src/core/factory/async-component.factory';
```

## Key Directories

### `factory/` - Creation Patterns
- **async-component.factory**: Component registration behind `Shopware.Component` (register, extend, override, wrapComponentConfig)
- **service.factory**: DI container (`Shopware.Service().register()`)
- **state.factory**: Deprecated Vuex wrapper behind `Shopware.State`; Pinia stores live in `src/app/store` (`Shopware.Store.register()`)
- **module.factory**: Module registration
- **http.factory**: Axios with auth

### `data/` - Repository System
- **repository-factory**: Creates repositories
- **entity**: Reactive entities with `.getOrigin()`, `.getDraft()`
- **criteria**: Query builder from `@shopware-ag/meteor-admin-sdk`
- **changeset-generator**: Minimal diff (only changed fields)
- **error-resolver**: Maps API errors to fields

### `service/` - Core Services
- **api.service**: Base for domain services
- **login.service**: Auth, token refresh
- **validation.service**: Form validation
- **utils/**: Pure functions (format, string, object, types)

### `helper/` - Utilities
- **sanitizer**: XSS prevention
- **retry**: Exponential backoff
- **device**: Mobile/desktop detection

## Anti-Patterns

❌ Core importing from app/module
❌ Direct entity manipulation without repository
❌ Large Criteria page sizes (>100)
❌ Bypassing Shopware.X global (breaks decoration)

**See**: `technical-docs/04-data-layer/` for Repository details

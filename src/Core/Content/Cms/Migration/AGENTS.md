# CMS Layout Migration

## Constraints

- Keep everything of this feature in this directory, its block at the end of `Content/DependencyInjection/cms.php`, its route import in `Content/Resources/config/routes.php`, its OpenAPI path `cms-page-content-layout.json`, the two exception factories in `CmsException`, the `app_cms_migration_mapping` table migration, and in the Administration `sw-cms/extension/`, `CmsService::migratePageToContentLayout()` and the `sw-cms.extension` snippets.
  It is removed together with the old CMS.
  Check: no class outside these references a class in this directory, except `cms.php` registering the services.
- Never change content-system code to make a migration work; compose its existing services, and extend Experience Studio only through overrides in `sw-cms/extension/`.
  Check: the diff touches nothing under `src/Core/Framework/ContentSystem/`, and `sw-experience-studio` only gains template blocks.
- Migrate only what the database holds; never carry over layout that exists only in storefront templates or CSS, such as the column widths of a block.
  Check: there is no per-block mapping, every block gets the same grid from its slot names.
- Never save a migrated layout; answer its tree, which `CmsMigratedLayoutAdmission` admitted, so the author completes and saves it in the editor.
  Placeholders replace only what the editor could not open (intrinsic errors); what merely blocks saving stays.
- Carry over only what a mapping names; other old config is dropped, and an element without a mapping shows as placeholder text.
- Change the mapping format, `CmsMigrationMappingValidator` and the README's format sections together.
  Check: every key the converters read is in the validator's allow lists and documented in README.md.
- Keep the mapping format small: add a key only when a core or plugin mapping cannot be written without it.
- Reuse content-system logic instead of copying it: a layout preset through a `preset` node, the preset node shape for mapping nodes, the scaffold pipeline for admission.
  Check: no mapping repeats the elements of a core preset.

## Where to look

- Usage, the mapping format and how old structure maps to new: [README.md](README.md)
- Orchestration: `CmsPageMigrator`, served by `Api/CmsPageMigrationController`; sections and blocks: `CmsLayoutStructureConverter`; elements and values: `CmsElementConverter`; placeholder fallback: `CmsMigratedLayoutAdmission`
- Administration: `sw-cms/extension/sw-experience-studio-create-wizard` (the tab and the request) and `sw-cms/extension/sw-experience-studio-detail` (opening the tree)
- Mapping discovery and precedence: `Mapping/CmsMigrationMappingRegistry` over the tagged loaders, mirroring content-system types and presets: `YamlCmsMigrationMappingLoader` (core, bundles, plugins, app files in dev) and `DatabaseCmsMigrationMappingLoader` (`app_cms_migration_mapping` outside dev, filled by `App/CmsMigrationMappingPersister`)
- Core mappings: [Resources/cms-migration/](Resources/cms-migration)
- Tests: `tests/unit/Core/Content/Cms/Migration/`, `tests/integration/Core/Content/Cms/Migration/`

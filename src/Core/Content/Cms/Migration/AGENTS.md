# CMS Layout Migration

## Constraints

- Keep everything of this feature in this directory, its block at the end of `Content/DependencyInjection/cms.php`, the two exception factories in `CmsException` and the `app_cms_migration_mapping` table migration.
  It is removed together with the old CMS.
  Check: no class outside these references a class in this directory, except `cms.php` registering the services.
- Never change content-system code to make a migration work; compose its existing services.
  Check: the diff touches nothing under `src/Core/Framework/ContentSystem/`.
- Migrate only what the database holds; never carry over layout that exists only in storefront templates or CSS, such as the column widths of a block.
  Check: there is no per-block mapping, every block gets the same grid from its slot names.
- Save only layouts `CmsMigratedLayoutAdmission` admitted, so a migrated layout always passes the write gate.
  Check: every write path goes through `CmsPageMigrator::migrate()`.
- Report every element or slot the migration replaces or cannot place, and every mapped value it cannot carry over, through `CmsMigrationNotes`.
  Old config a mapping does not name is dropped without a note: a mapping states what carries over, nothing else does.
- Change the mapping format, `CmsMigrationMappingValidator` and the README's format sections together.
  Check: every key the converters read is in the validator's allow lists and documented in README.md.
- Keep the mapping format small: add a key only when a core or plugin mapping cannot be written without it.
- Reuse content-system logic instead of copying it: a layout preset through a `preset` node, the preset node shape for mapping nodes, the scaffold pipeline for admission.
  Check: no mapping repeats the elements of a core preset.

## Where to look

- Usage, the mapping format and how old structure maps to new: [README.md](README.md)
- Orchestration: `CmsPageMigrator`; sections and blocks: `CmsLayoutStructureConverter`; elements and values: `CmsElementConverter`; write-gate fallback: `CmsMigratedLayoutAdmission`
- Mapping discovery and precedence: `Mapping/CmsMigrationMappingRegistry` over the tagged loaders, mirroring content-system types and presets: `YamlCmsMigrationMappingLoader` (core, bundles, plugins, app files in dev) and `DatabaseCmsMigrationMappingLoader` (`app_cms_migration_mapping` outside dev, filled by `App/CmsMigrationMappingPersister`)
- Core mappings: [Resources/cms-migration/](Resources/cms-migration)
- Tests: `tests/unit/Core/Content/Cms/Migration/`, `tests/integration/Core/Content/Cms/Migration/`

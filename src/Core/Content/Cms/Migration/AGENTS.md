# CMS Layout Migration

## Constraints

- Keep everything of this feature in this directory, its block at the end of `Content/DependencyInjection/cms.php`, its route import in `Content/Resources/config/routes.php`, its OpenAPI path `cms-page-content-layout.json`, the two exception factories in `CmsException`, the `app_cms_migration_mapping` table migration and its entry in the API-aware fields fixture, and in the Administration `sw-cms/extension/`, `CmsService::migratePageToContentLayout()` and the `sw-cms.extension` snippets.
  The old CMS gained `DataResolver/CmsConfigPath` and the refactored `Media/Cms/CmsElementMediaIdsProvider`, which the migration reuses for config paths and media ids; they are old CMS code and go with it.
  It is removed together with the old CMS.
  Check: no class outside these references a class in this directory, except `cms.php` registering the services.
- Never change content-system code to make a migration work; compose its existing services, and extend Experience Studio only through overrides in `sw-cms/extension/`.
  Check: under `src/Core/Framework/ContentSystem/` the diff only adds `cms-block-*` presets, and `sw-experience-studio` only gains a template block plus the snippets and illustrations of these presets.
- Migrate only what the database holds; a block's arrangement comes from the layout preset named like it, never from the markup of storefront templates or from CSS; a template is read only to find who shipped a block.
  Name a preset that rebuilds a block `cms-block-<block type>.yaml`, like the block's storefront template, so no other preset is ever taken for a block.
  Add one only for a block whose arrangement goes beyond equal columns, and route a block an existing one already covers through `CmsBlockPresetBuilder::PRESET_ALIASES` instead of copying it.
  The presets are content-system presets in their own right, so they stay when the old CMS goes.
  A plugin or app preset for its own block has the block's name under the extension's prefix.
  The database does not record who shipped a block, so `CmsBlockPresetBuilder` reads it from which extension has the block's storefront template, through the core Twig loader and namespace hierarchy, without reading the template's content.
  The first of these extensions in the namespace hierarchy that ships a preset of the block's name wins; the Admin API request knows no theme inheritance, so that is plugin order, as README.md documents.
  An Admin Extension SDK block names no extension, so the extension whose override of the app renderer template defines the block's Twig block ships it; without one the block keeps the default layout, never a guessed or core preset.
  For an Admin Extension SDK block, the override of the app renderer template is parsed for the Twig block names it defines, and nothing else of it is used.
  Check: nothing here references a storefront class; a block without a plugin or app template uses a core preset only, and no template is rendered.
- Never save a migrated layout; answer its tree, attached as a new scaffold, so the author completes and saves it in the editor, whose save validates it.
- Carry over only what a mapping names; other old config is dropped, and an element without a mapping fails the migration of the page.
- Change the mapping format, `CmsMigrationMappingValidator`, `CmsMigrationMappingSerializer` with the mapping node classes, and the README's format sections together.
  Check: every key the serializer reads is in the validator's allow lists and documented in README.md.
- Keep the mapping format small: add a key only when a core or plugin mapping cannot be written without it.
- Reuse content-system logic instead of copying it: a layout preset through a `preset` node, the layout preset's node shape for element mapping nodes, the scaffold pipeline of preset insertion for the migrated tree.
  Check: no mapping repeats the elements of a core preset.

## Where to look

- Usage, the mapping format and how old structure maps to new: [README.md](README.md)
- Orchestration: `CmsPageMigrator`, served by `Api/CmsPageMigrationController`; sections and blocks: `CmsLayoutStructureConverter`, with their grid layouts and visibility styles in `CmsMigrationLayout`, blocks with a preset and who shipped them: `CmsBlockPresetBuilder`; elements and values: `CmsElementConverter`
- Administration: `sw-cms/extension/sw-experience-studio-create-wizard` (the tab and the request) and `sw-cms/extension/sw-experience-studio-detail` (opening the tree)
- Mapping discovery and precedence: `Mapping/CmsMigrationMappingRegistry` over the tagged loaders, mirroring content-system types and presets: `YamlCmsMigrationMappingLoader` (core, bundles, plugins, app files in dev) and `DatabaseCmsMigrationMappingLoader` (`app_cms_migration_mapping` outside dev, filled by `App/CmsMigrationMappingPersister`); both validate a mapping, then turn it into nodes through `CmsMigrationMappingSerializer`
- Core mappings: [Resources/cms-migration/](Resources/cms-migration), listed with what each becomes in [README.md](README.md#mapping-files); add a new one to that table
- Tests: `tests/unit/Core/Content/Cms/Migration/`, `tests/integration/Core/Content/Cms/Migration/`

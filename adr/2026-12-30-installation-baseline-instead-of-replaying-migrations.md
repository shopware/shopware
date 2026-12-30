---
title: Install from a baseline instead of replaying all migrations
date: 2026-12-30
area: framework
tags: [migration, installation, performance, baseline]
---

## Context

A new installation imports `src/Core/schema.sql`, which only creates the tables `plugin` and `migration`, and then executes every migration since 6.0, each of them twice: `update()` and `updateDestructive()`.
On trunk these are 955 migrations for 256 tables.
They take about 30 seconds, measured on MySQL 8.4 in a local container, which is most of the time a `system:install` needs.
The number grows with every release, and every new shop, test database and CI job pays for it.

The migrations cannot simply be replaced by a dump of an installed database.
About 140 migrations generate ids with `Uuid::randomBytes()`, so two shops do not share the ids of their countries, mail templates or flows.
A dump with data would give every shop the same ids.

## Decision

A new installation imports a baseline and only executes the migrations that are not part of it.

A baseline belongs to one bundle and one major version and lies in `<bundle>/Migration/Baseline/V6_<major>`:

| File | Content |
|------|---------|
| `schema.sql` | The definitions of the bundle's tables, generated |
| `migrations.php` | The migrations the baseline covers, as `class => creation timestamp`, generated |
| `seeders.php` | The seeders which create the base data of the bundle, in the order of their execution |
| `Seeder/` and `data/` | The seeders and the data they insert, written by hand |

Schema and base data are separate on purpose.
The schema is plain DDL, the base data is created by PHP code.
A seeder generates a new id for every entity and refers to other entities by their natural key, for example the ISO code of a country.
Only ids that are constants today stay fixed, for example `Defaults::LANGUAGE_SYSTEM` and the default sales channel.
Seeders use plain SQL and never the DAL: the baseline is a frozen state, while the entity definitions change with every release.

`BaselineInstaller` runs after the base schema was imported and only as long as the `migration` table is empty.
Migrations are added to that table before the first of them is executed, so an empty table means a new database.

1. It looks up, for every bundle, the newest complete baseline that is not newer than the installed version.
2. It executes the schema statements of all baselines, the core first.
3. In one transaction, it executes the seeders and adds the covered migrations to the `migration` table as executed.

Creating tables cannot be rolled back.
If the import fails, the installer removes the tables it has created.
If the import is interrupted without an error it can handle, for example by the time limit of a request of the web installer, the next attempt skips the tables that exist and continues.

The regular migration run follows and executes whatever is not marked as executed.
The manifest lists classes and does not use a timestamp as cut-off.
A migration that is merged later with an older timestamp is not part of the manifest and therefore still runs.

`system:install` and the web installer both use the baseline.
`system:install --no-baseline` creates the database with all migrations, as before.
The first baseline is `V6_8`.
Until 6.8 is released it is only used when the major is simulated with the feature flag `V6_8_0_0`.

The bundles are released as separate packages, so each of them brings the baseline of its own tables and its own base data.
A bundle without a baseline is created by its migrations.

### Keeping the baseline correct

`BaselineParityTest` in the migration suite creates one database with all migrations and one with the baseline plus the remaining migrations.
Both must have the same table definitions and the same content.
It does so as the web installer, as `system:install`, and for an installation that consists of the core only.
Content is compared without looking at the generated ids: two rows are equal when their values are equal and they reference equal rows.
`updated_at` has to be set for the same rows, because migrations only change rows nobody has changed before and read that from this column.
The test also imports the baseline a second time: an id that both imports share must be an id the migrations use for every installation as well.

The test accepts three documented deviations of the base data:

- `mail_template_type.template_data` is not seeded. It holds sample data and the column is removed with 6.8.
- `flow_sequence.config.mailTemplateTypeId` references the existing mail template type. The migrations store ids there that belong to no mail template type.
- The ids of the sequences inside of `flow_template.config` are generated per template.

The schema is dumped from MySQL.
MariaDB imports it without changes and the resulting tables are equivalent, but `SHOW CREATE TABLE` prints some of them differently than for a migrated table, for example integer display widths and the order of constraints.
One foreign key of the table `theme` has the name MySQL generates for it, because the migration that creates it names the index and not the foreign key.

### Creating a baseline

`bin/console database:dump-baseline --major=<major>` writes `schema.sql` and `migrations.php` of every bundle from a database that was installed with all migrations.
It only runs in the repository of the platform and refuses to dump a database with pending migrations, triggers, views or routines, or with a table that references a table of another non-core bundle.
`--data-dir` additionally writes the content of all tables as JSON, as a reference for writing the seeders.

The baseline is regenerated once, when the major version is cut.
After that it is frozen: a change to the schema or the base data is a migration, like before.
A new migration needs no change of the baseline.

## Consequences

- In the measured setup, `system:install --basic-setup --skip-assets-install` takes about 10 instead of 31 seconds.
  The database step of the web installer takes one request of about 4 seconds instead of 16 requests and 31 seconds.
- An update of an existing shop does not change. The baseline is only imported into a database the installation has just created.
- A migration of a covered version is no longer executed for new installations.
  Changing such a migration afterwards has no effect on them, so base data of new installations is changed in the seeders and in a new migration for existing shops.
- New base data needs a migration for existing shops.
  New installations run that migration on top of the baseline.
  The seeders only change when a new baseline is created.
- The base data does not change, neither for the web installer nor for `system:install`.
  Six migrations read `MigrationStep::isInstallation()`, which only the web installer sets, and the seeders make the same distinction.
  An installation on the command line therefore still marks 44 default mail templates as modified by the user and still has other defaults for `core.listing.partialDataLoading` and `core.listing.disableEmptyFilterOptions`.
  That difference looks unintended, but removing it is a change of behaviour and not part of this decision.
- The migrations of `V6_3` to `V6_7` stay, existing shops need them to update.
  With a baseline in place they could be removed when updates are required to pass through the last minor version of the previous major.
  That would be a breaking change and is a separate decision.
- The web installer only knows the migrations of the core, the Storefront and the Administration, so it also only imports their baselines.

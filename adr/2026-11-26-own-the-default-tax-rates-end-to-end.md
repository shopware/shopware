---
title: Own the default tax rates end to end
date: 2026-11-26
area: checkout
tags: [tax, vat, tax-rule, migration, defaults, administration, provenance]
---

## Context

Shopware ships the VAT rates of the EU-27 and GB.
The defaults were introduced in 6.3, and a new installation starts today with 77 `tax_rule` rows: one entire-country rule per country for each of the three tax groups `Standard rate`, `Reduced rate` and `Reduced rate 2` that the country levies.

Those rates are legal facts that change, and Shopware handles them badly in three ways:

1. **Nobody can say what Shopware ships.**
   The defaults exist only as the outcome of replaying every migration against an empty database.
   There is no file to read, diff or review.
2. **Corrections are hand-written, rare and late.**
   In six and a half years there has been exactly one, written after a merchant reported the drift.
3. **Nothing distinguishes a shipped rule from a merchant's own rule.**
   Ownership is inferred twice, by two different mechanisms, and both fail — so a correction skips rules that need it and cannot tell a merchant's own rule from one Shopware installed.

A fourth problem is independent, but lands on the same screen and in the same rows: the Administration does not show how to schedule an announced rate change, and the move a merchant makes instead silently drops the country to the tax group's flat rate.

The sections below give the evidence for each.

### The defaults are not written down anywhere

The rates were written into `Migration1589359936AddTaxCountryRules` in 6.3, and no artifact in the repository has stated them since.
The only way to answer "what rate does Shopware ship for Finland" is to run all database migrations.

### Corrections are hand-written, rare and late

Migrations run once per database and never again, so every later change is a new migration, backported to every supported branch.
Exactly one exists: `Migration1794852779UpdateDefaultTaxRules` ([#23006](https://github.com/shopware/shopware/pull/23006)) corrected six countries, some of them wrong for more than two years, and was written only after a merchant reported it.

### Ownership is inferred twice, and both fail

The Administration decides whether a tax group is ours by matching its name against three snippet keys — `$te('global.tax-rates.' + tax.name, 'en-GB')` in `isShopwareDefaultTax()`, implemented once in `sw-settings-tax-list/index.js` and again in `sw-settings-tax-detail/index.js`.
The migration decides by `tax_rule.updated_at IS NULL`.

Neither holds:

1. A group renamed through the API drops out of the first, and out of the migration as well, which matches the group by `tax.name`.
2. `updated_at` is not evidence of ownership: the DAL leaves it null on insert, so a rule the merchant created is indistinguishable from one Shopware installed.
   A merchant who deletes a rule and recreates it with their own rate looks untouched, and only the old-rate precondition of `Migration1794852779UpdateDefaultTaxRules::updateRate()` stands between that rule and an overwrite.
3. `updated_at` is not evidence of a changed rate either: saving a rule once sets it, so the `AND tax_rule.updated_at IS NULL` of the same method removes that rule from every future correction, permanently and without notice, even when the rate was never changed or was set back.

The same inference has already excluded entire installations.
`Migration1589359936AddTaxCountryRules::isMigrationAllowed()` required both `tax` rows to match `tax_rate IN (7, 19) AND updated_at IS NULL`, so an installation that had touched its taxes before 6.3 never received the 75 rules for the 28 countries at all.

### The merchant cannot see any of it

The instruction Shopware actually ships for this is in `RELEASE_INFO-6.7.md`: *"Shops that adjusted these rules themselves keep their rules, and should compare them with the current rates."*
There is no screen on which to perform that comparison, and nothing in the installation records the rate Shopware ships for a rule.

### Scheduling an announced change disables the country

The one correct way to schedule an announced change is to add a second rule carrying `active_from`.
That is undocumented in the interface.
The move a merchant makes instead is to edit the existing rule and set the date on it, which deactivates that rule from the moment it is saved: `AbstractTaxRuleTypeFilter::isTaxActive()` excludes a rule whose `active_from` has not passed.
The country then resolves to the tax group's flat rate until the date arrives, with no validation, no warning and no sign in the grid that anything is wrong.

### Two constraints on any solution

**A stale default costs money in both directions, so the merchant has to be told.**
A rate that is too low leaves the trader owing the difference, because the tax is due at the statutory rate whatever the checkout charged.
A rate that is too high is not the cautious option: under § 14c (1) UStG a trader owes the excess shown on an invoice to another business until that invoice is corrected.
Neither silently updating a rate the merchant set nor silently freezing one is defensible.

**Every rate has to stay directly editable.**
Germany's 2020 change took effect four weeks after it was announced and two days after it was passed, Finland's 2024 change nine weeks after it was passed.
A model that answers "this row is locked, duplicate it to customise" fails at exactly the moment it is needed, which rules out the locked-defaults pattern `LockedField` establishes for CMS layouts and product sortings.

## Decision

We will own the defaults as data in the repository, and we will stamp every shipped row with the rate we ship for it, so provenance is a comparison between two columns on the same row instead of an inference.

Concretely:

1. Store the shipped rates in `src/Core/System/Tax/default-tax-rates.json`, maintained by two commands and reviewed as a diff.
2. Generate every tax migration from that dataset.
   No tax default is hand-written again.
3. Add `shipped_tax_rate`, `shipped_at` and `shipped_reviewed_at` to `tax_rule`, so "did the merchant customise this" is `tax_rate <> shipped_tax_rate`.
4. Identify the shipped tax groups by a new `tax.technical_name` instead of `tax.name`, so a future rename does not drop a shop out of the update path.
5. Ship announced changes ahead of their date as a second, dated `tax_rule` row.
6. Show the merchant what is installed, what Shopware ships now and when that last changed — and ask for confirmation of the scheduling move that disables a country, offering the correct one instead.
7. Run the loop on a schedule: fetch the published rates, generate the migration, open a pull request.
   Reviewing that pull request is the only routine human step.

Nothing reads the dataset at runtime.
Loading and resolving tax rates is unchanged.
The dataset exists so that the shipped rates can be read without setting up a shop, and so that migrations and validation have a single source of truth.

### The dataset

The dataset holds one entry per shipped country, keyed by ISO code, with one rate per shipped tax group the country levies, keyed by the group's `technical_name`.
`publishedReducedRates` records the set of reduced rates the authority published when the two reduced slots were last classified.
An `upcoming` entry carries a rate that is published but not yet in force.
Beside the countries, a top-level `unresolved` key holds the countries whose published reduced rates have changed since that classification, each with the set now published.

```json
{
  "FI": {
    "standard_rate": 25.5,
    "reduced_rate": 13.5,
    "reduced_rate_2": 10,
    "publishedReducedRates": [13.5, 10],
    "upcoming": [{ "activeFrom": "2027-01-01", "standard_rate": 26 }]
  }
}
```

**Rates that do not fit the three groups stay out.**
**A country whose real tax law needs more than three brackets is a merchant configuration, not a default.**

The file answers "what rate does a fresh installation ship" without a database, and turns a correction into a diff a non-technical reviewer can read and understand.

### Two commands own the file

`bin/console sync:tax:default-rates` fetches the published rates from the EU Commission's TEDB and from GOV.UK for the United Kingdom, and rewrites the dataset.
It rejects an implausible rate, a stale period or a truncated response rather than committing it.

It maps the standard rate on its own, current and upcoming, because a country has exactly one national standard rate and every shipped country resolves unambiguously.

Reduced rates it never maps.
Which published rate belongs in which reduced slot is a tax-domain judgement, and mapping by order gets it wrong in silence: in #23006 it would have moved Slovakia's reduced rate from 10 to 19 and Lithuania's from 9 to 12, where the goods a shop sells had moved to 5 in both countries.
Lithuania kept the number of its reduced rates, so not even an unchanged count makes the order safe.
The sync therefore compares the published set of reduced rates against `publishedReducedRates`, and any difference stops the reduced slots of that country.
Its standard rate is still mapped.
**This part of the decision is superseded by [2026-12-22 - Classify the parking rates of the default tax rates](2026-12-22-classify-parking-rates-of-the-default-tax-rates.md), the rest of this ADR is untouched.**

So does a rate TEDB reports both as a parking rate and as a genuine reduced rate, because the published set is then itself ambiguous.

**This part of the decision is superseded by [2026-12-22 - Classify the parking rates of the default tax rates](2026-12-22-classify-parking-rates-of-the-default-tax-rates.md), the rest of this ADR is untouched.**

A stopped country keeps the reduced rates it has and is recorded under `unresolved` in the same file.
Recording it is what makes it visible at all: leaving the entry untouched would leave a clean tree, and a clean tree opens nothing.
Keeping it in that file keeps one codeowner, one diff, and one open pull request as the deduplication.
The codeowner resolves it on that pull request: set the two reduced slots, or an `upcoming` entry when the change is not yet in force, move the published set into `publishedReducedRates`, and run `make:tax-migration`.
That edit is the only write to the dataset the sync does not make, and it is the one judgement the sync cannot make.
The scheduled job pushes to one fixed branch, so a later run updates the open pull request instead of opening a second one, and the dataset check fails while `unresolved` holds an entry, so that pull request cannot be merged unclassified.

`bin/console make:tax-migration` emits the migration and its test: updates for the whole dataset, inserts only for what the working-tree dataset adds over the one on the base branch.
It emits nothing unless the current rates or the `upcoming` entries differ from the base branch, so a pull request that only reports a country as `unresolved` carries no migration until the codeowner has classified it.

They are console commands rather than scripts under `.github/bin`, where #23417 prototyped the fetch: TEDB answers in SOAP, which the prototype had to parse by hand and PHP reads with the `dom` extension `shopware/core` already requires.
Both commands write into the shopware/shopware working tree, yet everything under `src/Core` ships in `shopware/core` and is present in every vendor installation.
Three decisions keep platform tooling from posing as shop tooling there:

1. The commands live in the DevOps area under its command namespaces — `sync:tax:default-rates` in the `sync:` namespace of `sync:composer:version`, `make:tax-migration` beside `make:coverage` — not under `tax:`, where the command list would present rewriting the platform's defaults as an operation on the shop's own tax rates.
2. They are registered in the DevOps bundle's `services_dev.php`, which loads only when the kernel environment is `dev`, exactly as `make:coverage` already is.
   `sync:composer:version` shares only the namespace; it stays registered in `services.php`.
   A production installation does not contain the new commands at all.
3. A `dev` environment alone does not prove a monorepo checkout, because a plugin developer's vendor installation runs `dev` too.
   Each command therefore asserts it runs inside a `shopware/platform` project and aborts otherwise: every path it writes resolves into `vendor/` anywhere else.

Drift detection is then a diff, not a second implementation of the rate comparison: a scheduled job runs both commands and inspects the working tree.
A clean tree means the review found nothing, and the green run is the dated record step 3 of #23032 asks for.
A dirty tree is the correction, already written, so the job opens a pull request instead of an issue.
A check that opens issues has to deduplicate its reports, fingerprint them and reconcile them against the issues already open; an open pull request is its own deduplication.

A second check asserts the opposite direction.
After every migration has run, the rate each country and tax group in the dataset resolves to must equal it — which fails when the dataset is edited without generating the migration that carries the change.
It compares the rates that are in force, resolved the way `latestActivationDate()` resolves them, and not the rows: a database that has replayed an announced change holds both the dated row and the undated row it supersedes, and both are correct.
The expected rate is the dataset entry in force on the run date: the latest `upcoming` entry whose `activeFrom` has passed, otherwise the current rate, so the check stays green between an activation date and the sync that moves the entry into the current rates.
`publishedReducedRates` is not part of that comparison, and neither is a rule whose entry has been removed from the dataset.
An entry under `unresolved` fails the check outright.

### Each shipped rule carries the rate Shopware ships

`tax_rule` gains three nullable columns.
`shipped_tax_rate` and `shipped_at` are `WriteProtected`, because migrations are their only writer and migrations do not pass through the DAL; this makes the baseline unforgeable through the API without introducing an endpoint to guard.
`shipped_reviewed_at` is writable.

This is the mechanism `dpkg` uses for configuration files: store a digest of the shipped version and compare it against the file on disk, rather than recording that an edit happened.
What the merchant is shown when the two disagree is both values side by side: what is installed and what Shopware ships now.

| State | Condition | On a generated correction |
| ---- | ---- | ---- |
| Shopware | `tax_rate = shipped_tax_rate` | `tax_rate` and baseline updated. |
| Modified | `tax_rate <> shipped_tax_rate` | `tax_rate` kept; baseline updated; listed for review. |
| Yours | `shipped_tax_rate IS NULL` | Not written; nothing to compare. |

The states are derived from the two values, not stored.
A Modified row whose rate Shopware later ships therefore reads as Shopware again and follows the next correction, exactly as a row the merchant resets does.

A row is owned by the dataset only if it is an `entire_country` rule and already carries a baseline, `shipped_tax_rate IS NOT NULL`.
Baselines are created by exactly two writers: the classification migration for installed rows, and the insert path of a generated migration for the rows it inserts.
An update never creates one, so a zip-code or state rule, and a rule the merchant creates after classification, stays Yours however many corrections follow.

A generated migration writes `shipped_tax_rate` on every owned row whose baseline differs from the dataset, bumps `shipped_at` only on those rows, and writes `tax_rate` only where it still equals the old baseline.
Every writer sets `shipped_at` to the time the migration runs, the moment the baseline changed in this database.
The dataset carries no date, and a migration's creation timestamp would not do: the notice compares `shipped_at` against `shipped_reviewed_at`, so an authoring date would let a late upgrade land behind an earlier acknowledgement and raise no notice.
A row whose baseline already matches is not written at all, so a correction for one country leaves every other country's acknowledgements in place.
Once the newest generated migration has run, `shipped_tax_rate` therefore means the rate Shopware ships for that row today, never the rate it shipped at some earlier point.
The one exception is a rule whose entry has been removed from the dataset, which keeps the last rate shipped for it.
The difference a merchant is shown is `tax_rate` against `shipped_tax_rate`, both present on the row — which is why nothing reads the dataset at runtime.

Storing the value rather than a flag decides two things a boolean would not:

1. **No write subscriber is needed.**
   Divergence is derived when the row is read, so there is no event to miss and no ordering to get right.
2. **A write that bypasses the DAL is caught.**
   Raw SQL, a direct import or a plugin writing through the connection moves `tax_rate` and leaves `shipped_tax_rate` behind, so the row reads as Modified and is protected.
   A `locked` flag or an `updated_at` check cannot see that case.
   This is not an extension of the contract — writing tax rules outside the DAL stays outside it — it falls out of comparing values instead of recording how a value was written.

The repository has a flag precedent for exactly this question, `mail_template.system_default` with `WasModifiedByUserField`, and it is rejected on both counts.
That field is set by the DAL on any write in user or API scope and is never cleared.
It would mark a rule saved without a changed rate, keep marking one set back to the shipped rate, miss every write outside the DAL, and still hold no shipped value to compare against or reset to.

### Identity survives a rename

Both the migrations and the Administration identify the shipped tax groups by `tax.name`, which is an ordinary writable field.
The Administration disables the rename for a group it recognises, on the list and on the detail page, but only in the client: the API accepts it, and the recognition is itself the name match.
Stored and displayed names already disagree, because `Reduced rate 2` is presented as "Super-reduced rate" through a snippet alias.

`tax` gains a nullable unique `technical_name`, set to `standard_rate`, `reduced_rate` and `reduced_rate_2` for the three shipped groups.
It is `WriteProtected`, as `tax_rule_type.technical_name` is, and nullable because a merchant's own group has none.
Every match on a tax group — in the generator, in the classification migration and in the Administration — uses it.
A merchant may then name the group whatever their accountant calls it without leaving the update path.

The backfill cannot do better than the name it replaces.
The shipped groups were inserted with `Uuid::randomBytes()`, and `core.tax.defaultTaxRate` was itself resolved by name and is merchant-editable, so no stable key exists to match on.
The backfill therefore sets `technical_name` where `tax.name` still equals the shipped name, and a group renamed before it runs stays out of the update path for good.
`tax.name` is not unique, so where several groups hold a shipped name the oldest by `created_at` receives the `technical_name` and the others stay without.
Nothing brings it back: its rules carry no baseline and read as Yours, baselines are created only by classification and by inserts, and no insert matches a group without a `technical_name`.
Re-classifying such a group on request is deliberately not offered.
It would be a third baseline writer, reachable from the API, which is what makes a baseline forgeable, and nothing in the database proves those rules were ever ours.
The protection applies to renames from this migration onward, not retroactively.

### Migrations are generated, never hand-written

The dataset is read when a migration is authored, not when it runs, so the generator inlines the rates into the migration it emits.
A generated migration states the target rates, not the change:

```php
private const RATES = [
    'FI' => [self::STANDARD_RATE => 25.5, self::REDUCED_RATE => 13.5, self::REDUCED_RATE_2 => 10],
    // one entry per shipped country
];

private const UPCOMING = [
    'FI' => ['2027-01-01' => [self::STANDARD_RATE => 26]],
];

public function update(Connection $connection): void
{
    foreach (self::RATES as $iso => $rates) {
        foreach ($rates as $technicalName => $rate) {
            // rows dated like an inlined upcoming entry of this group belong to that entry
            $upcomingDates = array_keys(array_filter(
                self::UPCOMING[$iso] ?? [],
                static fn (array $entry): bool => isset($entry[$technicalName]),
            ));
            $this->updateRate($connection, $iso, $technicalName, $rate, $upcomingDates);
        }
    }
}
```

Every generated migration inlines the `upcoming` entries beside the current rates, because they decide ownership; only the migration that introduces an entry inserts it.
Among the owned rows of a country and tax group, which dataset entry a row belongs to is decided by matching `tax_rule.active_from` against the entries inlined into the migration, not against the date the migration runs.

| Dataset entry | Owns the country's owned `entire_country` rules in that tax group where |
| ---- | ---- |
| The current rate | `active_from` is null, or matches no `upcoming` entry of the migration for that group |
| An `upcoming` entry | `active_from` equals that entry's `activeFrom`, whether or not that date has passed |

Ownership is fixed when the migration is authored because a shop can run it long after.
A migration authored with Finland at 25.5 and an upcoming 26 from 2027-01-01 may run on a shop that upgrades in March 2027.
Resolved by the clock, the dated row would belong to the current 25.5, read as untouched, and be reset, so Finland would resolve to 25.5 after the change took effect.

`updateRate()` touches only rows the current rate owns whose `shipped_tax_rate` differs from the target.
On those it sets `tax_rate` where it still equals `shipped_tax_rate`, then moves `shipped_tax_rate` to the target and bumps `shipped_at`.
It does not name the rate it replaces.
A rule the merchant has edited fails that comparison, is listed for review instead, and the merchant is told.
The same statement runs for every `upcoming` entry over the rows that entry owns, so an announced rate that is amended before its date is corrected in place.

Making the replaced rate a precondition would be harmful.
The baseline already says whether a row is untouched, so the old rate adds no protection, and a statement that names it skips in silence every untouched row whose baseline is not the one its author expected.
That is the drift this decision exists to remove.
A convergent statement repairs it instead, is re-runnable by construction, and keeps the update path a pure function of the dataset with no notion of a previous version.

Convergence has one precondition of its own: the newest dataset has to win.
An upgrade runs the migrations a shop has not yet executed, whatever their timestamps, so a shop that received a backported correction and later upgrades onto an older one it had missed would converge back to the older rates.
Generated migrations therefore share a class-name suffix, and each one skips its updates when the `migration` table records a newer one as executed.
Its `upcoming` inserts are skipped with them, because a dated row overrides the current rate on its date and the newer migration may already have withdrawn it.
Its undated inserts still run, because they never overwrite; a rate among them that the newer migration has since changed is corrected by the next one.

Inserts are the exception, and deliberately so.
Every generated migration carries all countries, so a convergent insert would reinstate a rule the merchant deleted on purpose with every later correction, including one about a different country.
An insert is therefore emitted only by the migration whose dataset change adds it: `make:tax-migration` compares the working-tree dataset against the one on the base branch and emits inserts for the country and group pairs, and the `upcoming` entries, that the change introduces.
It compares against the base branch and not against the last commit, so regenerating on the pull request branch keeps them.
The emitted `INSERT` is conditional, as `Migration1794852779UpdateDefaultTaxRules::addReducedRate2()` established: a standard rule is inserted only where the country holds no rule in that group, a reduced rule only where the country additionally holds a standard rule.
It sets `shipped_tax_rate` and `shipped_at` on the row it creates.
A rule a merchant has edited blocks both paths, so it is neither updated nor duplicated; a rule a merchant has deleted stays deleted.
An entry removed from the dataset emits nothing; a default once shipped is never deleted from a merchant's database.

### Announced changes ship ahead of their date

`tax_rule.active_from` already carries a future rate end to end: `EntireCountryRuleTypeFilter::match()` defers to `AbstractTaxRuleTypeFilter::isTaxActive()`, and `TaxRuleCollection::latestActivationDate()` picks the newest activated rule once several match.
Nothing in the shipped defaults uses it today.
`activeFrom` is a date, and the row carries it as midnight UTC, the clock `isTaxActive()` compares against; the hours by which that differs from local midnight in the country are accepted.

An `upcoming` entry emits an `INSERT` carrying `active_from` instead of an `UPDATE`, and like every insert only from the migration that introduces the entry.
It is guarded on no rule existing for that country, tax group and activation date, and on the country still holding an untouched current rule in that group — the `tax_rate = shipped_tax_rate` precondition the `UPDATE` path already uses, written as the conditional `INSERT` of `Migration1794852779UpdateDefaultTaxRules::addReducedRate2()`.

The precondition is what leaves a merchant alone, not the activation date.
A dated row outranks an undated one the moment its date passes, so an unguarded `INSERT` would override an edited rule on that date, and would reinstate a country whose rules a merchant deleted on purpose.
A merchant who has edited or removed the current rule therefore receives no upcoming row at all, and their own rate keeps serving past the activation date, exactly as the `UPDATE` path already leaves it serving.

Once the date passes, the sync moves the entry into the country's current rates, and the next generated migration carries no `upcoming` entry with that date.
The superseded row is left in place and converges with them: from that migration on, the current rate owns both rows, so the next correction reaches the dated row the runtime reads as well as the undated one it no longer reads.
Until then the dated row stays with its `upcoming` entry, even on a shop that runs the migration after the date.
An announced change that is withdrawn is removed from the dataset and handled the same way: no `upcoming` entry claims its dated row any more, so the current rate owns that row and the migration generated from the removal sets it to the rate in force.

`latestActivationDate()` reduces with `$item->getActiveFrom() > $result->getActiveFrom()`, which compares a `DateTimeInterface` against the `null` of a rule installed without an activation date.
No shipped data exercises that comparison today, so the first generated migration using `activeFrom` comes with a test that pins it, alongside two further cases.
The first runs a migration that still carries the entry as `upcoming` after its date, to prove the dated row is left alone.
The second corrects a dated row already in force by a later migration that carries it as the current rate, to prove that the rate a country resolves to converges, and not merely the shadowed row.

No unique key is added on `(tax_id, country_id, tax_rule_type_id, active_from)`.
MySQL treats `NULL`s as distinct in a unique index, so it would not stop two undated rules from tying on `null > null`.
It would also reject legitimate setups, such as two zip-range rules for one country and group (Canary Islands, prefixes 35 and 38), and fail the migration on every shop that already holds them.

### What the merchant sees

Four decisions about the screens are load-bearing and are recorded here.

**Keeping the merchant's rate is the default action**, as it is in the `dpkg` prompt.
Rows the merchant changed are never pre-selected for update, and no path applies a correction to a Modified row without someone choosing it.

**The notice is raised by a change, not by a difference.**
The review queue lists every row where `tax_rate <> shipped_tax_rate`, but the Administration raises a notice only for the rows among them where `shipped_reviewed_at IS NULL OR shipped_reviewed_at < shipped_at`.
A deliberate customisation is therefore acknowledged once and stays quiet; a later change to the rate shipped for that row raises it again.
Without that distinction the notice becomes permanent for any shop that has ever configured a rate, and a permanent notice is not read.

**Reverting and acknowledging are ordinary writes.**
Reset is `PATCH /api/tax-rule/{id}` setting `taxRate` to the row's `shippedTaxRate`, after which the divergence is gone by construction; "keep mine" is the same call setting `shippedReviewedAt`.
Neither needs an endpoint of its own, and both are available to anything that can already write a tax rule.

**The word "default" is not reused.**
The tax list's existing `Default` column means *preselected for new products* and is renamed `New products`, because a screen cannot carry two meanings of the word while asking the merchant to act on one of them.

### The scheduling guard

Setting a future `active_from` on the only rule a country has in a tax group asks the merchant to confirm in the Administration.
The Administration offers to write the second rule instead, which is the shape the generator already emits for an announced change.

The check runs in the Administration only.
Writes through the Admin API, the Sync API and imports are accepted unchanged, because server-side validation would reject a write that is legal today and break integrations in a minor release.

This is the narrowest fix to a live mispricing path, not a scheduling redesign.
An "in force today" marker, `active_until`, overlap validation across rules, and a uniqueness constraint on rules are deliberately left out.

### Existing installations

One migration classifies what is already installed, and it retires the `updated_at` heuristic: no migration reads that column again.

It selects the `entire_country` rules of the three shipped groups, matched by `technical_name` after the backfill, in the shipped countries, for which the dataset holds a rate.
On those it sets `shipped_tax_rate` to the rate of the dataset entry that owns the row, as the ownership table above defines it, and `shipped_at` to the time it runs — unconditionally, for edited and untouched rows alike.
Untouched rows then equal it and read as Shopware; edited or drifted rows read as Modified against the rate that is current, which is the comparison the merchant needs.
Every other row keeps `shipped_tax_rate` null and reads as Yours.
The selection decides nothing else and the migration writes no `tax_rate`, so no knowledge of what was historically shipped is required, and no rate can be overwritten.

### Who does what, and when

| Step | Done by | When |
| ---- | ------- | ---- |
| Rewrite the dataset from the published rates | `sync:tax:default-rates` | Monthly, on a schedule |
| Generate the migration and its test | `make:tax-migration`, in the same run | Only when the current rates or the `upcoming` entries changed |
| Open one pull request carrying the dataset and, where generated, migration and test | The same run | Only when the dataset changed |
| Accept or reject the rates, and classify an `unresolved` country | Codeowner of the dataset | On that pull request |
| Set the `backport-` labels | Reviewer | Before merge |
| Cherry-pick onto the supported branches | `backport.yml` | On merge |
| Assert the rates in force equal the dataset | CI | Every pull request touching the dataset or a tax migration |

Monthly rather than the two months #23032 asks for, because rate changes take effect on the first of a month and a run that finds nothing costs nothing.
A run that cannot reach a source fails and opens nothing: an unreachable authority is not evidence that a rate is unchanged.

Reviewing that pull request is the only routine human step, and it is the only one that should be.
A standard rate is a legal fact published by an authority, so the review exists to let the checkout team see a change before it ships, not to derive the number a second time.
The slot a reduced rate belongs in is not such a fact, which is why a changed set of reduced rates arrives as an `unresolved` entry asking for a classification instead of as a guess buried in a mapped number.
`default-tax-rates.json` gets a codeowner entry for that team.

The generated migration goes into the oldest supported major namespace, `V6_6` today, as #23006 did: a migration authored in the current development namespace cannot be cherry-picked onto a branch where that namespace does not exist.
The same holds for everything it depends on.
A generated migration writes `shipped_tax_rate` and matches on `technical_name`, so the schema migration, the `technical_name` backfill and the classification migration go into that namespace too, and they are backported to every supported branch together with the new fields on `TaxDefinition` and `TaxRuleDefinition`, before the first generated migration is.
All of it is additive: nullable columns, and fields nothing on those branches reads.
The Administration changes are not backported.
On an older branch a correction therefore updates the untouched rules and leaves the others alone without a notice, which is what #23006 already did, and the notice appears with the upgrade, because `shipped_reviewed_at` is still null.

#23417 prototyped the freshness check as a script under `.github/bin` and was closed in favour of this decision.
Its parsing — in particular the TEDB envelope and the scoping of the rate element — and its plausibility guards are ported rather than derived from the specifications a second time.

## Consequences

**What this fixes**

1. The current defaults are readable, diffable and reviewable without a database; a rate change appears in a pull request as a number, not as SQL.
2. A generated migration converges on the dataset instead of applying a delta, so a rule that was untouched at classification and missed a later correction is repaired by the next one rather than staying wrong indefinitely.
   A dated row converges with the current rate once the dataset has moved its entry there, so a correction reaches the row the runtime actually reads, and a shop that upgrades after the activation date keeps the announced rate instead of being reset to the one it superseded.
3. A merchant can answer where a rate came from, whether it still matches what Shopware ships, and what they give up by changing it — none of which is answerable today, on any screen.
4. A correction reaches every untouched rule that carries a baseline, whatever else was done to it or to the installation.
   A rule saved without a changed rate, or edited and set back, is no longer excluded the way `updated_at` excluded it, and no installation-wide gate like `isMigrationAllowed()` exists.
5. A rule written outside the DAL is left alone, because such a write moves `tax_rate` away from `shipped_tax_rate` and the row reads as Modified.
   Writing tax rules outside the DAL remains outside the contract; the protection is incidental to comparing values, not a promise.
6. A rule a merchant deletes and recreates after classification is safe, because it carries no baseline.
   This is the data-loss case raised in review of #23465, and it closes without fingerprinting rates against the dataset's git history.
   A rule recreated before classification is classified like any other: Modified and protected if its rate differs from the shipped one, Shopware if it equals it, where it is indistinguishable from the default and following later corrections is the correct outcome.
7. A rate correction reaches a merchant without anyone having noticed anything, and nothing in the loop depends on a recurring calendar task — the part of #23032 that depended on someone remembering, and why the 2020 rates survived six years.
8. Announced changes can ship before they take effect.
   That row appears only where the default is still untouched, so a merchant who had changed that rate before the migration ran never receives one.

**What it costs**

9. Three columns are added to `tax_rule` and `technical_name` to `tax`, with a schema migration, a backfill and a classification migration, all backported.
   The runtime read path, the resolution order and `latestActivationDate()` are unchanged.
10. The Administration gains a route, a modal and a grid column, all additive; no capability is removed and every rate stays directly editable.
11. `shipped_tax_rate` holds the rate Shopware ships today, not the one the row was installed with, so a Modified row shows what Shopware ships now but not what it shipped when the merchant changed it.
    The choice the merchant makes, keep mine or take the shipped rate, needs only the current one, and keeping a history would make the migration a writer of per-row history for a value the dataset already versions in git.
12. Ownership is decided by value, so a merchant's rate that equals the shipped one is treated as shipped and follows the next correction, whether the merchant arrived at it deliberately or not.
13. Inserts are emitted once, by the migration that introduces them, so an installation that missed an inserted rule is not repaired by later migrations.
    That is the price of never reinstating a rule a merchant deleted on purpose.
    A rule reset after an `upcoming` insert was skipped follows the change only once it has become the current rate.
    An installation `isMigrationAllowed()` excluded in 6.3 holds no shipped rules and is not given any.
14. A shop that renamed a shipped tax group before the `technical_name` backfill is out of the update path for good, and its rules read as Yours.
15. Classification takes the installed rate at face value, so a rule that drifted before the upgrade is frozen as Modified, not repaired.
    An untouched shop still on a rate an earlier correction skipped, such as one #23006 missed, gets a notice and a reset to choose, not a fix.
16. `shipped_tax_rate` and `shipped_at` are `WriteProtected`, so tax rules exported and re-imported, for instance when moving a shop, arrive without a baseline.
    Every such rule reads as Yours, silently, and no later correction reaches it.
17. An `upcoming` row is inserted while the default is untouched and is not withdrawn when the merchant edits the current rule afterwards.
    It takes over on its date unless the merchant edits or deletes it too; it is listed in the same grid as the rule it supersedes.
18. On the older supported branches the columns are maintained but the review screens are absent, so the notice for a Modified rule appears only after the upgrade.
19. The guard narrows a path that is legal today in the Administration only, so a merchant deliberately scheduling a country into fallback there has to confirm.
    That path is far more often the mistake than the intent.
    API and import writes are unaffected.
20. **This part of the decision is superseded by [2026-12-22 - Classify the parking rates of the default tax rates](2026-12-22-classify-parking-rates-of-the-default-tax-rates.md), the rest of this ADR is untouched.**
    Every change to a country's reduced rates parks in `unresolved` and holds that pull request, with every other rate in it, until the codeowner classifies it: a deliberate delay, chosen over a silently wrong slot.
21. Two commands are new tooling to maintain, and a dataset edit that bypasses the generator produces no migration at all; the check asserting the rates in force against the dataset is what catches that.
22. The commands follow the DevOps tooling pattern: absent from a production installation, present but refusing to run in a `dev` environment outside the monorepo.
    The scheduled job has to boot the kernel with `APP_ENV=dev` for them to exist.
23. Both checks need an installed Shopware, because the commands boot the kernel.
    That is the price of keeping the fetch in PHP beside the generator instead of in a script under `.github/bin`.
24. A merchant who ignores the notice is no worse off than today, and is now ignoring something rather than never having been told.

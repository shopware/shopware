---
title: Own the default tax rates end to end
date: 2026-11-26
area: checkout
tags: [tax, vat, tax-rule, migration, defaults, administration, provenance]
---

## Context

Shopware ships the VAT rates of the EU-27 and GB.
A new installation starts with 77 `tax_rule` rows — an entire-country rule per country in each of the three tax groups `Standard rate`, `Reduced rate` and `Reduced rate 2` — and they have been shipped since 6.3.

Those rates are legal facts that change, and Shopware handles them badly in three ways:

1. **Nobody can say what Shopware ships.** The defaults exist only as the outcome of replaying every migration against an empty database. There is no file to read, diff or review.
2. **Corrections are hand-written, rare and late.** In six and a half years there has been exactly one, written after a merchant reported the drift.
3. **Nothing distinguishes a shipped rule from a merchant's own rule.** Ownership is inferred twice, by two different mechanisms, and both fail — so corrections either skip installations that need them or overwrite rates a merchant set on purpose.

A fourth problem is independent, but lands on the same screen and in the same rows: the Administration offers no safe way to schedule an announced rate change, and the move a merchant makes instead silently drops the country to the wrong rate.

The sections below give the evidence for each.

### The defaults are not written down anywhere

The rates were written into `Migration1589359936AddTaxCountryRules` in 6.3, and no artifact in the repository has stated them since.
The only way to answer "what rate does Shopware ship for Finland" is to run all database migrations.

### Corrections are hand-written, rare and late

Migrations run once per database and never again, so every later change is a new migration, backported to every supported branch.
Exactly one exists: `Migration1794852779UpdateDefaultTaxRules` ([#23006](https://github.com/shopware/shopware/pull/23006)) corrected six countries, two of them wrong for more than two years, and was written only after a merchant reported it.

### Ownership is declared twice, and both fail

The Administration decides whether a tax group is ours by matching its name against three snippet keys — `$te('global.tax-rates.' + tax.name, 'en-GB')` in `sw-settings-tax-list/index.js:214`.
The migration decides by `tax_rule.updated_at IS NULL`.

- A merchant who renames "Reduced rate" drops out of the first.
- A merchant who deletes a rule and recreates it with their own rate looks untouched to the second, and has it overwritten.
- `updated_at` was never evidence of ownership at all: the DAL leaves it null on insert, so a merchant's own rule is indistinguishable from one Shopware installed.

The failure runs in both directions.
Editing a rate once removes that country from every future correction, permanently and without notice, because `Migration1794852779UpdateDefaultTaxRules.php:91` carries `AND tax_rule.updated_at IS NULL`.
The opposite has already happened too: `Migration1589359936AddTaxCountryRules::isMigrationAllowed()` required `tax_rate IN (7,19) AND updated_at IS NULL`, so an installation that had touched its taxes before 6.3 never received the 28 country rules at all.

### The merchant cannot see any of it

The instruction Shopware actually ships for this is in `RELEASE_INFO-6.7.md`: *"Shops that adjusted these rules themselves keep their rules, and should compare them with the current rates."*
There is no screen on which to perform that comparison, and nothing in the installation records what the rate was when it arrived.

### Scheduling an announced change disables the country

The one correct way to schedule an announced change is to add a second rule carrying `active_from`. That is undocumented in the interface.
The move a merchant makes instead is to edit the existing rule and set the date on it, which deactivates that rule from the moment it is saved: `AbstractTaxRuleTypeFilter::isTaxActive()` excludes a rule whose `active_from` has not passed.
The country then resolves to the tax group's flat rate until the date arrives, with no validation, no warning and no sign in the grid that anything is wrong.

### Two constraints on any solution

**A stale default costs money in both directions, so the merchant has to be told.**
Over-stating a rate is not the cautious option: under § 14c (1) UStG the trader owes the excess shown on the invoice, and correcting it means re-issuing the invoice and refunding the customer.
Neither silently updating nor silently freezing a rate is defensible.

**Every rate has to stay directly editable.**
Germany's 2020 change gave about fourteen days' notice, Finland's 2024 change about nine weeks.
A model that answers "this row is locked, duplicate it to customise" fails at exactly the moment it is needed, which rules out the locked-defaults pattern `LockedField` establishes for CMS layouts and product sortings.

## Decision

We will own the defaults as data in the repository, and we will stamp every shipped row with the rate we ship for it, so provenance is a comparison between two columns on the same row instead of an inference.

Concretely:

1. Store the shipped rates in `src/Core/System/Tax/default-tax-rates.json`, maintained by two commands and reviewed as a diff.
2. Generate every tax migration from that dataset. No tax default is hand-written again.
3. Add `shipped_tax_rate`, `shipped_at` and `shipped_reviewed_at` to `tax_rule`, so "did the merchant customise this" is `tax_rate <> shipped_tax_rate`.
4. Identify the shipped tax groups by a new `tax.technical_name` instead of `tax.name`, so a rename does not drop a shop out of the update path.
5. Ship announced changes ahead of their date as a second, dated `tax_rule` row.
6. Show the merchant what was shipped, what is installed and what is shipped now — and reject the scheduling move that disables a country, offering the correct one instead.
7. Run the loop on a schedule: fetch the published rates, generate the migration, open a pull request. Acceptance is the only human step.

Nothing reads the dataset at runtime.
Loading and resolving tax rates is unchanged.
The dataset exists so that the currently installed rates can be read without setting up a shop, and so that migrations and validation have a single source of truth.

### The dataset

Holds one entry per shipped country, keyed by ISO code, in the three tax groups Shopware has always shipped.
An `upcoming` entry carries a rate that is published but not yet in force.
Beside the countries, a top-level `unresolved` key names the countries whose published reduced rates no longer map onto the two reduced slots without a decision.

```json
{
  "FI": {
    "Standard rate": 25.5,
    "Reduced rate": 13.5,
    "Reduced rate 2": 10,
    "upcoming": [{ "activeFrom": "2027-01-01", "Standard rate": 26 }]
  }
}
```

**Rates that do not fit the three groups stay out.**
**A country whose real tax law needs more than three brackets is a merchant configuration, not a default.**

The file answers "what rate does a fresh installation ship" without a database, and turns a correction into a diff a non-technical reviewer can read and understand.

### Two commands own the file

`bin/console sync:tax:default-rates` fetches the published rates from the EU Commission's TEDB and from GOV.UK for the United Kingdom, and rewrites the dataset.
It is the only writer, and it keeps the plausibility guards that reject an implausible rate, a stale period or a truncated response rather than committing it.

It maps the standard rate on its own, because a country has exactly one national standard rate and all 27 member states resolve unambiguously.
Reduced rates it maps by slot, and only while a country's published set keeps its shape.
A change in how many reduced rates a country levies, or a rate TEDB reports both as a parking rate and as a genuine reduced rate, stops the mapping for that country.
Which published rate belongs in which reduced slot is a tax-domain judgement, and mapping by order gets it wrong in silence: in #23006, Slovakia's reduced rate would have gone from 10 to 19 that way, Lithuania similarly, and only review caught it.

A stopped country keeps the rates it has and is recorded under `unresolved` in the same file.
Recording it is what makes it visible at all: leaving the entry untouched would leave a clean tree, and a clean tree opens nothing.
Keeping it in that file keeps one codeowner, one diff, and one open pull request as the deduplication.

`bin/console make:tax-migration` emits the migration and its test for the current dataset.

Both commands write into the shopware/shopware working tree, yet everything under `src/Core` ships in `shopware/core` and is present in every vendor installation.
Three decisions keep platform tooling from posing as shop tooling there:

1. The commands live in the DevOps area under its command namespaces — `sync:tax:default-rates` beside `sync:composer:version`, `make:tax-migration` beside `make:coverage` — not under `tax:`, where the command list would present rewriting the platform's defaults as an operation on the shop's own tax rates.
2. They are registered in the DevOps bundle's `services_dev.php`, which loads only when the kernel environment is `dev`, exactly as `make:coverage` already is. A production installation does not contain the commands at all.
3. A `dev` environment alone does not prove a monorepo checkout, because a plugin developer's vendor installation runs `dev` too. Each command therefore asserts it runs inside a `shopware/platform` project and aborts otherwise: every path it writes resolves into `vendor/` anywhere else.

Drift detection is then a diff, not a second implementation of the rate comparison: a scheduled job runs both commands and inspects the working tree.
A clean tree is the record that the review found nothing and changed nothing, which is what step 3 of #23032 asks for.
A dirty tree is the correction, already written, so the job opens a pull request instead of an issue.
Deduplicating reports, fingerprinting them and reconciling them against open issues all stop being necessary: an open pull request is its own deduplication.

A second check asserts the opposite direction.
After every migration has run, the rate each country and tax group resolves to must equal the dataset — which fails when the dataset is edited without generating the migration that carries the change.
It compares the rates that are in force, resolved the way `latestActivationDate()` resolves them, and not the rows: a database that has replayed an announced change holds both the dated row and the undated row it supersedes, and both are correct.
The `unresolved` block is not part of that comparison.

### Each shipped rule carries the rate Shopware ships

`tax_rule` gains three nullable columns.
`shipped_tax_rate` and `shipped_at` are `WriteProtected`, because migrations are their only writer and migrations do not pass through the DAL; this makes the baseline unforgeable through the API without introducing an endpoint to guard.
`shipped_reviewed_at` is writable.

This is the mechanism `dpkg` uses for configuration files: store a digest of the shipped version and compare it against the file on disk, rather than recording that an edit happened.
What the merchant is shown when the two disagree is `pacdiff --threeway` — what was shipped, what is here, what is shipped now.

| State | Condition | On a generated correction |
| ---- | ---- | ---- |
| Shopware | `tax_rate = shipped_tax_rate` | Updated. |
| Modified | `tax_rate <> shipped_tax_rate` | Never written; listed for review. |
| Yours | `shipped_tax_rate IS NULL` | Never written; nothing to compare. |

A generated migration writes `shipped_tax_rate` and `shipped_at` on **every** row the dataset owns, and writes `tax_rate` only where the two still agree.
`shipped_tax_rate` therefore always means the rate Shopware ships for that row today, never the rate it shipped at some earlier point.
The difference a merchant is shown is `tax_rate` against `shipped_tax_rate`, both present on the row — which is why nothing reads the dataset at runtime.

Storing the value rather than a flag decides two things a boolean would not:

1. **No write subscriber is needed.** Divergence is derived when the row is read, so there is no event to miss and no ordering to get right.
2. **A write that bypasses the DAL is caught.** Raw SQL, a direct import or a plugin writing through the connection moves `tax_rate` and leaves `shipped_tax_rate` behind, so the row reads as Modified and is protected. A `locked` flag or an `updated_at` check cannot see that case. This is not an extension of the contract — writing tax rules outside the DAL stays outside it — it falls out of comparing values instead of recording how a value was written.

### Identity survives a rename

Both the migrations and the Administration identify the shipped tax groups by `tax.name`, which the merchant can edit; `sw-settings-tax-list/index.js:193` does not gate the inline rename that the detail page disables.
Stored and displayed names already disagree, because `Reduced rate 2` is presented as "Super-reduced rate" through a snippet alias.

`tax` gains a nullable unique `technical_name`, set for the three shipped groups, following `mail_template`.
Every match on a tax group — in the generator, in the classification migration and in the Administration — uses it.
A merchant may then name the group whatever their accountant calls it without leaving the update path.

### Migrations are generated, never hand-written

The dataset is read when a migration is authored, not when it runs, so the generator inlines the rates into the migration it emits.
A generated migration states the target rates, not the change:

```php
private const RATES = [
    'FI' => [self::STANDARD_RATE => 26, self::REDUCED_RATE => 13.5, self::REDUCED_RATE_2 => 10],
    // one entry per shipped country
];

public function update(Connection $connection): void
{
    foreach (self::RATES as $iso => $rates) {
        foreach ($rates as $taxName => $rate) {
            $this->updateRate($connection, $iso, $taxName, $rate);
        }
    }
}
```

Which rows an entry owns is decided by `tax_rule.active_from`, because `TaxRuleCollection::latestActivationDate()` compares a `DateTimeInterface` against the `null` of an undated rule and therefore reads a dated row as soon as its date has passed.

| Dataset entry | Owns the country's rules in that tax group where |
| ---- | ---- |
| The current rate | `active_from` is null, or has passed |
| An `upcoming` entry | `active_from` equals that entry's `activeFrom` |

`updateRate()` writes `shipped_tax_rate` and `shipped_at` wherever the current rate owns the row, and sets `tax_rate` only where it still equals `shipped_tax_rate`.
It does not name the rate it replaces.
A rule the merchant has edited fails that comparison, is listed for review instead, and the merchant is told.

Making the replaced rate a precondition would be harmful.
An untouched rule holding neither the expected old value nor the new one — created between two corrections, missing a backport, or written to outside the DAL — is skipped in silence by a conditional update and left wrong indefinitely.
That is the drift this decision exists to remove.
A convergent statement repairs it instead, is re-runnable by construction, and leaves the generator a pure function of the dataset with no notion of a previous version.

A country and group that holds no rule yet is inserted, with the conditional `INSERT` that `Migration1794852779UpdateDefaultTaxRules::addReducedRate2()` established: only where the country already has a standard rule and holds no rule in that group.
A rule a merchant has edited blocks both paths, so it is neither updated nor duplicated.
An entry removed from the dataset emits nothing; a default once shipped is never deleted from a merchant's database.

### Announced changes ship ahead of their date

`tax_rule.active_from` already carries a future rate end to end: `EntireCountryRuleTypeFilter::match()` defers to `AbstractTaxRuleTypeFilter::isTaxActive()`, and `TaxRuleCollection::latestActivationDate()` picks the newest activated rule once several match.
Nothing in the shipped defaults uses it today.

An `upcoming` entry emits an `INSERT` carrying `active_from` instead of an `UPDATE`.
It is guarded on no rule existing for that country, tax group and activation date, and on the country still holding an untouched current rule in that group — the `tax_rate = shipped_tax_rate` precondition the `UPDATE` path already uses, written as the conditional `INSERT` of `Migration1794852779UpdateDefaultTaxRules::addReducedRate2()`.

The precondition is what leaves a merchant alone, not the activation date.
A dated row outranks an undated one the moment its date passes, so an unguarded `INSERT` would override an edited rule on that date, and would reinstate a country whose rules a merchant deleted on purpose.
A merchant who has edited or removed the current rule therefore receives no upcoming row at all, and their own rate keeps serving past the activation date, exactly as the `UPDATE` path already leaves it serving.

Once the date passes, the entry moves into the country's current rates.
The superseded row is left in place and converges with them: the current rate owns both rows from then on, so the next correction reaches the dated row the runtime reads as well as the undated one it no longer reads.

`latestActivationDate()` reduces with `$item->getActiveFrom() > $result->getActiveFrom()`, which compares a `DateTimeInterface` against the `null` of a rule installed without an activation date.
No shipped data exercises that comparison today, so the first generated migration using `activeFrom` comes with a test that pins it, alongside a second case: a dated row already in force, corrected by a later current-rate migration, to prove that the rate a country resolves to converges, and not merely the shadowed row.

A unique key on `(tax_id, country_id, tax_rule_type_id, active_from)` is added, which `Migration1572193798TaxRule.php` never created: without it, three contradictory rules for one country are accepted, and `latestActivationDate()` breaks the resulting `null > null` tie by collection order.

### What the merchant sees

The screens are specified in [the design study](assets/tax-rate-provenance/tax-rate-provenance-ux.html).
Four decisions in it are load-bearing and are recorded here.

**Keeping the merchant's rate is the default action**, as it is in the `dpkg` prompt.
Rows the merchant changed are never pre-selected for update, and no path applies a correction to a Modified row without someone choosing it.

**The notice is raised by a change, not by a difference.**
The review queue lists every row where `tax_rate <> shipped_tax_rate`, but the Administration raises a notice only where `shipped_reviewed_at IS NULL OR shipped_reviewed_at < shipped_at`.
A deliberate customisation is therefore acknowledged once and stays quiet; a later change to the same country raises it again.
Without that distinction the notice becomes permanent for any shop that has ever configured a rate, and a permanent notice is not read.

**Reverting and acknowledging are ordinary writes.**
Reset is `PATCH /api/tax-rule/{id}` setting `taxRate` to the row's `shippedTaxRate`, after which the divergence is gone by construction; "keep mine" is the same call setting `shippedReviewedAt`.
Neither needs an endpoint of its own, and both are available to anything that can already write a tax rule.

**The word "default" is not reused.**
The tax list's existing `Default` column means *preselected for new products* and is renamed `New products`, because a screen cannot carry two meanings of the word while asking the merchant to act on one of them.

### The scheduling guard

Setting a future `active_from` on the only rule a country has is rejected, with the correction offered rather than the change accepted silently.
The Administration offers to write the second rule instead, which is the shape the generator already emits for an announced change.

This is the narrowest fix to a live mispricing path, not a scheduling redesign.
An "in force today" marker, `active_until`, and overlap validation across rules are deliberately left out.

### Existing installations

One migration classifies what is already installed, and it is the last use of the `updated_at` heuristic.

For `entire_country` rules of the three shipped groups in the shipped countries it sets `shipped_tax_rate` to the current dataset value and `shipped_at` to the dataset date — unconditionally, for edited and untouched rows alike.
Untouched rows then equal it and read as Shopware; edited or drifted rows read as Modified against the rate that is current, which is the comparison the merchant needs.
Every other row keeps `shipped_tax_rate` null and reads as Yours.
The heuristic selects the candidate rows and decides nothing else, so no knowledge of what was historically shipped is required, and a wrong guess cannot overwrite a rate.

### Who does what, and when

| Step | Done by | When |
| ---- | ------- | ---- |
| Rewrite the dataset from the published rates | `sync:tax:default-rates` | Monthly, on a schedule |
| Generate the migration and its test | `make:tax-migration`, in the same run | Only when the dataset changed |
| Open one pull request carrying dataset, migration and test | The same run | Only when the dataset changed |
| Accept or reject the rates | Codeowner of the dataset | On that pull request |
| Set the `backport-` labels | Reviewer | Before merge |
| Cherry-pick onto the supported branches | `backport.yml` | On merge |
| Assert the rates in force equal the dataset | CI | Every pull request touching the dataset or a tax migration |

Monthly rather than the two months #23032 asks for, because rate changes take effect on the first of a month and a run that finds nothing costs nothing.
A run that cannot reach a source fails and opens nothing: an unreachable authority is not evidence that a rate is unchanged.

Acceptance is the only routine human step, and it is the only one that should be.
A rate is a legal fact published by an authority, so the review exists to let the checkout team see a change before it ships, not to derive the number a second time.
The slot a reduced rate belongs in is not such a fact, which is why an `unresolved` entry asks for a classification instead of burying a guess in a mapped number.
`default-tax-rates.json` gets a codeowner entry for that team.

The generated migration goes into the oldest supported major namespace, `V6_6` today, as #23006 did: a migration authored in the current development namespace cannot be cherry-picked onto a branch where that namespace does not exist.

The check in #23417 is the interim form of the freshness step and is replaced once the commands exist.
Its parsing — in particular the TEDB envelope and the scoping of the rate element — is ported rather than derived from the specifications a second time.

## Consequences

**What this fixes**

1. The current defaults are readable, diffable and reviewable without a database; a rate change appears in a pull request as a number, not as SQL.
2. A generated migration converges on the dataset instead of applying a delta, so an installation that missed an earlier correction is repaired by the next one rather than staying wrong indefinitely. A dated row whose date has passed converges with it, so a correction reaches the row the runtime actually reads.
3. A merchant can answer where a rate came from, whether it still matches what Shopware ships, and what they give up by changing it — none of which is answerable today, on any screen.
4. A correction reaches an installation that edited an unrelated country, which the `updated_at` predicate blocked at row granularity and `isMigrationAllowed()` once blocked for an entire installation.
5. A rule written outside the DAL is left alone, because such a write moves `tax_rate` away from `shipped_tax_rate` and the row reads as edited. Writing tax rules outside the DAL remains outside the contract; the protection is incidental to comparing values, not a promise.
6. A rule deleted and recreated by a merchant is safe, because it carries no baseline. This is the data-loss case raised in review of #23465, and it closes without fingerprinting rates against the dataset's git history.
7. A rate correction reaches a merchant without anyone having noticed anything, and nothing in the loop depends on a recurring calendar task — the part of #23032 that had no owner, and why the 2020 rates survived six years.
8. Announced changes can ship before they take effect. That row appears only where the default is still untouched, so a merchant who configured the country never receives one.

**What it costs**

9. Three columns, one index and one classification migration are added to `tax_rule`, and `technical_name` to `tax`. The runtime read path, the resolution order and `latestActivationDate()` are unchanged.
10. The Administration gains a route, a modal and a grid column, all additive; no capability is removed and every rate stays directly editable.
11. `shipped_tax_rate` holds the current shipped rate, not the originally shipped one, so a Modified row cannot show how far it has drifted across several corrections. The three-way comparison the merchant acts on needs only the current one, and keeping a history would make the migration a writer of per-row history for a value the dataset already versions in git.
12. The guard narrows a path that is legal today, so a merchant deliberately scheduling a country into fallback has to confirm. That path is far more often the mistake than the intent.
13. A country whose set of reduced rates changes shape parks in `unresolved` and ships no new rate until someone classifies it: a deliberate delay, chosen over a silently wrong slot.
14. Two commands are new tooling to maintain, and a dataset edit that bypasses the generator produces no migration at all; the check asserting the rates in force against the dataset is what catches that.
15. The commands follow the DevOps tooling pattern: absent from a production installation, present but refusing to run in a `dev` environment outside the monorepo. The scheduled job has to boot the kernel with `APP_ENV=dev` for them to exist.
16. Both checks still need an installed Shopware, because the commands boot the kernel. What disappears is the second implementation of the rate comparison, not the installation step.
17. A merchant who ignores the notice is no worse off than today, and is now ignoring something rather than never having been told.


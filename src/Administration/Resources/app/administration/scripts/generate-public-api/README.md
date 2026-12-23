# Public API snapshot generator

This folder generates the snapshot of the Administration public API in `public-api/`.
It also holds the break check, which compares the snapshots of two commits, and the fixtures for both.

The format of the generated files, the markers, and the steps to add a new part are described in `technical-docs/11-code-quality/03-public-api-snapshot.md`.
This file explains how the code is organised.
Each file says in its header, or above the one thing it exports, what it does.

## Folders

A run goes through the folders in this order.
A source file only imports from its own folder and from the folders above it in the table.
A spec also imports from `testing/` and from the step it observes the result through, mostly `snapshot/`.

| Folder | What it holds |
|---|---|
| `helpers/` | Small pure functions that every step may use, such as the code point order. It imports from no other folder |
| `source/` | Lists and reads the source files, from a checkout or from a commit in git, and knows where this checkout is |
| `model/` | The public API as data: the types every later step works on, without a parser and without file access |
| `read/` | Turns the sources into the model, with `template/` for Twig and Vue templates, `options/` for the options object of a component, `services/` for the registered services, `stores/` for the registered stores, `globals/` for the `Shopware` object, `admin-modules/` for the registered modules, `snippets/` for the snippet folders and `registries/` for the folders that register filters, directives and ACL privileges |
| `snapshot/` | Prints the model into the files of `public-api/` |
| `break-check/` | Compares two models, with `facts/` for what the rules compare about a unit and `rules/` for the rules |
| `compare-page/` | The page that shows the stored reports of the pipeline, or runs the break check in the browser, and its Worker. See "Compare page" |
| `testing/` | The fixture cases, their runner, and the example components, services, stores, `Shopware` objects, modules, snippet folders and registry folders the specs share |

`generate.ts` and `check.ts` are the two commands, and `compare-page/build.ts` builds the page.
`snapshot/` and `break-check/` take one thing from `read/`: `buildModel` with its options, which they call to get a model.

## How a run works

```mermaid
flowchart TD
    subgraph source["source/"]
        tree["source-tree.ts<br/>lists and reads the source files"]
    end
    subgraph read["read/"]
        registry["component-registry.ts<br/>finds the registered components and the core overrides"]
        blocks["template/template-blocks.ts<br/>reads the blocks of a template as a tree"]
        chain["template/extend-chain.ts<br/>merges the trees along the extend chains and applies the overrides"]
        rendered["template/rendered-template.ts<br/>the merged template of a component as HTML, parsed once"]
        structure["template/block-structure.ts<br/>reads the v-if chains, variables and crossings of a merged template"]
        templateMembers["template/template-members.ts<br/>reads the slots, refs and position identifiers of a merged template"]
        options["options/component-options.ts, options/option-members.ts<br/>find the options object and read the members it declares"]
        dataSets["data-sets.ts<br/>reads the data sets the script of a component publishes"]
        flags["flag-conditions.ts<br/>current state, major state or both"]
        services["services/, stores/, globals/, admin-modules/, snippets/, registries/<br/>find the registered services, stores and modules, the objects of the Shopware object, the snippet folders and the folders of filters, directives and privileges, and read what is behind each one"]
        relayed["template/relayed-positions.ts<br/>adds the positions that the host of a position identifier renders from it"]
        build["build-model.ts<br/>puts one unit per component together and adds the other units"]
    end
    subgraph model["model/"]
        data["model.ts, blocks.ts, members.ts, flag-states.ts, source-line.ts<br/>the public API as data"]
    end
    subgraph snapshot["snapshot/"]
        printers["print-report.ts, print-members.ts, print-index.ts<br/>print the files"]
        files["snapshot.ts<br/>collects all printed files"]
        committed["committed-snapshot.ts<br/>writes them to public-api/"]
    end

    tree --> registry --> chain
    tree --> blocks --> chain --> rendered --> structure --> build
    rendered --> templateMembers --> build
    templateMembers --> relayed --> build
    registry --> options --> build
    registry --> dataSets --> build
    tree --> services --> build
    flags -.-> registry
    flags -.-> blocks
    build --> data --> printers --> files --> committed
```

`generateSnapshot` in `snapshot/snapshot.ts` returns the files in memory, so the tests run without touching the disk.
`snapshot/committed-snapshot.ts` is the only file that writes to `public-api/`.

Every element in the model carries a `FlagStates` value that says in which of the two flag states it exists.
`read/build-model.ts` limits the elements of a component to the states in which the component is registered, so the printers only split or merge states.
A new kind of element goes through `existingIn` in `componentUnit`.

`read/template/template-blocks.ts` replaces every `{% block %}`, `{% endblock %}` and `{% parent %}` with an HTML comment and parses the result with `@vue/compiler-dom`.
That way Twig blocks and `<sw-block>` elements end up in one tree, and the `v-if` chains around a block decide its flag state.
`read/template/template-nodes.ts` holds the parser call and the node helpers that the template readers share.
`read/template/flag-branches.ts` follows the `v-if` chains of a parsed template for `template-members.ts`.
The tree keeps the order of the source, because the merge in `extend-chain.ts` depends on it.
The tree also keeps the HTML between the Twig tags as markup, which the merge carries along without reading it.
`listBlocks` in `read/template/block-tree.ts` turns a merged tree into the entries of `model/blocks.ts`, which the printers use.

`read/template/extend-chain.ts` follows the rules of `src/core/factory/template.factory.js` and names the function of the runtime above each of its own.
A block keeps two flag state values: `within`, the conditions between it and the block around it, and `states`, where it renders.
When a redeclaration moves content to another place, `states` is computed again from `within`, because the conditions around the old place no longer apply.

`read/template/rendered-template.ts` puts the merged tree of a component together as one template again and parses it once more.
What an override can rely on depends on the template Vue compiles, and a block of an extend child sits between markup of its parent.
`block-structure.ts` and `template-members.ts` both read that template, so neither needs rules of its own for `{% parent %}` or for a block that moved.

`template-members.ts` also reads the relays of a template: an element that gets the position identifier of its component, alone or followed by a string, as `:position-identifier="positionIdentifier + '__before'"`, or the attributes of a component without that prop through `v-bind="$attrs"`.
Which components are hosts is only known once all of them are read, so `read/template/relayed-positions.ts` adds the positions that follow from the relays in a second pass over all components.
A relay carries the `@deprecated` markers of the blocks around it in its host, and the position that follows from it keeps them as `hostDeprecations`, so a deprecated block in the host announces its removal.

`model/members.ts` describes a member of a component: a prop, a method, a slot, a ref and so on.
Every kind is a list of named members with a few details of its own, so the printer and the rules of the break check handle all kinds the same way.
A new kind needs its details and its entry in `MEMBER_KINDS`, a reader, a line format in `snapshot/print-members.ts` and an entry in `COMING_AND_GOING` in `break-check/rules/member-rules.ts`.
The compiler reports each of these while it is missing, and also a kind with a type that `TYPED` in `member-rules.ts` does not list.
A kind that plugin code calls has to join `CALLABLE_KINDS` in `model/members.ts` by hand, which gives it the rules for parameters and results.
A kind whose names plugin code uses without the unit that holds them has to join `SHARED_NAMES` there, which lists its names in `index.json` and lets the break check look for a name in other units.
A member of such a kind is public API in a private unit too, unless its own comment says `@private`.
`throughSdk` marks the kinds that extensions reach through the Extension SDK, which have no such comment and are always public, and whose names the break check follows when they move to another component.
`read/options/option-members.ts` reads the kinds of the options object from the syntax tree, with one reader per option in `SECTIONS`, and never runs the source.
`read/options/option-helpers.ts` lists the helpers that components spread into `computed` and `methods`, with the names each call adds.
What the reader cannot resolve becomes a note in the report, because a member that silently goes missing would look like a removed API.
`read/data-sets.ts` reads the data sets a component publishes from every `publishData` call in its script, whichever method holds the call.
It notes the entries of `methods` that hold the calls, and a second pass gives an extend child the data sets of its parent, without those whose methods the child replaces.
`break-check/facts/member-facts.ts` therefore does not inherit data sets again.
`read/script-nodes.ts` holds the node helpers for scripts, as `template-nodes.ts` does for templates.

`read/declarations.ts` finds what a name in a script stands for: a `const`, a function or a class of an enclosing scope or of the file, or what an import brings in.
`read/services/service-registry.ts` finds the registrations with it, and `provided-object.ts` follows a provider to what it returns.
`read/resolved-object.ts` says what such a value is as an object: an instance of a class, an object literal, a class or a function.
`read/object-members.ts` reads the members of a class or a literal, and `service-units.ts` puts the units together, with the classes that services are instances of.
The readers of the stores and of the `Shopware` object use `resolved-object.ts` and `object-members.ts` too, so both stand beside the folders of the unit kinds.
`read/member-reading.ts` holds what the readers of members share: the name, line and comment of a member, the signature of a function, the walk over the members of an object literal, and what a value is to code that reads it.
A service has the member kinds `property` and `method`, so the printers and the rules for a method are those of a component.
`read/stores/store-registry.ts` finds the `Store.register` calls, `store-members.ts` reads the state, getters and actions of an options store and of a setup store, and `store-units.ts` puts the units together.
`read/admin-modules/module-registry.ts` finds the `Module.register` calls, `routes.ts` reads the routes and the navigation of a manifest with the names and paths that `src/core/factory/module.factory.ts` gives them, and `module-units.ts` puts the units together.
`read/snippets/snippet-units.ts` reads the English files and the `deprecated.json` of every folder that `SNIPPET_FOLDERS` in `scripts/public-api-source-files.ts` names, and `snippet-signature.ts` reads the placeholders and plural forms of a text with the message parser of vue-i18n.
`read/registries/named-registrations.ts` finds the `Filter.register` and `Directive.register` calls and reads the signature of a filter, `privileges.ts` reads the roles of every `addPrivilegeMappingEntry` call with their dependencies and privileges, and `registry-units.ts` groups what they read by folder.
A snippet folder and a registry folder are both a `FolderUnit`, which `read/folder-units.ts` builds from what their readers find, and `FOLDER_KINDS` in `model/model.ts` lists the kinds of folder.
An action is a callable kind like a method, see `CALLABLE_KINDS` in `model/members.ts`, so the rules for a method run on it.
`read/registered-units.ts` builds what a service and a store share: the files, the visibility and the markers of a unit that a script declares.
`unitOf` builds a unit from its parts, which the `Shopware` object uses too, and `objectDoc` reads the comments about an object for a service and for the `Shopware` object alike.
`read/global-interfaces.ts` reads `ServiceContainer` and `PiniaRootState`.
`read/globals/global-units.ts` builds the units of the `Shopware` object: it starts at `ShopwareClass` and follows every member that holds an object, two objects down.
`read/declarations.ts` follows `object.member`, a namespace import, a destructuring and the global name `Shopware` for it, and `resolved-object.ts` says what a getter returns and what a member of an object is.
`read/vue-values.ts` names the calls of Vue that build state or a getter, for the readers of stores and of objects.
A member that names a declaration of another file gets the comments of that declaration from `namedValue` in `read/member-reading.ts`.
`declarationDocs` in `read/script-nodes.ts` decides which comment speaks for a value.

`snapshot/report-outline.ts` holds the lines and sections a report is made of, and the file around them.
`print-report.ts` fills it for a component, `print-registered-reports.ts` for the services and for the stores of a source file, `print-folder-reports.ts` for a folder of snippets, filters, directives or privileges, and `print-members.ts` prints the member sections of all of them.

## How the break check works

```mermaid
flowchart TD
    git["source/git-source-tree.ts<br/>reads the sources of a commit out of git"]
    subgraph check["break-check/"]
        command["check-command.ts<br/>reads the arguments of check.ts and decides the exit code"]
        commits["commit-check.ts<br/>builds the models of two commits"]
        units["units.ts<br/>the components, services, stores, Shopware objects, modules and snippet folders of a model as units, and what the check knows per kind"]
        compared["compared-units.ts<br/>puts every unit beside itself at the other commit, with what all units share under a name and the names that moved between units"]
        facts["facts/<br/>what the rules compare about a unit in one flag state"]
        rules["rules/<br/>what a rule is made of, the rules per kind of change, and the list of all rules"]
        classify["break-check.ts<br/>runs the rules per unit and state, then decides the group"]
        whole["unit-changes.ts<br/>reports a unit that is gone, new or private"]
        announced["announcements.ts<br/>decides whether a marker announced a change"]
        use["plugin-use.ts<br/>how plugin code uses a unit of each kind, for the texts"]
        print["print-findings.ts<br/>prints the summary"]
        github["github-report.ts<br/>prints the annotations and the job summary for GitHub Actions"]
    end

    command --> commits
    git --> commits --> units --> compared --> classify
    facts --> rules --> classify --> print
    print --> github
    units --> whole --> classify
    announced --> classify
    announced --> whole
    use --> classify
```

`classifyChanges` in `break-check/break-check.ts` takes the models of two commits and returns findings, without touching git or the disk.
A rule knows nothing about flag states, markers or visibility.
It gets the facts of one unit in one state at the base and at the head, and returns the changes with the element each one is about.
`units.ts` turns the components, the services, the stores, the modules and the folders of snippets, filters, directives and privileges of a model into units, so the rules run on all of them.
It also makes a unit of each class that services are instances of, which only reports a change that several of its services share.
A service or a store has no template, so its facts hold no blocks and the block rules find nothing.
`compared-units.ts` puts every unit beside itself at the other commit, and beside nothing when that commit does not have it.
Most rules skip a unit, or a flag state of it, that only one commit has.
A rule with `acrossUnits` does not: it is about a name that all units share, as the rules for position identifiers, data sets, routes, navigation entries, snippet keys, filters, directives and privileges are.
`reachable` in the facts says where a plugin finds a name at the commit: in the unit, and for those kinds also in other units that have it as public API.
For a route, a navigation entry, a snippet key, a filter, a directive or a privilege, that is every unit, so such a rule sees that another unit took a name over.
For a position identifier or a data set it is every unit that holds the name at this commit only, or every unit when the commit does not have the unit.
So a component that drops a name that another one kept still reports it.
A unit that is gone took its elements with it, so `break-check.ts` lets the marker that announced its removal announce theirs too.
`break-check.ts` joins what a rule found in both states, and then decides whether the unit is private and whether an extend child or a service only inherits the finding.
`announcements.ts` decides whether a marker announced the change.
The text of a finding gets the wording for its kind of unit from `plugin-use.ts`: a plugin reaches a method of a component through `$super`, one of a service through `Shopware.Service('<name>')`, and an action of a store through `Shopware.Store.get('<id>')`.
`unit-changes.ts` compares the units themselves and reports a service, a store or a module that only one commit has, or that became private.
An object of the `Shopware` object comes and goes with the member that holds it, so the member rules report it there.
`unit-changes.ts` reports it only when both commits have that member and the snapshot can read the object behind it in one of them only.
`rules/texts.ts` holds the texts that such a finding shares with the one about a member, and `findingFor` in `finding.ts` puts both kinds of finding together.

`explainChanges` returns the same findings with a `detail` each, for a view that shows one finding at a time.
The detail holds a headline that names the element, the line of the element at the base commit, the comment that the fix adds, and plugin code that the change breaks.
A rule writes the headline and the comment beside its other texts, and a rule of the group `Break` does not compile without a headline.
The plugin code belongs to the element of a change and comes from `plugin-use.ts`: a template override for a block, and for a member the way plugin code of its kind of unit uses it.
A rule only sets its own when that code would not break, as an override of a moved block still works.
`rules/texts.ts` builds the tags of the markers once, for the text of the fix and for the comment.
`classifyChanges` leaves the detail out, so the summary and the fixtures do not change with it.
`break-check/comparison.ts` adds the code of each break to its detail, cut out of both source trees by `break-check/finding-code.ts`, and the command and the page both use it.
A new rule for blocks is one entry in `BLOCK_RULES`, and one for members an entry in `MEMBER_RULES`.
A new kind of unit is one entry in `UNIT_KINDS` in `units.ts`, with how the model lists its units and how plugin code uses one.
`rules/member-rules.ts` builds the rules for a member that is gone or new from `COMING_AND_GOING`, which has one entry per kind, so a new kind gets them without a rule of its own.
The rules for another part of a component get a file of their own in `rules/` and join `RULES` in `rules/index.ts`.
Its facts get a file of their own in `facts/` and join `UnitFacts` in `facts/unit-facts.ts`.

## Compare page

The page shows the report of the break check for a pull request, or for two branches, tags or commits.
On the left is a tree of the changed units with a search, on the right the summary or the picked entry.
A break says in a sentence what changed and has three tabs: the changed code, plugin code that breaks, and a hint how to fix it with the places it is about.
The file name of the changed code links to that change in the GitHub diff of the two commits.
The hint is text only, because no generated code fits every change. Its marker has a copy button.
It runs at https://public-admin-api-compare.shopware-team.workers.dev.

`?pr=23448` shows the latest report that the pipeline stored for the pull request.
`?pr=23448&base=<hash>&head=<hash>` shows the report of one push, which is the link of the commit status.
`?base=v6.7.0.0&head=trunk` shows a stored report of the two commits if there is one, and compares in the browser otherwise.

### Reports of the pipeline

`.github/workflows/public-api-report.yml` runs on every push to a pull request into trunk that changes the Administration or `feature.yaml`:

1. It sets the commit status "Public API" to pending and stores a pointer with the state `building`.
2. It fetches the merge base and the head of the pull request as git objects and runs `check-public-api --report-only --json`.
3. It stores the report, sets the pointer to `ready` and the status to success with the counts, linking the report.
   A run that fails, is cancelled or times out sets the pointer to `failed` and the status to error, linking the run.
   A run that a newer push cancelled leaves both to the run of that push.

A pull request of this repository runs on `pull_request`, with the workflow and the checker of its merge with trunk.
So a pull request that branched off before the checker existed still gets a report.
A pull request from a fork gets no secrets there, so it runs on `pull_request_target` with the workflow, the checker and the dependencies of trunk.
For a fork, the workflow never installs, builds or runs anything of the pull request: the checker only parses the files of the two commits.
The job fails when it can't build or store the report, also while the R2 secrets are missing.
`.github/bin/public-api-report.bash` stores the pointer and the report and sets the status.

The bucket holds two kinds of objects, which expire after 30 days:

| Key | Content |
|---|---|
| `pulls/<number>.json` | The latest run: `state` (`building`, `ready` or `failed`), `base`, `head`, `runUrl`, `updatedAt` |
| `reports/<base>..<head>.json` | The report: `version`, `checker`, `base`, `head`, `majorFlags`, `generatedAt`, `findings` with the `detail` of each finding, and for breaks and announced changes the `code` that `break-check/finding-code.ts` cut out of both commits |

`break-check/report.ts` defines the report.
The page refuses a version it doesn't know and offers to compare in the browser instead.

### Comparing in the browser

Without a stored report, the page loads the file lists of both commits from the GitHub REST API and the files from raw.githubusercontent.com, without a login.
That also works for the commits of a fork.
GitHub allows 60 API requests per hour and address without a login, and a comparison takes two to four.
The page reads the major flags from `feature.yaml` of the head, as the command does.

Build it in the Administration folder:

```bash
npm run build-public-api-page
```

The result is `compare-page/dist/`, with `index.html`, one script and one stylesheet.
Opened as a file, the page has no stored reports and always compares in the browser.

### Deployment

`.github/workflows/public-api-page.yml` deploys the page and its Worker from trunk whenever the checker or the page changes, so the browser uses the same checker as the pipeline.
`compare-page/wrangler.json` configures the Worker, and the Cloudflare account comes from the secrets of the workflow.

The report workflow needs the R2 secrets in pull requests, so they are repository secrets.
Everyone with write access to the repository can read them through a workflow of a pull request, so they may only reach the bucket:

| Repository secret | Content |
|---|---|
| `PUBLIC_ADMIN_API_R2_ENDPOINT` | `https://<account id>.r2.cloudflarestorage.com` |
| `PUBLIC_ADMIN_API_R2_ACCESS_KEY_ID`, `PUBLIC_ADMIN_API_R2_SECRET_ACCESS_KEY` | An R2 API token with "Object Read & Write" on the bucket `public-admin-api-reports` only |

The Worker serves the page that asks for a GitHub token when GitHub limits the requests.
Whoever can deploy the Worker can replace that page with one that sends the token elsewhere.
So the Worker secrets live in the environment `public-api-page`, whose deployment branches are limited to `trunk`.
GitHub doesn't start a job of another branch in that environment, so a workflow of a pull request never gets them.
They must not exist as repository secrets as well.

| Secret of the environment `public-api-page` | Content |
|---|---|
| `PUBLIC_ADMIN_API_WORKER_API_TOKEN` | An account-owned API token with the role Editor on the Worker `public-admin-api-compare` only |
| `PUBLIC_ADMIN_API_CLOUDFLARE_ACCOUNT_ID` | The id of the Cloudflare account |

Both workflows fail while their secrets are missing.

Someone with access to the Cloudflare account sets up the rest once, because these tokens can't:

1. The bucket `public-admin-api-reports`.
2. The Worker `public-admin-api-compare`, for example from the Hello World template. A token can only be scoped to a Worker that exists, and the first deploy replaces it.
3. The lifecycle rules of the bucket from `compare-page/worker/lifecycle.json`: stored reports and pointers expire after 30 days.
   In `compare-page/`, run `npx wrangler r2 bucket lifecycle set public-admin-api-reports --file worker/lifecycle.json` with a login that may change the bucket, or create the same rules in the dashboard.

| File | What it does |
|---|---|
| `view/compare-page.vue`, `main.ts`, `index.html` | The field, the progress, the notices and the report. `main.ts` mounts it with Vue and the Meteor components |
| `view/report-split.vue`, `view/split-*.vue` | The report: the tree of the changed units with its search on the left, the summary or the detail of the picked entry on the right |
| `view/clusters.ts`, `view/split-tree.ts`, `view/findings.ts` | Group the findings by unit, merge the ones that share a rule and a fix, and build the tree |
| `view/code-diff.vue`, `view/fix-*.vue`, `view/kind-names.vue`, `view/code-name.vue` | The parts of the detail: a block of code, the fix and its places, and the names of new elements |
| `compare-session.ts` | Loads what `compare-request.ts` decided and keeps the state the page draws. Asks again while the pipeline builds a report |
| `compare-request.ts` | Decides what the page shows for an address or the field: a stored report, a notice, or a comparison in the browser |
| `report-store.ts` | Reads pointers and reports from the Worker. Without a Worker, the page compares in the browser |
| `worker/worker.ts` | The Worker: answers `api/pulls/<number>` and `api/reports/<base>..<head>` from the bucket. Cloudflare serves `dist/` itself |
| `remote-source-tree.ts` | Loads the source trees of commits from a remote, as `source/git-source-tree.ts` reads them from git. A file that two commits share is loaded once |
| `github.ts`, `repository.ts` | The remote: resolves a pull request to its head and the commit it branched off, lists the files of a commit and reads them. `repository.ts` builds the links to source lines |
| `content-cache.ts` | Keeps loaded files in the Cache Storage of the browser by their git hash, so the next comparison only loads what changed |
| `browser-report-store.ts` | Keeps the report of a comparison in the browser, by the checker and both commits, so the next visit shows it without asking to compare again |
| `browser-caches.ts` | What both caches share: the parts of the Cache Storage they use, and staying quiet when the browser refuses it |
| `build.ts`, `browser-stubs/` | Builds one script and one stylesheet with Vite. The stubs stand in for `node:fs` and `node:path`, which the generator modules import for reading a checkout |

## Rules the code follows

- The generator throws when it cannot read something, for example a block that belongs to no registered component.
  A silent gap in the snapshot would look like a removed API.
- The same sources always give the same bytes.
  Everything is sorted with `byCodePoint`, and the files contain no absolute paths, line numbers or dates.
- The major and the released flags are arguments of `generateSnapshot`.
  The feature flags that are active in the process have no effect on the result.

## Tests

| Spec | What it checks |
|---|---|
| `testing/fixtures.spec.ts` | Every case in `testing/__fixtures__/` against its hand-written expected output |
| `snapshot/snapshot.spec.ts` | Single behaviours of the generator on small source trees given as strings |
| `read/template/extend-chain.spec/snapshot.spec.ts` | How the snapshot shows extend children and core overrides, and the chains the generator rejects |
| `read/template/extend-chain.spec/runtime.spec.ts` | The merged blocks against the runtime: one case per merge rule, and every component of the real Administration |
| `read/template/block-structure.spec/snapshot.spec.ts` | How the snapshot shows the context of a block and the crossings, also for extend children |
| `read/template/block-structure.spec/compiler.spec.ts` | The context and the crossings against the Vue compiler, for every block of the real Administration |
| `read/options/option-members.spec/snapshot.spec.ts` | How the snapshot shows each kind of member, in every form the sources write one |
| `read/options/option-members.spec/runtime.spec.ts` | The member names against the options objects at runtime, for every component of the real Administration |
| `read/extension-sdk.spec/snapshot.spec.ts` | How the snapshot shows a position identifier and a data set, also in a private component and in the index |
| `read/extension-sdk.spec/sources.spec.ts` | The position identifiers and data sets against a text search of the sources, for every file of the real Administration |
| `read/services/service-units.spec.ts` | How the snapshot shows a service, for every way the sources register and declare one, and the registrations the generator rejects |
| `read/stores/store-units.spec.ts` | How the snapshot shows an options store and a setup store, and the registrations the generator rejects |
| `read/admin-modules/module-units.spec.ts` | How the snapshot shows a module, its routes and its navigation entries, and the registrations the generator rejects |
| `read/admin-modules/route-flag-states.spec.ts` | How the snapshot shows a route, its options and its children when a check of a major flag decides them, and what it notes when it cannot follow the check |
| `read/admin-modules/runtime-routes.spec/` | The routes and navigation ids of the snapshot against the registry of the real module factory, with every module of the checkout registered, once per flag state, and no `unresolved` note in any module |
| `read/snippets/snippet-units.spec.ts` | How the snapshot shows the keys of a snippet folder, which folders and files it reads, and the files the generator rejects |
| `read/registries/registry-units.spec.ts` | How the snapshot shows filters, directives and privileges, what a comment hides, what it notes, and the registrations the generator rejects |
| `read/registries/runtime-registries.spec.ts` | The filters, directives and privileges of the snapshot, and what each role selects and grants, against the filter and directive registries and the privileges service, with every module of the checkout registered |
| `read/globals/global-units.spec.ts` | How the snapshot shows the `Shopware` object and the objects below it, with their visibility |
| `break-check/break-check.spec/block-rules.spec.ts` | What each rule of the break check reports for a change to the blocks |
| `break-check/break-check.spec/member-rules.spec.ts` | What each rule of the break check reports for a change to the members |
| `break-check/break-check.spec/extension-sdk-rules.spec.ts` | What the break check reports for a change to a position identifier or a data set, also in a private component and across components |
| `break-check/break-check.spec/relayed-position-rules.spec.ts` | What the break check reports for a position that a host renders from the position identifier it takes, such as `<id>__before` of `mt-card` |
| `break-check/break-check.spec/inherited-data-set-rules.spec.ts` | What the break check reports for a data set that an extend child publishes with the code of its parent |
| `break-check/break-check.spec/method-rules.spec.ts` | What each rule of the break check reports for a change to the parameters, the result and the return type of a method |
| `break-check/break-check.spec/service-rules.spec.ts` | What the break check reports for a service that is gone, new or private, and for a change to its members |
| `break-check/break-check.spec/global-rules.spec.ts` | What the break check reports for the members of the `Shopware` object, and for an object below it that comes, goes or becomes private |
| `break-check/break-check.spec/store-rules.spec.ts` | What the break check reports for a store that is gone, new or private, and for a change to its state, getters and actions |
| `break-check/break-check.spec/module-rules.spec.ts` | What the break check reports for a module that is gone, new or private, and for a change to its routes and navigation entries |
| `break-check/break-check.spec/snippet-rules.spec.ts` | What the break check reports for a snippet key that is gone, new, announced or moved, and for a change to its placeholders and plural forms |
| `break-check/break-check.spec/registry-rules.spec.ts` | What the break check reports for a filter, a directive or a privilege that is gone, new, announced, private or moved, for a change to the signature of a filter, and for a privilege with another category or parent |
| `break-check/break-check.spec/role-rules.spec.ts` | What the break check reports for a role that selects or grants less or more, and for a dependency or a privilege that it still resolves to through its other items |
| `break-check/break-check.spec/verdict.spec.ts` | What the break check reports as announced, private or inherited by an extend child |
| `break-check/break-check.spec/finding-details.spec.ts` | What the break check says about a finding beyond the summary: the headline, the line at the base commit, the comment of the fix and the plugin code |
| `break-check/finding-code.spec.ts` | The changed code for findings of two example trees |
| `break-check/commit-check.spec.ts` | The break check on the commits of a repository that `testing/example-repository.ts` creates |
| `break-check/check-command.spec.ts` | The options and exit codes of `check.ts`, its output for GitHub Actions and the JSON report |
| `break-check/report.spec.ts` | Which stored reports the page reads |
| `compare-page/remote-source-tree.spec.ts`, `compare-page/github.spec.ts`, `compare-page/repository.spec.ts` | The break check on two commits that a stand-in for GitHub serves from a fixture case, what the page asks GitHub for, and the links to source lines |
| `compare-page/view/compare-page.spec/`, `compare-page/content-cache.spec.ts`, `compare-page/browser-report-store.spec.ts` | The page from the address or the field to the stored, computed or kept report and the detail of a break, and the caches. `page.ts` mounts the page for the specs there |
| `compare-page/worker/worker.spec.ts` | What the Worker answers, and that it reads nothing else from the bucket |
| `snapshot/committed-snapshot.spec.ts` | The real Administration: the committed snapshot is up to date and holds nothing machine-specific |
| `../public-api-source-files.spec.ts` | The files the snapshot reads, and its snippet folders against those that `src/Administration/Snippet/SnippetFinder.php` loads |
| `testing/fixture-runner.spec/`, `break-check/print-findings.spec.ts` | The fixture comparison and the summary of the break check |

`testing/example-components.ts`, `testing/example-services.ts`, `testing/example-stores.ts`, `testing/example-globals.ts`, `testing/example-modules.ts`, `testing/example-snippets.ts` and `testing/example-registries.ts` build the small source trees that the specs share, and `testing/example-repository.ts` the git repository for the specs that compare commits.

Run them in the Administration folder:

```bash
npx jest --collectCoverage=false scripts/generate-public-api
```

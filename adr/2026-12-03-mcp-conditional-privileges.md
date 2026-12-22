---
title: MCP tools declare conditional privileges with #[McpToolRequires] and the tool executor enforces them
date: 2026-12-03
area: framework
tags: [framework, mcp, ai, acl, privileges]
---

## Context

An Admin MCP tool declared its privileges twice.
`#[McpToolRequires]` was informational, and the tool called `requirePrivilegeResult()` again inside `__invoke()`.
Nothing tied the two together, so they could drift.
The integration allowlist, the role reference modal, `debug:mcp` and the planned read-only mode all read the attribute, which means a wrong attribute misleads operators while the tool still behaves differently.

Three core tools need a privilege only under a condition:

- `shopware-entity-upsert` needs `create` for a record that does not exist yet and `update` for one that does, decided per record.
- `shopware-order-state` needs a write privilege only for the transitions in the request, and none for a dry run.
- `shopware-media-upload` needs `product:update` and `product_media:create` only when a `productId` is given.

A plain list of privileges cannot express this, so these tools kept manual checks and the attribute listed more than a call needed.

App tools declare `<required-privileges>` in `mcp.xml`.
The app tool executor never checked them.

## Decision

The attribute is the truth and the tool executor enforces it.

`McpToolPrivilegeReferenceHandler` wraps the reference handler of the Admin API MCP server.
Every tool call, for core, plugin, bundle and app tools alike, passes through it before `__invoke()` or the app endpoint runs.
`McpToolPrivilegeEnforcer` works out which privileges the call needs and checks the context for them.
A call that lacks one never reaches the tool and fails with the code `missing_privilege` and the list in `details.privileges`.
The Store API server has no ACL privileges and is not wrapped.

A tool does not check a privilege it declares.
The DAL keeps checking the ACL of every repository operation on top.

### Declaring a condition

`#[McpToolRequires]` stays repeatable, and a call needs every instance that applies to it.
An instance gets these optional conditions:

- `whenArgument` needs the privilege only when the call sets that argument, `whenArgumentEquals` narrows it to one string value.
  An argument that is missing, `null`, `false`, an empty string or an empty array is not set, so a boolean flag needs the privilege only while it is `true`.
- `exceptDryRun` drops the privilege while the `dryRun` argument is `true`.
- `recordsArgument` with `entityParam` and the operations `create` and `update` reads the records from a JSON argument and needs `create` for a record that does not exist yet and `update` for one that does.
  A record without an `id`, with an `id` that is no UUID, or with an `id` that matches no row needs `create`, as the DAL writes it as a new record.
  A record whose `id` exists needs `update`.
  The enforcer resolves the full primary key of every record the way the DAL writes it, with `McpRecordExistence`, which the upsert tool and the payload validator share.
  For a versioned entity the key holds the `versionId` of the record if that is a valid id, else the version of the context.
  An entity without an `id` primary key, such as a translation, is identified by its primary key fields instead, for example `productId` and `languageId`.
  Its reference version field, such as `productVersionId`, is the one of the record if that is a valid id, else the live version, as the DAL writes a record without it to the live version.
  A record that does not set every key field to a valid id needs `create`.
  The keys are looked up through the DAL, with one search per entity and version.
  The search runs in the version of the keys and filters on every version field of the key, as in a draft version a DAL search also finds the records that exist only live.
  It only runs that search when the caller holds exactly one of `<entity>:create` and `<entity>:update`, as only then the answer decides the call.
  A caller that holds both needs no search.
  A caller that holds neither gets both privileges named for any record with an `id`, so the error does not tell it which ids exist in a table it may not even read.
  Clients may generate the id of a new record, which a batch with cross-references needs, so the id alone does not tell the operations apart.
  A record whose key an earlier record of the same call carries needs `update`, as the DAL writes the repeat as an update of the record it queued before.
- `operationsArgument` with `entityParam` and the operations `create`, `update` and `delete` reads the operations of a batch from a JSON argument, in the format of the Admin API sync endpoint, and needs `delete` on the entity of a delete operation and `create` or `update` on the entity of an upsert operation, per record like `recordsArgument`, including the existence lookup. `entityParam` names the key that holds the entity of an operation. It is used by `shopware-entity-sync`.
- `recordsArgument` with `entityKey` and any operations reads the records from a JSON argument as well, but every record names its own entity under that key, and the call needs each operation for every distinct entity named.
  `shopware-state-transition` uses it to need `<entity>:read`, and `<entity>:update` outside a dry run, for the entities of its transitions.
  A record that names no entity, or records that are no valid JSON, name nothing to check, so the tool has to reject such a call before it reads or writes anything.
- `modeArgument` with `entityParam` names the argument that tells the one operation the call performs, as the `mode` of `shopware-entity-upsert` does.
  A value that is one of the operations of the instance needs only that operation, as the tool then performs only that operation and fails for a record that does not fit it.
  `mode=create` with an existing `id` therefore needs only `create`, and `mode=update` only `update`.
  The enforcer looks no ids up for such a call.
  `upsert`, or leaving out an argument without a default, leaves the decision to `recordsArgument`, or to every operation without it.
  A call that leaves out an argument with a default gets the default, see below.
  Any other value needs every operation of the instance, like any value the enforcer cannot interpret.

The privileges an entity rule names follow the ACL checks of the DAL, see `AclWriteValidator`.
A write to a mapping entity, such as `product_category`, needs only `create`, as the DAL writes a mapping row as an insert whether it exists or not.
Its records are therefore never looked up.
A write to a translation needs `update` of its parent entity, which exists already, and deleting one needs `delete` of the parent.

A condition that names an argument the tool method does not have, for example a misspelled `whenArgument`, fails the container build in `McpToolAnalysisCompilerPass`.
So does an `entityParam` that names no parameter of the tool method, except with `operationsArgument`, where it names a key inside each operation.
It would otherwise never apply and switch the check off without a warning.

The MCP SDK calls `__invoke()` with the PHP default of every parameter the call leaves out or sets to `null`.
The enforcer decides on the same values, as a tool with `bool $dryRun = false` would otherwise write while the enforcer assumed a dry run.
`McpToolAnalysisCompilerPass` keeps the defaults of the parameters the rules read in the `tool_argument_defaults` container parameter.
An enum default is kept as the value a client would send, and a default that the container cannot dump, such as an object, as a value every condition reads as set.
An argument without a default counts as not set, so a `dryRun` without a default is no dry run and needs the privilege.
A `whenArgument` with a default that counts as set, for example `string $mode = 'live'`, needs the privilege on every call that leaves it out.
A value it cannot interpret, such as records that are no valid JSON, needs every privilege of the instance, so the stricter reading never lets a call through that the tool would run.

Operators still see every privilege a tool can need, conditional ones included, in `debug:mcp`, the capabilities API and the allowlist.
The enforced rules, with their conditions, are a separate container parameter.

### App tools

The enforcer treats every tool name the container compiled (the `shopware.mcp.tool_names` parameter, built by `McpToolAnalysisCompilerPass`) as a class-based tool whose rules may be empty, and every other name as an app tool.
It reads `<required-privileges>` for an app tool from the app storage for the tool name `<app>-<tool>`.
How a tool is handled, for example as a closure, plays no role.
They are unconditional, as the manifest has no way to express a condition.

`McpToolAnalysisCompilerPass` names every tool the way the MCP SDK does: the `name` of `#[McpTool]`, else the class of an invokable tool and the method of a tool on a method.
A class declares its `#[McpToolRequires]` for every tool it provides, so a tool without a name or on a method is enforced like any other and never taken for an app tool.

## Consequences

- The attribute and the behaviour cannot drift for a declared privilege.
  `McpToolDeclaredPrivilegesTest` fails when a tool needs a privilege it does not declare or the executor does not enforce one it does.
- A tool that needs a privilege in a way the attribute cannot declare may still call `requirePrivilegeResult()`.
  The PHPStan rule only forbids it together with `#[McpToolRequiresNoPrivilege]`.
- Privilege checks run before the tool validates its arguments.
  An entity the definition registry does not know names no privilege, so the call reaches the tool, which rejects it as not found and suggests the entity the caller most likely meant.
  A `<entity>:read` privilege that nobody holds would otherwise hide that suggestion from every caller but an admin.
  Every tool with an entity rule must therefore check the entity against the registry before it reads or writes anything.
- App tools are now actually checked.
  An app tool whose integration role lacks a privilege of its `<required-privileges>` fails with `missing_privilege`, where it ran before.
- The attribute gained constructor arguments.
  It is `@experimental`, so this is not a BC break.
- A condition that is not yet declarable, such as one that depends on a nested value of an argument, needs a new attribute argument and a rule in the enforcer.

## Alternatives considered

- Keep the attribute informational and generate the manual checks from it.
  This still leaves two places that decide, one of them at runtime.
- Check inside `McpToolResponse` around `__invoke()`.
  An app tool is a closure registered by the loader and has no `McpToolResponse` to extend.
- Describe the condition as an expression string.
  An expression is harder to analyze statically for the allowlist than three named arguments, and it adds a parser for three cases.

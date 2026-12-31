<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Attribute;

use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Declares the ACL privileges a tool requires. The tool executor enforces the declaration before it calls
 * `__invoke()`, so a tool does not check these privileges itself. A call that lacks one fails with the code
 * `missing_privilege` and the list of missing privileges. The DAL still checks the ACL of every repository
 * operation on top. The same declaration is shown to operators in `debug:mcp`, the capabilities API and the
 * integration allowlist, which list every privilege a tool can need.
 * Apply repeatedly to list multiple requirements; a call needs all of the privileges that apply to it.
 *
 * Two mutually exclusive forms say which privilege it is, use only one per attribute instance:
 *
 * Static (known at compile time):
 *   #[McpToolRequires('system_config:read')]
 *
 * Dynamic (privilege depends on a runtime parameter):
 *   #[McpToolRequires(entityParam: 'entity', operations: ['read'])]
 *   — renders as "<entity>:read" in the UI and CLI
 *
 * A privilege that is not needed by every call is conditional. Add these conditions to the instance, see
 * adr/2026-12-03-mcp-conditional-privileges.md:
 *
 * - `whenArgument` (with `whenArgumentEquals`): needed only when the call sets that argument, or sets it to that value.
 *   #[McpToolRequires('product:update', whenArgument: 'productId')]
 *   #[McpToolRequires('theme:update', whenArgument: 'action', whenArgumentEquals: 'update')]
 * - `exceptDryRun`: not needed while the call is a dry run, that is, while the `dryRun` argument is `true`.
 *   #[McpToolRequires('order:update', whenArgument: 'orderAction', exceptDryRun: true)]
 * - `recordsArgument` (with `entityParam` and the operations `create` and `update`): the argument holds one record
 *   or a list of records as JSON, `create` is needed when a record has no `id` or an `id` that does not exist yet (a client-generated id),
 *   `update` when its `id` exists. An entity without an `id` primary key, such as a translation, is matched by its
 *   primary key fields instead. The executor looks the records up, and only for a caller that holds exactly one of
 *   the two privileges.
 *   #[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]
 * - `operationsArgument` (with `entityParam` and the operations `create`, `update` and `delete`): the argument holds
 *   the operations of a batch as JSON, each one `{"entity": ..., "action": "upsert" or "delete", "payload": [...]}` like
 *   the Admin API sync endpoint reads them, as a list or as an object keyed by operation name. `entityParam` then names
 *   the key that holds the entity of an operation. A delete needs `delete` on its entity, an upsert needs `create`
 *   and `update` per record like `recordsArgument`, so the batch needs the privileges of all of its operations.
 *   The executor looks the ids up with one query per entity of the batch.
 *   #[McpToolRequires(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operations')]
 * - `entityKey` (with `recordsArgument` and `operations`): each record of the argument names its own entity under
 *   this key, and the call needs `<entity>:<operation>` for every distinct entity it names.
 *   #[McpToolRequires(operations: ['update'], recordsArgument: 'transitions', entityKey: 'entity', exceptDryRun: true)]
 * - `modeArgument` (with `entityParam`, usually together with `recordsArgument`): the argument names the one operation the
 *   call performs. A value that is one of the `operations` needs only that operation, and no ids are looked up.
 *   `upsert` keeps the other conditions of the instance, and so does leaving out an argument without a default, while
 *   a call that leaves it out gets its default otherwise. Any other value needs every operation.
 *   #[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: 'mode')]
 *
 * The attribute goes on the class. A class that puts #[McpTool] on several methods declares the privileges of each of
 * those tools with it. The argument that `entityParam`, `whenArgument`, `recordsArgument`, `operationsArgument` or
 * `modeArgument` names, and `dryRun` for `exceptDryRun`, must be a parameter of the tool method, or the container build
 * fails, as a misspelled argument would never be set. Only with `operationsArgument`, `entityParam` names a key inside
 * each operation and is not checked.
 *
 * A subclass of a tool class that declares neither this attribute nor #[McpToolRequiresNoPrivilege] gets the
 * attributes of its nearest ancestor that declares one of the two. Its own #[McpToolRequires] replace the inherited ones.
 *
 * Always pass the arguments by name, as in the examples. The position of a parameter is not stable, as further
 * conditions may be added, so a positional call can break.
 *
 * The executor reads an argument the call leaves out, or sets to null, with the PHP default of the `__invoke()`
 * parameter, as the tool receives it. Without a default the argument counts as not set, so a `dryRun` without a
 * default is no dry run. A value the executor cannot interpret, such as records that are no valid JSON, requires
 * every privilege of the instance.
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final class McpToolRequires
{
    /**
     * @param list<string> $operations
     * @param string|null $whenArgument the privilege is needed only when the call sets this argument, that is, it is neither missing, null, false, an empty string nor an empty array
     * @param string|null $whenArgumentEquals together with $whenArgument, for a string argument: needed only when the argument is exactly this value
     * @param bool $exceptDryRun the privilege is not needed while the `dryRun` argument, or its default when the call leaves it out, is true; any other value needs it
     * @param string|null $recordsArgument the argument that holds the records to create or update, as a JSON string
     * @param string|null $operationsArgument the argument that holds the operations of a batch, as a JSON string
     * @param string|null $entityKey together with $recordsArgument and $operations: the key of a record that holds the name of its entity
     * @param string|null $modeArgument the argument that names the one operation of $operations the call performs, or `upsert` to decide by the other conditions
     */
    public function __construct(
        public readonly ?string $privilege = null,
        public readonly ?string $entityParam = null,
        public readonly array $operations = [],
        public readonly ?string $whenArgument = null,
        public readonly ?string $whenArgumentEquals = null,
        public readonly bool $exceptDryRun = false,
        public readonly ?string $recordsArgument = null,
        public readonly ?string $operationsArgument = null,
        public readonly ?string $entityKey = null,
        public readonly ?string $modeArgument = null,
    ) {
    }
}

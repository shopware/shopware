/**
 * @sw-package fundamentals@framework
 */

const operationToRole: Record<string, string> = {
    read: 'viewer',
    update: 'editor',
    create: 'creator',
    delete: 'deleter',
};

/**
 * Returns true when a colon-format privilege (e.g. "sales_channel:read") is covered by the
 * given privilege list, which may contain either colon-format or dot-format entries
 * (e.g. "sales_channel.viewer" from the General tab of the role editor).
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function colonToDot(chip: string): string | null {
    if (typeof chip !== 'string' || isEntityPrivilegeChip(chip)) return null;
    const [entity, operation] = chip.split(':');
    const role = operationToRole[operation];
    return entity && role ? `${entity}.${role}` : null;
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function isPrivilegeGranted(chip: string, grantedPrivileges: string[]): boolean {
    if (typeof chip !== 'string') return false;
    if (grantedPrivileges.includes(chip)) return true;
    const [entity, operation] = chip.split(':');
    return !!operationToRole[operation] && grantedPrivileges.includes(`${entity}.${operationToRole[operation]}`);
}

/**
 * Entities whose privileges the role editor stores on roles that do not manage them:
 * "log_entry" is in the default privileges of every new role, "user_config" in most viewer roles (list settings).
 * Granting an operation on them says nothing about the entities a merchant manages.
 */
const helperPrivilegeEntities = new Set(['log_entry', 'user_config']);

/**
 * Returns true when the privilege list grants the operation (e.g. "update") on at least one entity ("product:update").
 *
 * Dot-format roles such as "product.editor" are not read: the role editor stores the privileges they stand for
 * next to them, and a name like "integration_mcp.editor" says nothing about an entity (it only grants an API action).
 * Helper privileges such as "log_entry:create" and non-entity privileges such as "system:core:update" are not read either.
 *
 * @private
 */
export function isOperationGrantedForAnyEntity(operation: string, grantedPrivileges: string[]): boolean {
    if (typeof operation !== 'string' || operation === '') return false;

    return grantedPrivileges.some((granted) => {
        if (typeof granted !== 'string') return false;

        const parts = granted.split(':');

        return parts.length === 2 && parts[1] === operation && !helperPrivilegeEntities.has(parts[0]);
    });
}

/**
 * Chips such as "<entity>:update" stand for an operation on the entity the tool is called with.
 *
 * @private
 */
export function entityPrivilegeChip(entityParam: string, operation: string): string {
    return `<${entityParam}>:${operation}`;
}

/**
 * @private
 */
export function isEntityPrivilegeChip(chip: unknown): boolean {
    return typeof chip === 'string' && chip.startsWith('<');
}

/**
 * Returns the operation of a chip, e.g. "update" for "<entity>:update".
 *
 * @private
 */
export function chipOperation(chip: string): string {
    return chip.slice(chip.lastIndexOf(':') + 1);
}

/**
 * One `#[McpToolRequires(entityParam: ..., operations: [...])]` declaration of a tool.
 * A call needs every declaration; `dependsOnArguments` means the operations a call needs depend on its arguments (Upsert creates or updates),
 * so the role needs at least one of them for some calls to work.
 */
interface EntityRequirement {
    entityParam: string;
    operations: string[];
    dependsOnArguments: boolean;
}

interface RequiredPrivileges {
    static?: string[];
    entityParam?: string | null;
    operations?: string[];
    entityRequirements?: EntityRequirement[];
}

/**
 * Converts a tool's requiredPrivileges structure into a flat list of display chip strings.
 * Static privileges are included as-is; entity/operation pairs become "<entity>:op" format.
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function computePrivilegeChips(requiredPrivileges: RequiredPrivileges | null | undefined): string[] {
    if (!requiredPrivileges) {
        return [];
    }

    const chips = (requiredPrivileges.static ?? []).filter((priv): priv is string => typeof priv === 'string');

    if (requiredPrivileges.entityParam) {
        (requiredPrivileges.operations ?? []).forEach((op) => {
            chips.push(entityPrivilegeChip(requiredPrivileges.entityParam as string, op));
        });
    }

    return chips;
}

/**
 * Returns the entity declarations of a tool, one entry per declaration.
 *
 * Without `entityRequirements` (an app tool or an older server) the flat operations become one entry
 * that needs any of them, which is how they were read before the server sent the declarations.
 *
 * @private
 */
function entityRequirements(requiredPrivileges: RequiredPrivileges | null | undefined): EntityRequirement[] {
    if (Array.isArray(requiredPrivileges?.entityRequirements)) {
        return requiredPrivileges.entityRequirements.filter(
            (requirement) => !!requirement?.entityParam && (requirement.operations ?? []).length > 0,
        );
    }

    const entityParam = requiredPrivileges?.entityParam;
    const operations = requiredPrivileges?.operations ?? [];
    if (!entityParam || operations.length === 0) {
        return [];
    }

    return [{ entityParam, operations, dependsOnArguments: true }];
}

function isEntityRequirementMet(requirement: EntityRequirement, grantedPrivileges: string[]): boolean {
    const isGranted = (operation: string) => isOperationGrantedForAnyEntity(operation, grantedPrivileges);

    return requirement.dependsOnArguments ? requirement.operations.some(isGranted) : requirement.operations.every(isGranted);
}

function requirementChips(requirement: EntityRequirement): string[] {
    return requirement.operations.map((operation) => entityPrivilegeChip(requirement.entityParam, operation));
}

/**
 * Returns the entity chips of every declaration the privilege list does not meet on any entity:
 * only then the tool cannot succeed whatever entity it is called with.
 *
 * A call needs every declaration ("all of"): State Transition declares read and update separately and needs both.
 * The operations a call needs from one declaration with `dependsOnArguments` follow its arguments: Entity Upsert declares create and update, but needs
 * create only for new records and update only for records with an id, so a role with only "product:update" can use it.
 * The chip of each operation keeps its own colour, see privilegeChipClass of the MCP allowlist.
 *
 * @private
 */
export function missingEntityPrivilegeChips(
    requiredPrivileges: RequiredPrivileges | null | undefined,
    grantedPrivileges: string[],
): string[] {
    const chips = entityRequirements(requiredPrivileges)
        .filter((requirement) => !isEntityRequirementMet(requirement, grantedPrivileges))
        .flatMap(requirementChips);

    return [...new Set(chips)];
}

/**
 * Groups the entity chips of a tool for display: one group with every chip a call needs ("all of"),
 * plus one group per declaration whose needed operations depend on the arguments of the call.
 *
 * @private
 */
export function entityRequirementGroups(
    requiredPrivileges: RequiredPrivileges | null | undefined,
): { dependsOnArguments: boolean; chips: string[] }[] {
    const requirements = entityRequirements(requiredPrivileges);
    const isAlternative = (requirement: EntityRequirement) =>
        requirement.dependsOnArguments && requirement.operations.length > 1;

    const allOf = [...new Set(requirements.filter((requirement) => !isAlternative(requirement)).flatMap(requirementChips))];
    const dependingOnArguments = requirements
        .filter(isAlternative)
        .map((requirement) => ({ dependsOnArguments: true, chips: requirementChips(requirement) }));

    return [...(allOf.length > 0 ? [{ dependsOnArguments: false, chips: allOf }] : []), ...dependingOnArguments];
}

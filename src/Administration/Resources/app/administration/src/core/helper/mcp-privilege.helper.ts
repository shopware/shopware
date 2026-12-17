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

interface RequiredPrivileges {
    static?: string[];
    entityParam?: string | null;
    operations?: string[];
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
 * Returns an entity chip for every operation of the tool when the privilege list grants none of them on any entity:
 * only then the tool cannot succeed whatever entity it is called with.
 *
 * Several operations are read as "any of": Entity Upsert declares create and update, but needs create only for
 * new records and update only for records with an id, so a role with only "product:update" can still use it.
 * The chip of each operation keeps its own colour, see privilegeChipClass of the MCP allowlist.
 *
 * @private
 */
export function missingEntityPrivilegeChips(
    requiredPrivileges: RequiredPrivileges | null | undefined,
    grantedPrivileges: string[],
): string[] {
    const entityParam = requiredPrivileges?.entityParam;
    const operations = requiredPrivileges?.operations ?? [];
    if (!entityParam || operations.some((operation) => isOperationGrantedForAnyEntity(operation, grantedPrivileges))) {
        return [];
    }

    return operations.map((operation) => entityPrivilegeChip(entityParam, operation));
}

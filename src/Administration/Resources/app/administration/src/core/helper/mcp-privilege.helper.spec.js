/**
 * @sw-package fundamentals@framework
 */
import {
    chipOperation,
    colonToDot,
    entityPrivilegeChip,
    isEntityPrivilegeChip,
    isPrivilegeGranted,
    isOperationGrantedForAnyEntity,
    computePrivilegeChips,
    entityRequirementGroups,
    missingEntityPrivilegeChips,
} from 'src/core/helper/mcp-privilege.helper';

describe('colonToDot', () => {
    it('converts read → viewer', () => {
        expect(colonToDot('product:read')).toBe('product.viewer');
    });

    it('converts update → editor', () => {
        expect(colonToDot('order:update')).toBe('order.editor');
    });

    it('converts create → creator', () => {
        expect(colonToDot('sales_channel:create')).toBe('sales_channel.creator');
    });

    it('converts delete → deleter', () => {
        expect(colonToDot('customer:delete')).toBe('customer.deleter');
    });

    it('returns null for unknown operation', () => {
        expect(colonToDot('product:unknown')).toBeNull();
    });

    it('returns null for dynamic chip placeholder', () => {
        expect(colonToDot('<entity>:read')).toBeNull();
    });

    /**
     * A nullish privilege crashed the MCP allowlist with a TypeError.
     * @regression
     * @see https://github.com/shopware/shopware/pull/17920
     */
    it('returns null for nullish input instead of throwing', () => {
        expect(colonToDot(undefined)).toBeNull();
        expect(colonToDot(null)).toBeNull();
    });
});

describe('isPrivilegeGranted', () => {
    it('returns true when privilege is in colon format in the list', () => {
        expect(isPrivilegeGranted('sales_channel:read', ['sales_channel:read'])).toBe(true);
    });

    it('returns true when privilege is covered by dot-format role from General tab', () => {
        expect(isPrivilegeGranted('sales_channel:read', ['sales_channel.viewer'])).toBe(true);
        expect(isPrivilegeGranted('order:update', ['order.editor'])).toBe(true);
        expect(isPrivilegeGranted('product:create', ['product.creator'])).toBe(true);
        expect(isPrivilegeGranted('customer:delete', ['customer.deleter'])).toBe(true);
    });

    it('returns false when privilege is not in the list in any format', () => {
        expect(isPrivilegeGranted('order:create', ['sales_channel.viewer'])).toBe(false);
        expect(isPrivilegeGranted('order:create', [])).toBe(false);
    });

    it('returns false for dynamic chip placeholders that have no matching entry', () => {
        expect(isPrivilegeGranted('<entity>:read', [])).toBe(false);
    });

    /**
     * A nullish privilege chip threw inside the uncovered-tools computed and crashed the allowlist.
     * @regression
     * @see https://github.com/shopware/shopware/pull/17920
     */
    it('returns false for nullish chips instead of throwing', () => {
        expect(isPrivilegeGranted(undefined, ['product.viewer'])).toBe(false);
        expect(isPrivilegeGranted(null, ['product.viewer'])).toBe(false);
    });
});

describe('isOperationGrantedForAnyEntity', () => {
    it('returns true when any entity grants the operation in colon format', () => {
        expect(isOperationGrantedForAnyEntity('update', ['product:read', 'order:update'])).toBe(true);
    });

    it('returns false when no entity grants the operation', () => {
        expect(isOperationGrantedForAnyEntity('update', ['product:read', 'product.viewer', 'order:create'])).toBe(false);
        expect(isOperationGrantedForAnyEntity('update', [])).toBe(false);
    });

    it('returns false for an empty or nullish operation and ignores nullish privileges', () => {
        expect(isOperationGrantedForAnyEntity('', ['product:update'])).toBe(false);
        expect(isOperationGrantedForAnyEntity(undefined, ['product:update'])).toBe(false);
        expect(isOperationGrantedForAnyEntity('update', [null, undefined])).toBe(false);
    });

    /**
     * `integration_mcp.editor` ends in `.editor` like an entity role, but only grants an API action.
     * It suppressed the `<entity>:update` warning of the MCP allowlist.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24091
     */
    it('does not read a dot-format role as an entity privilege', () => {
        expect(isOperationGrantedForAnyEntity('update', ['integration_mcp.editor'])).toBe(false);
        expect(isOperationGrantedForAnyEntity('update', ['integration_mcp.editor', 'integration:update'])).toBe(true);
    });

    /**
     * Every role from the role editor has `log_entry:create`, most viewer roles `user_config:create` and `user_config:update`.
     * They suppressed the `<entity>:create` and `<entity>:update` warnings for a viewer role.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24091
     */
    it('does not read helper or non-entity privileges as an entity privilege', () => {
        expect(
            isOperationGrantedForAnyEntity('create', [
                'product:read',
                'log_entry:create',
                'user_config:create',
            ]),
        ).toBe(false);
        expect(
            isOperationGrantedForAnyEntity('update', [
                'product:read',
                'user_config:update',
                'system:core:update',
            ]),
        ).toBe(false);
        expect(isOperationGrantedForAnyEntity('update', ['user_config:update', 'product:update'])).toBe(true);
    });
});

describe('computePrivilegeChips', () => {
    it('returns an empty list for nullish required privileges', () => {
        expect(computePrivilegeChips(null)).toStrictEqual([]);
        expect(computePrivilegeChips(undefined)).toStrictEqual([]);
    });

    /**
     * Nullish static privilege entries crashed the MCP allowlist.
     * @regression
     * @see https://github.com/shopware/shopware/pull/17920
     */
    it('drops nullish static privilege entries', () => {
        expect(
            computePrivilegeChips({
                static: [
                    'product:read',
                    undefined,
                    null,
                    'order:update',
                ],
            }),
        ).toStrictEqual(['product:read', 'order:update']);
    });

    it('expands entity/operation pairs into dynamic chips', () => {
        expect(
            computePrivilegeChips({
                static: ['product:read'],
                entityParam: 'entity',
                operations: ['read', 'update'],
            }),
        ).toStrictEqual(['product:read', '<entity>:read', '<entity>:update']);
    });
});

describe('entity privilege chips', () => {
    it('builds a chip for an operation on the entity parameter', () => {
        expect(entityPrivilegeChip('entity', 'update')).toBe('<entity>:update');
    });

    it('recognizes entity chips and nothing else', () => {
        expect(isEntityPrivilegeChip('<entity>:update')).toBe(true);
        expect(isEntityPrivilegeChip('product:update')).toBe(false);
        expect(isEntityPrivilegeChip(undefined)).toBe(false);
        expect(isEntityPrivilegeChip(null)).toBe(false);
    });

    it('returns the operation of a chip', () => {
        expect(chipOperation('<entity>:update')).toBe('update');
        expect(chipOperation(entityPrivilegeChip('entity', 'delete'))).toBe('delete');
    });

    it('computePrivilegeChips and missingEntityPrivilegeChips use the same chip format', () => {
        const requiredPrivileges = { static: [], entityParam: 'entity', operations: ['update'] };

        expect(missingEntityPrivilegeChips(requiredPrivileges, [])).toStrictEqual(computePrivilegeChips(requiredPrivileges));
    });
});

describe('missingEntityPrivilegeChips', () => {
    // Without entityRequirements (app tools, older servers) the flat operations are read as "any of".
    const requiredPrivileges = { static: ['system_config:read'], entityParam: 'entity', operations: ['create', 'update'] };

    it('returns a chip for every operation when no entity grants any of them', () => {
        expect(missingEntityPrivilegeChips(requiredPrivileges, ['product:read', 'log_entry:create'])).toStrictEqual([
            '<entity>:create',
            '<entity>:update',
        ]);
    });

    /**
     * Entity Upsert needs create only for new records and update only for records with an id.
     * A role with only `product:update` can update, but got a warning for the missing create privilege.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24091
     */
    it('returns nothing when some entity grants one of several operations', () => {
        expect(missingEntityPrivilegeChips(requiredPrivileges, ['product:read', 'product:update'])).toStrictEqual([]);
        expect(missingEntityPrivilegeChips(requiredPrivileges, ['product:read', 'product:create'])).toStrictEqual([]);
    });

    it('returns nothing when some entity grants every operation', () => {
        expect(missingEntityPrivilegeChips(requiredPrivileges, ['category:create', 'product:update'])).toStrictEqual([]);
    });

    it('ignores static privileges and tools without an entity parameter', () => {
        expect(missingEntityPrivilegeChips({ static: ['system_config:read'] }, [])).toStrictEqual([]);
        expect(missingEntityPrivilegeChips(null, [])).toStrictEqual([]);
        expect(missingEntityPrivilegeChips(undefined, [])).toStrictEqual([]);
    });

    describe('with entityRequirements', () => {
        const stateTransition = {
            static: [],
            entityParam: 'entity',
            operations: ['read', 'update'],
            entityRequirements: [
                { entityParam: 'entity', operations: ['read'], dependsOnArguments: false },
                { entityParam: 'entity', operations: ['update'], dependsOnArguments: false },
            ],
        };
        const upsert = {
            static: [],
            entityParam: 'entity',
            operations: ['create', 'update'],
            entityRequirements: [{ entityParam: 'entity', operations: ['create', 'update'], dependsOnArguments: true }],
        };

        /**
         * State Transition declares read and update separately and needs both.
         * A role with only `order:read` got no warning because the operations were read as "any of".
         * @regression
         * @see https://github.com/shopware/shopware/pull/24091
         */
        it('returns the chip of every declaration that no entity grants', () => {
            expect(missingEntityPrivilegeChips(stateTransition, ['order:read'])).toStrictEqual(['<entity>:update']);
            expect(missingEntityPrivilegeChips(stateTransition, [])).toStrictEqual(['<entity>:read', '<entity>:update']);
            expect(missingEntityPrivilegeChips(stateTransition, ['order:read', 'order:update'])).toStrictEqual([]);
        });

        it('returns nothing when some entity grants one operation of a one-of declaration', () => {
            expect(missingEntityPrivilegeChips(upsert, ['product:update'])).toStrictEqual([]);
            expect(missingEntityPrivilegeChips(upsert, ['product:read'])).toStrictEqual([
                '<entity>:create',
                '<entity>:update',
            ]);
        });

        it('needs every operation of a declaration that is not one-of', () => {
            const requirements = {
                entityParam: 'entity',
                operations: ['read', 'update'],
                entityRequirements: [{ entityParam: 'entity', operations: ['read', 'update'], dependsOnArguments: false }],
            };

            expect(missingEntityPrivilegeChips(requirements, ['product:read'])).toStrictEqual([
                '<entity>:read',
                '<entity>:update',
            ]);
        });

        it('returns nothing for an empty list, even with flat operations', () => {
            expect(missingEntityPrivilegeChips({ ...upsert, entityRequirements: [] }, [])).toStrictEqual([]);
        });
    });
});

describe('entityRequirementGroups', () => {
    it('puts every needed chip in one all-of group and each one-of declaration in its own group', () => {
        expect(
            entityRequirementGroups({
                entityParam: 'entity',
                operations: ['read', 'create', 'update'],
                entityRequirements: [
                    { entityParam: 'entity', operations: ['read'], dependsOnArguments: false },
                    { entityParam: 'entity', operations: ['create', 'update'], dependsOnArguments: true },
                ],
            }),
        ).toStrictEqual([
            { dependsOnArguments: false, chips: ['<entity>:read'] },
            { dependsOnArguments: true, chips: ['<entity>:create', '<entity>:update'] },
        ]);
    });

    it('falls back to one one-of group without entityRequirements', () => {
        expect(entityRequirementGroups({ entityParam: 'entity', operations: ['create', 'update'] })).toStrictEqual([
            { dependsOnArguments: true, chips: ['<entity>:create', '<entity>:update'] },
        ]);
        expect(entityRequirementGroups({ entityParam: 'entity', operations: ['read'] })).toStrictEqual([
            { dependsOnArguments: false, chips: ['<entity>:read'] },
        ]);
    });

    it('returns no group for tools without entity privileges', () => {
        expect(entityRequirementGroups({ static: ['system_config:read'] })).toStrictEqual([]);
        expect(entityRequirementGroups(null)).toStrictEqual([]);
    });
});

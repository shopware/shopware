/**
 * @sw-package fundamentals@framework
 */
import {
    createWrapper,
    entityDelete,
    entityUpsert,
    expandTools,
    privilegeChip,
    stateTransition,
    tooltipLines,
} from './test-utils';

/**
 * The allowlist shows per-entity privilege hints and warns about missing privileges.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23879#issuecomment-7586293853
 */
describe('sw-integration-mcp-allowlist privilege hints', () => {
    beforeEach(() => {
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @behavior */
    it('warns about a per-entity tool when the role grants none of its operations on any entity', async () => {
        const wrapper = await createWrapper({
            // the unselected second tool keeps the selection partial, so the tool list is shown
            tools: [entityUpsert, entityDelete],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: [
                    'product:read',
                    'log_entry:create',
                    'user_config:update',
                ],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__coverage-banner').text()).toContain(
            'sw-integration.mcp.coverageWarning {"count":1}',
        );
        expect(wrapper.find('.sw-integration-mcp-allowlist__missing-privileges-list').text()).toBe(
            'sw-integration.mcp.missingPrivilegesList {"privileges":"<entity>:create, <entity>:update"}',
        );
        expect(privilegeChip(wrapper, '<entity>:create').attributes('data-variant')).toBe('critical');
        expect(privilegeChip(wrapper, '<entity>:update').attributes('data-variant')).toBe('critical');
    });

    /**
     * `v-tooltip` sets its message with `innerHTML`, which read `<entity>` as a tag and showed `Missing privileges: :delete`.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24091
     */
    it('shows the per-entity privileges of the missing privileges tooltip as text', async () => {
        const wrapper = await createWrapper({
            // the warning icon is part of the header of a tool with a description;
            // the unselected second tool keeps the selection partial, so the tool list is shown
            tools: [{ ...entityUpsert, description: 'Creates or updates entities.' }, entityDelete],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: ['product:read'],
            },
        });
        await expandTools(wrapper);

        const icon = wrapper.find('.sw-integration-mcp-allowlist__missing-privileges-icon');
        const tooltip = document.createElement('div');
        tooltip.innerHTML = icon.attributes('data-tooltip') ?? '';

        expect(tooltip.textContent).toBe(
            'sw-integration.mcp.missingPrivilegesTooltip {"privileges":"<entity>:create, <entity>:update"}',
        );
    });

    /**
     * Entity Upsert needs create only for new records and update only for records with an id.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24091
     */
    it('does not warn about a per-entity tool when the role grants one of its operations', async () => {
        const wrapper = await createWrapper({
            // the unselected second tool keeps the selection partial, so the tool list is shown
            tools: [entityUpsert, entityDelete],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: [
                    'product:read',
                    'product:update',
                ],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__coverage-banner').exists()).toBe(false);
        // Each chip keeps its own colour: new records still need a create privilege.
        expect(privilegeChip(wrapper, '<entity>:create').attributes('data-variant')).toBe('critical');
        expect(privilegeChip(wrapper, '<entity>:update').attributes('data-variant')).toBe('neutral');
    });

    /** @behavior */
    it('says that the privilege depends on the entity when some entity grants the operation', async () => {
        const wrapper = await createWrapper({
            // the unselected second tool keeps the selection partial, so the tool list is shown
            tools: [entityUpsert, entityDelete],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: [
                    'category:create',
                    'product:update',
                ],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__coverage-banner').exists()).toBe(false);

        const chip = privilegeChip(wrapper, '<entity>:update');
        expect(chip.attributes('data-variant')).toBe('neutral');
        expect(tooltipLines(chip)).toStrictEqual([
            'sw-integration.mcp.needsOperationsOfCall {"privileges":"<entity>:create, <entity>:update"}',
            'sw-integration.mcp.entityPrivilegeHint',
        ]);
        expect(chip.attributes('data-tooltip-disabled')).toBe('false');
    });

    /**
     * State Transition declares read and update separately and needs both.
     * A role with only `order:read` got no warning because the operations were read as "any of".
     * @regression
     * @see https://github.com/shopware/shopware/pull/24091
     */
    it('warns about a tool that needs all of its per-entity privileges when the role grants only one', async () => {
        const wrapper = await createWrapper({
            // the unselected second tool keeps the selection partial, so the tool list is shown
            tools: [stateTransition, entityDelete],
            props: {
                allowlist: { tools: ['shopware-state-transition'], resources: [], prompts: [] },
                grantedPrivileges: ['order:read'],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__missing-privileges-list').text()).toBe(
            'sw-integration.mcp.missingPrivilegesList {"privileges":"<entity>:update"}',
        );

        await wrapper.find('.sw-integration-mcp-allowlist__item-header').trigger('click');

        expect(privilegeChip(wrapper, '<entity>:read').attributes('data-variant')).toBe('neutral');
        expect(privilegeChip(wrapper, '<entity>:update').attributes('data-variant')).toBe('critical');
        expect(tooltipLines(privilegeChip(wrapper, '<entity>:update'))).toStrictEqual([
            'sw-integration.mcp.needsAllOf {"privileges":"<entity>:read, <entity>:update"}',
            'sw-integration.mcp.entityPrivilegeHint',
        ]);
    });

    /** @behavior */
    it('warns about a multi-operation declaration without argument dependency when only one operation is granted', async () => {
        const wrapper = await createWrapper({
            tools: [
                {
                    ...entityUpsert,
                    requiredPrivileges: {
                        ...entityUpsert.requiredPrivileges,
                        entityRequirements: [
                            { entityParam: 'entity', operations: ['create', 'update'], dependsOnArguments: false },
                        ],
                    },
                },
                entityDelete,
            ],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: ['product:update'],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__missing-privileges-list').text()).toBe(
            'sw-integration.mcp.missingPrivilegesList {"privileges":"<entity>:create, <entity>:update"}',
        );
    });

    /** @behavior */
    it('says that the operations a tool needs depend on its call when the declaration depends on arguments', async () => {
        const wrapper = await createWrapper({
            tools: [
                {
                    ...entityUpsert,
                    description: 'Creates or updates entities.',
                    requiredPrivileges: {
                        ...entityUpsert.requiredPrivileges,
                        entityRequirements: [
                            { entityParam: 'entity', operations: ['create', 'update'], dependsOnArguments: true },
                        ],
                    },
                },
                entityDelete,
            ],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: ['product:update'],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__coverage-banner').exists()).toBe(false);

        await wrapper.find('.sw-integration-mcp-allowlist__item-header').trigger('click');

        expect(tooltipLines(privilegeChip(wrapper, '<entity>:create'))).toStrictEqual([
            'sw-integration.mcp.needsOperationsOfCall {"privileges":"<entity>:create, <entity>:update"}',
            'sw-integration.mcp.entityPrivilegeHint',
        ]);
    });

    /** @behavior */
    it('keeps checking static privileges next to the per-entity ones', async () => {
        const wrapper = await createWrapper({
            tools: [
                {
                    ...entityUpsert,
                    requiredPrivileges: { static: ['system_config:read'], entityParam: 'entity', operations: ['update'] },
                },
                entityDelete,
            ],
            props: {
                allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] },
                grantedPrivileges: ['product:update'],
            },
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__missing-privileges-list').text()).toBe(
            'sw-integration.mcp.missingPrivilegesList {"privileges":"system_config:read"}',
        );
        expect(privilegeChip(wrapper, 'system_config:read').attributes('data-tooltip-disabled')).toBe('true');
        // A single per-entity privilege needs no "all of" or "one of".
        expect(tooltipLines(privilegeChip(wrapper, '<entity>:update'))).toStrictEqual([
            'sw-integration.mcp.entityPrivilegeHint',
        ]);
    });
});

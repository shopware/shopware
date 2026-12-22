/**
 * @sw-package fundamentals@framework
 */
import { mount, flushPromises } from '@vue/test-utils';
import 'src/module/sw-integration/component/sw-integration-mcp-allowlist';

const entityUpsert = {
    name: 'shopware-entity-upsert',
    title: 'Entity Upsert',
    group: 'entity',
    dependencies: [],
    requiredPrivileges: { static: [], entityParam: 'entity', operations: ['create', 'update'] },
};

const stateTransition = {
    name: 'shopware-state-transition',
    title: 'State Transition',
    description: 'Moves an order, delivery or transaction to its next state.',
    group: 'entity',
    dependencies: [],
    requiredPrivileges: {
        static: [],
        entityParam: 'entity',
        operations: ['read', 'update'],
        entityRequirements: [
            { entityParam: 'entity', operations: ['read'], dependsOnArguments: false },
            { entityParam: 'entity', operations: ['update'], dependsOnArguments: false },
        ],
    },
};

const entityDelete = {
    name: 'shopware-entity-delete',
    group: 'entity',
    dependencies: [],
    requiredPrivileges: null,
};

const mediaUpload = {
    name: 'shopware-media-upload',
    title: 'Media Upload',
    group: 'media',
    dependencies: [],
    requiredPrivileges: null,
};

const mcpToolService = {
    getCapabilities: jest.fn(),
};

type Capability = Record<string, unknown>;

async function createWrapper({
    tools = [],
    resources = [],
    prompts = [],
    props = {},
}: {
    tools?: Capability[];
    resources?: Capability[];
    prompts?: Capability[];
    props?: Record<string, unknown>;
} = {}) {
    mcpToolService.getCapabilities.mockResolvedValue({ tools, resources, prompts });

    const wrapper = mount(await wrapTestComponent('sw-integration-mcp-allowlist', { sync: true }), {
        global: {
            provide: {
                mcpToolService,
                acl: { can: () => true },
            },
            mocks: {
                $t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key),
            },
            directives: {
                tooltip: {
                    beforeMount(el: HTMLElement, binding: { value?: { message?: string; disabled?: boolean } }) {
                        el.dataset.tooltip = binding.value?.message ?? '';
                        el.dataset.tooltipDisabled = String(!!binding.value?.disabled);
                    },
                },
            },
            stubs: {
                'mt-banner': { template: '<div class="mt-banner-stub"><slot /></div>' },
                'mt-badge': {
                    props: ['variant'],
                    template: '<span class="mt-badge-stub" :data-variant="variant"><slot /></span>',
                },
                'mt-switch': true,
                'mt-icon': true,
                'mt-link': true,
                'mt-checkbox': true,
                'mt-empty-state': true,
            },
        },
        props: {
            allowlist: { tools: [], resources: [], prompts: [] },
            disabled: false,
            isAdmin: false,
            unrestrictedWhenUnset: false,
            grantedPrivileges: [],
            ...props,
        },
    });
    await flushPromises();

    return wrapper;
}

async function expandTools(wrapper: Awaited<ReturnType<typeof createWrapper>>) {
    await wrapper.find('.sw-integration-mcp-allowlist__type-header').trigger('click');
}

function toolLabels(wrapper: Awaited<ReturnType<typeof createWrapper>>) {
    return wrapper.findAll('mt-checkbox-stub[label]').map((checkbox) => checkbox.attributes('label'));
}

function privilegeChip(wrapper: Awaited<ReturnType<typeof createWrapper>>, text: string) {
    const chip = wrapper.findAll('.mt-badge-stub').find((badge) => badge.text() === text);
    if (!chip) {
        throw new Error(`No privilege chip "${text}" is rendered.`);
    }

    return chip;
}

/**
 * `v-tooltip` sets its message as HTML: returns the text of every line.
 */
function tooltipLines(element: ReturnType<typeof privilegeChip>) {
    const tooltip = document.createElement('div');
    tooltip.innerHTML = element.attributes('data-tooltip') ?? '';

    return Array.from(tooltip.childNodes)
        .map((node) => node.textContent)
        .filter((text) => !!text);
}

/**
 * The allowlist shows tool titles, group headers, a deprecation badge and per-entity privilege hints.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23879#issuecomment-7586293853
 */
describe('sw-integration-mcp-allowlist readability', () => {
    beforeEach(() => {
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @behavior */
    it('labels a tool with its title and shows the technical name next to it', async () => {
        const wrapper = await createWrapper({ tools: [entityUpsert, entityDelete] });
        await expandTools(wrapper);

        expect(toolLabels(wrapper)).toStrictEqual([
            'Entity Upsert',
            'shopware-entity-delete',
        ]);

        const secondaryTexts = wrapper.findAll('.sw-integration-mcp-allowlist__secondary-text');
        expect(secondaryTexts).toHaveLength(1);
        expect(secondaryTexts[0].text()).toBe('shopware-entity-upsert');
    });

    /** @behavior */
    it('renders a header for every group when a type has several groups, also for a single-tool group', async () => {
        const wrapper = await createWrapper({ tools: [entityUpsert, entityDelete, mediaUpload] });
        await expandTools(wrapper);

        const headers = wrapper.findAll('.sw-integration-mcp-allowlist__group-header');
        expect(headers.map((header) => header.find('.sw-integration-mcp-allowlist__group-label').text())).toStrictEqual([
            'Entity',
            'Media',
        ]);
        // Groups start collapsed, so the single-tool group no longer looks like part of the group above it.
        expect(toolLabels(wrapper)).toStrictEqual([]);

        await headers[1].trigger('click');

        expect(toolLabels(wrapper)).toStrictEqual(['Media Upload']);
    });

    /** @behavior */
    it('renders no group header when a type has a single group', async () => {
        const wrapper = await createWrapper({ tools: [entityUpsert, entityDelete] });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__group-header').exists()).toBe(false);
        expect(toolLabels(wrapper)).toHaveLength(2);
    });

    /** @behavior */
    it('shows a deprecated badge that names the replacement by its title', async () => {
        const wrapper = await createWrapper({
            tools: [
                {
                    name: 'shopware-order-state',
                    title: 'Order State',
                    group: 'state',
                    dependencies: [],
                    deprecated: true,
                    replacedBy: 'shopware-state-transition',
                },
                {
                    name: 'shopware-state-transition',
                    title: 'State Transition',
                    group: 'state',
                    dependencies: [],
                    deprecated: false,
                    replacedBy: null,
                },
                {
                    name: 'swag-legacy-export',
                    group: 'state',
                    dependencies: [],
                    deprecated: true,
                    replacedBy: null,
                },
            ],
        });
        await expandTools(wrapper);

        const badges = wrapper.findAll('.sw-integration-mcp-allowlist__deprecated-badge');
        expect(badges).toHaveLength(2);
        expect(badges[0].text()).toBe('sw-integration.mcp.deprecatedLabel');
        expect(badges[0].attributes('data-tooltip')).toBe(
            'sw-integration.mcp.deprecatedReplacedByTooltip {"tool":"State Transition"}',
        );
        expect(badges[1].attributes('data-tooltip')).toBe('sw-integration.mcp.deprecatedTooltip');

        // The replacement is visible text as well, since a tooltip on a badge needs a mouse.
        expect(wrapper.findAll('.sw-integration-mcp-allowlist__secondary-text').map((text) => text.text())).toStrictEqual([
            'shopware-order-state · sw-integration.mcp.replacedByText {"tool":"State Transition"}',
            'shopware-state-transition',
        ]);
    });

    /**
     * @behavior
     * `v-tooltip` sets its message as HTML, and the title of a replacement can be an app tool label.
     */
    it('escapes the title of the replacement in the deprecation tooltip', async () => {
        const wrapper = await createWrapper({
            tools: [
                {
                    name: 'swag-old-export',
                    title: 'Old Export',
                    group: 'state',
                    dependencies: [],
                    deprecated: true,
                    replacedBy: 'swag-new-export',
                },
                {
                    name: 'swag-new-export',
                    title: '<img src=x onerror=alert(1)>',
                    group: 'state',
                    dependencies: [],
                    deprecated: false,
                    replacedBy: null,
                },
            ],
        });
        await expandTools(wrapper);

        expect(wrapper.find('.sw-integration-mcp-allowlist__deprecated-badge').attributes('data-tooltip')).toBe(
            'sw-integration.mcp.deprecatedReplacedByTooltip {"tool":"&lt;img src=x onerror=alert(1)&gt;"}',
        );
    });

    /** @behavior */
    it('expands and collapses a group with a toggle button that holds only the group label', async () => {
        const wrapper = await createWrapper({ tools: [entityUpsert, entityDelete, mediaUpload] });
        await expandTools(wrapper);

        const mediaHeader = wrapper.findAll('.sw-integration-mcp-allowlist__group-header')[1];
        // The header holds the group checkbox, so it must not be a button itself.
        expect(mediaHeader.attributes('role')).toBeUndefined();

        const toggle = mediaHeader.find('button.sw-integration-mcp-allowlist__group-label');
        expect(toggle.attributes('type')).toBe('button');
        expect(toggle.text()).toBe('Media');
        expect(toggle.find('mt-checkbox-stub').exists()).toBe(false);
        expect(toggle.attributes('aria-expanded')).toBe('false');

        // A native button turns Enter and Space into a click.
        await toggle.trigger('click');

        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(toolLabels(wrapper)).toStrictEqual(['Media Upload']);

        await toggle.trigger('click');

        expect(toggle.attributes('aria-expanded')).toBe('false');
        expect(toolLabels(wrapper)).toStrictEqual([]);
    });

    /** @behavior */
    it('shows a tool with a description in the expandable layout', async () => {
        const wrapper = await createWrapper({
            tools: [
                { ...entityUpsert, description: 'Creates or updates entities.', deprecated: true, replacedBy: null },
                entityDelete,
            ],
        });
        await expandTools(wrapper);

        const header = wrapper.find('.sw-integration-mcp-allowlist__item-header');
        expect(header.find('mt-checkbox-stub').attributes('label')).toBe('Entity Upsert');
        expect(header.find('.sw-integration-mcp-allowlist__secondary-text').text()).toBe('shopware-entity-upsert');
        expect(header.find('.sw-integration-mcp-allowlist__deprecated-badge').exists()).toBe(true);
        expect(wrapper.find('.sw-integration-mcp-allowlist__tool-description').exists()).toBe(false);

        await header.trigger('click');

        expect(wrapper.find('.sw-integration-mcp-allowlist__tool-description').text()).toBe('Creates or updates entities.');
        expect(
            wrapper.findAll('.sw-integration-mcp-allowlist__privilege-list .mt-badge-stub').map((chip) => chip.text()),
        ).toStrictEqual([
            '<entity>:create',
            '<entity>:update',
        ]);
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

    /** @behavior */
    it('joins denied capability types in the admin locale', async () => {
        Shopware.Store.get('session').currentLocale = 'de-DE';

        const wrapper = await createWrapper({
            tools: [entityUpsert],
            resources: [{ uri: 'shopware://entities', name: 'entities', description: null, mimeType: null }],
            prompts: [{ name: 'shopware-context', title: null, description: null }],
            props: { allowlist: { tools: ['shopware-entity-upsert'], resources: [], prompts: [] } },
        });

        expect(wrapper.text()).toContain(
            'sw-integration.mcp.deniedTypeWarning {"types":"sw-integration.mcp.resourcesSection und sw-integration.mcp.promptsSection"}',
        );
    });
});

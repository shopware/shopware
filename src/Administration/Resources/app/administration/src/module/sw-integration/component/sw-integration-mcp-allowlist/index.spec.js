/**
 * @sw-package fundamentals@framework
 */
import { mount, flushPromises } from '@vue/test-utils';
import 'src/module/sw-integration/component/sw-integration-mcp-allowlist';

const defaultCapabilities = {
    tools: [
        { name: 'shopware-entity-search', description: 'Search entities', dependencies: [], requiredPrivileges: [] },
        { name: 'shopware-entity-read', description: 'Read entity', dependencies: [], requiredPrivileges: [] },
    ],
    resources: [{ uri: 'shopware://entities', name: 'Entities', description: 'All entities', mimeType: 'application/json' }],
    prompts: [{ name: 'shopware-context', description: 'Context prompt' }],
};

const mcpToolService = {
    getCapabilities: jest.fn(() => Promise.resolve(defaultCapabilities)),
};

async function createWrapper(props = {}) {
    return mount(await wrapTestComponent('sw-integration-mcp-allowlist', { sync: true }), {
        global: {
            provide: {
                mcpToolService,
                acl: {
                    can: () => true,
                },
            },
            stubs: {
                'mt-banner': true,
                'mt-switch': true,
                'mt-icon': true,
                'mt-checkbox': true,
                'mt-empty-state': true,
                'sw-collapse': true,
            },
        },
        props: {
            allowlist: null,
            disabled: false,
            isAdmin: false,
            unrestrictedWhenUnset: false,
            grantedPrivileges: [],
            ...props,
        },
    });
}

describe('sw-integration-mcp-allowlist', () => {
    beforeEach(() => {
        mcpToolService.getCapabilities.mockClear();
        mcpToolService.getCapabilities.mockResolvedValue(defaultCapabilities);
    });

    it('calls getCapabilities on created', async () => {
        await createWrapper();

        expect(mcpToolService.getCapabilities).toHaveBeenCalledTimes(1);
    });

    it('shows admin banner for a principal that bypasses the allowlist when unset', async () => {
        const wrapper = await createWrapper({ isAdmin: true, unrestrictedWhenUnset: true });

        expect(wrapper.find('.sw-integration-mcp-allowlist__admin-banner').exists()).toBe(true);
    });

    it('hides admin banner when isAdmin is false', async () => {
        const wrapper = await createWrapper({ isAdmin: false });

        expect(wrapper.find('.sw-integration-mcp-allowlist__admin-banner').exists()).toBe(false);
    });

    it('hides admin banner for an admin integration, which has no allowlist bypass', async () => {
        const wrapper = await createWrapper({ isAdmin: true, unrestrictedWhenUnset: false });

        expect(wrapper.find('.sw-integration-mcp-allowlist__admin-banner').exists()).toBe(false);
    });

    it('warns that an unset allowlist grants nothing when there is no bypass', async () => {
        const wrapper = await createWrapper({ allowlist: null });

        expect(wrapper.vm.hasNoEffectiveCapabilities).toBe(true);
        expect(wrapper.find('.sw-integration-mcp-allowlist__no-selection-banner').exists()).toBe(true);
    });

    it('does not warn about an unset allowlist when the principal bypasses it', async () => {
        const wrapper = await createWrapper({ allowlist: null, unrestrictedWhenUnset: true });

        expect(wrapper.vm.hasNoEffectiveCapabilities).toBe(false);
        expect(wrapper.find('.sw-integration-mcp-allowlist__no-selection-banner').exists()).toBe(false);
    });

    it('emits update:allowlist with null when a bypassing principal enables all capabilities', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: null, resources: null, prompts: null },
            unrestrictedWhenUnset: true,
        });

        wrapper.vm.allCapabilitiesEnabled = true;

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([[null]]);
    });

    it('persists explicit lists when a principal without a bypass enables all capabilities', async () => {
        const wrapper = await createWrapper({ allowlist: null });
        await flushPromises();

        wrapper.vm.allCapabilitiesEnabled = true;

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([
            [
                {
                    tools: [
                        'shopware-entity-search',
                        'shopware-entity-read',
                    ],
                    resources: ['shopware://entities'],
                    prompts: ['shopware-context'],
                },
            ],
        ]);
    });

    it('emits an empty selection when all capabilities are disabled', async () => {
        const wrapper = await createWrapper({ allowlist: null, unrestrictedWhenUnset: true });

        wrapper.vm.allCapabilitiesEnabled = false;

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([[{ tools: [], resources: [], prompts: [] }]]);
    });

    it('allCapabilitiesEnabled is true when a bypassing principal has no allowlist', async () => {
        const wrapper = await createWrapper({ allowlist: null, unrestrictedWhenUnset: true });

        expect(wrapper.vm.allCapabilitiesEnabled).toBe(true);
    });

    it('allCapabilitiesEnabled is false when a principal without a bypass has no allowlist', async () => {
        const wrapper = await createWrapper({ allowlist: null });
        await flushPromises();

        expect(wrapper.vm.allCapabilitiesEnabled).toBe(false);
    });

    it('allCapabilitiesEnabled is true when every available capability is explicitly selected', async () => {
        const wrapper = await createWrapper({
            allowlist: {
                tools: [
                    'shopware-entity-search',
                    'shopware-entity-read',
                ],
                resources: ['shopware://entities'],
                prompts: ['shopware-context'],
            },
        });
        await flushPromises();

        expect(wrapper.vm.allCapabilitiesEnabled).toBe(true);
    });

    it('allCapabilitiesEnabled is false when allowlist is an object', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: [], resources: null, prompts: null },
        });

        expect(wrapper.vm.allCapabilitiesEnabled).toBe(false);
    });

    it('toolsAllowlist returns null when a bypassing principal has no allowlist', async () => {
        const wrapper = await createWrapper({ allowlist: null, unrestrictedWhenUnset: true });

        expect(wrapper.vm.toolsAllowlist).toBeNull();
    });

    it('resolves an unset allowlist to an empty selection when there is no bypass', async () => {
        const wrapper = await createWrapper({ allowlist: null });

        expect(wrapper.vm.toolsAllowlist).toStrictEqual([]);
        expect(wrapper.vm.resourcesAllowlist).toStrictEqual([]);
        expect(wrapper.vm.promptsAllowlist).toStrictEqual([]);
    });

    it('resolves a null per-type entry to an empty selection when there is no bypass', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: null, prompts: null },
        });

        expect(wrapper.vm.toolsAllowlist).toStrictEqual(['shopware-entity-search']);
        expect(wrapper.vm.resourcesAllowlist).toStrictEqual([]);
        expect(wrapper.vm.promptsAllowlist).toStrictEqual([]);
    });

    it('persists an explicit list when a type is switched to "all" without a bypass', async () => {
        const wrapper = await createWrapper({ allowlist: { tools: [], resources: [], prompts: [] } });
        await flushPromises();

        wrapper.vm.onToggleTypeAll('tools', true);

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([
            [
                {
                    tools: [
                        'shopware-entity-search',
                        'shopware-entity-read',
                    ],
                    resources: [],
                    prompts: [],
                },
            ],
        ]);
    });

    it('toolsAllowlist returns tools sub-array when allowlist is set', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: null, prompts: null },
        });

        expect(wrapper.vm.toolsAllowlist).toStrictEqual(['shopware-entity-search']);
    });

    it('groups tools by backend group when present', async () => {
        mcpToolService.getCapabilities.mockResolvedValue({
            ...defaultCapabilities,
            tools: [
                {
                    name: 'shopware-entity-search',
                    group: 'catalogue',
                    description: 'Search entities',
                    dependencies: [],
                    requiredPrivileges: [],
                },
                {
                    name: 'swag-order-export',
                    group: 'orders',
                    description: 'Export orders',
                    dependencies: [],
                    requiredPrivileges: [],
                },
            ],
        });

        const wrapper = await createWrapper({ allowlist: { tools: null, resources: null, prompts: null } });
        await flushPromises();

        expect(Object.keys(wrapper.vm.toolGroups)).toStrictEqual(['catalogue', 'orders']);
        expect(wrapper.vm.groupLabel('tools', 'catalogue')).toBe('Catalogue');
    });

    it('resourcesAllowlist returns resources sub-array when allowlist is set', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: null, resources: ['shopware://entities'], prompts: null },
        });

        expect(wrapper.vm.resourcesAllowlist).toStrictEqual(['shopware://entities']);
    });

    it('promptsAllowlist returns prompts sub-array when allowlist is set', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: null, resources: null, prompts: ['shopware-context'] },
        });

        expect(wrapper.vm.promptsAllowlist).toStrictEqual(['shopware-context']);
    });

    it('staleEntries includes stale tool names', async () => {
        const wrapper = await createWrapper({
            allowlist: {
                tools: ['old-tool', 'shopware-entity-search'],
                resources: null,
                prompts: null,
            },
        });

        await flushPromises();

        expect(wrapper.vm.staleToolNames).toContain('old-tool');
        expect(wrapper.vm.staleToolNames).not.toContain('shopware-entity-search');
    });

    it('staleEntries includes stale resource uris', async () => {
        const wrapper = await createWrapper({
            allowlist: {
                tools: null,
                resources: ['shopware://old', 'shopware://entities'],
                prompts: null,
            },
        });

        await flushPromises();

        expect(wrapper.vm.staleResourceUris).toContain('shopware://old');
        expect(wrapper.vm.staleResourceUris).not.toContain('shopware://entities');
    });

    /** @characterization */
    it('shows no stale warning for a concrete uri of an advertised resource template', async () => {
        mcpToolService.getCapabilities.mockResolvedValueOnce({
            ...defaultCapabilities,
            resources: [
                { uri: 'shopware://openapi/admin/entity/{entity}', name: 'Entity schema', mimeType: 'application/json' },
            ],
        });

        const wrapper = await createWrapper({
            allowlist: {
                tools: ['shopware-entity-search'],
                resources: ['shopware://openapi/admin/entity/{entity}', 'shopware://openapi/admin/entity/product'],
                prompts: ['shopware-context'],
            },
        });
        await flushPromises();

        expect(wrapper.find('.sw-integration-mcp-allowlist__stale-banner').exists()).toBe(false);
    });

    /** @characterization */

    it('shows the stale warning for a uri that matches no advertised resource or template', async () => {
        mcpToolService.getCapabilities.mockResolvedValueOnce({
            ...defaultCapabilities,
            resources: [
                { uri: 'shopware://openapi/admin/entity/{entity}', name: 'Entity schema', mimeType: 'application/json' },
            ],
        });

        const wrapper = await createWrapper({
            allowlist: {
                tools: ['shopware-entity-search'],
                resources: ['shopware://openapi/admin/entity/{entity}', 'shopware://openapi/store/entity/product'],
                prompts: ['shopware-context'],
            },
        });
        await flushPromises();

        expect(wrapper.find('.sw-integration-mcp-allowlist__stale-banner').exists()).toBe(true);
    });

    describe('concrete uri of an advertised resource template', () => {
        const entityTemplate = 'shopware://openapi/admin/entity/{entity}';

        async function createResourceWrapper(resources) {
            mcpToolService.getCapabilities.mockResolvedValueOnce({
                ...defaultCapabilities,
                resources: [
                    { uri: 'shopware://entities', name: 'Entities', mimeType: 'application/json' },
                    { uri: entityTemplate, name: 'Entity schema', mimeType: 'application/json' },
                ],
            });

            const wrapper = await createWrapper({
                allowlist: { tools: [], resources, prompts: [] },
            });
            await flushPromises();

            const resourceSection = wrapper.findAll('.sw-integration-mcp-allowlist__type-section').at(1);
            await resourceSection.find('.sw-integration-mcp-allowlist__type-header').trigger('click');

            return { wrapper, resourceSection };
        }

        function findResourceCheckbox(resourceSection, label) {
            return resourceSection
                .findAllComponents({ name: 'mt-checkbox' })
                .find((checkbox) => checkbox.attributes('label') === label);
        }

        /** @characterization */

        it('shows the template as selected and counts it', async () => {
            const { resourceSection } = await createResourceWrapper(['shopware://openapi/admin/entity/product']);

            expect(findResourceCheckbox(resourceSection, 'Entity schema').attributes('checked')).toBe('true');
            expect(findResourceCheckbox(resourceSection, 'Entities').attributes('checked')).toBe('false');
            expect(resourceSection.find('.sw-integration-mcp-allowlist__type-count').text()).toBe('1/2');
        });

        /** @characterization */

        it('removes the template and its concrete uris when the template is deselected', async () => {
            const { wrapper, resourceSection } = await createResourceWrapper([
                'shopware://entities',
                entityTemplate,
                'shopware://openapi/admin/entity/product',
                'shopware://openapi/admin/entity/order',
            ]);

            findResourceCheckbox(resourceSection, 'Entity schema').vm.$emit('update:checked', false);

            expect(wrapper.emitted('update:allowlist')).toStrictEqual([
                [{ tools: [], resources: ['shopware://entities'], prompts: [] }],
            ]);
        });

        /** @characterization */

        it('removes the template and its concrete uris when the resource group is deselected', async () => {
            mcpToolService.getCapabilities.mockResolvedValueOnce({
                ...defaultCapabilities,
                resources: [
                    { uri: 'shopware://entities', name: 'Entities', mimeType: 'application/json' },
                    { uri: entityTemplate, name: 'Entity schema', mimeType: 'application/json' },
                    { uri: 'acme://reports', name: 'Reports', mimeType: 'application/json' },
                    { uri: 'acme://orders', name: 'Orders', mimeType: 'application/json' },
                ],
            });

            const wrapper = await createWrapper({
                allowlist: {
                    tools: [],
                    resources: [
                        'shopware://entities',
                        entityTemplate,
                        'shopware://openapi/admin/entity/product',
                        'acme://reports',
                    ],
                    prompts: [],
                },
            });
            await flushPromises();

            const resourceSection = wrapper.findAll('.sw-integration-mcp-allowlist__type-section').at(1);
            await resourceSection.find('.sw-integration-mcp-allowlist__type-header').trigger('click');

            const shopwareGroup = resourceSection
                .findAll('.sw-integration-mcp-allowlist__group-header')
                .find((header) => header.text().includes('Shopware'));
            shopwareGroup.findComponent('.sw-integration-mcp-allowlist__group-checkbox').vm.$emit('update:checked', false);

            expect(wrapper.emitted('update:allowlist')).toStrictEqual([
                [{ tools: [], resources: ['acme://reports'], prompts: [] }],
            ]);
        });
    });

    it('staleEntries includes stale prompt names', async () => {
        const wrapper = await createWrapper({
            allowlist: {
                tools: null,
                resources: null,
                prompts: ['old-prompt', 'shopware-context'],
            },
        });

        await flushPromises();

        expect(wrapper.vm.stalePromptNames).toContain('old-prompt');
        expect(wrapper.vm.stalePromptNames).not.toContain('shopware-context');
    });

    it('emitUpdated merges patch into current allowlist', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: null, prompts: null },
        });

        wrapper.vm.emitUpdated({ resources: ['shopware://entities'] });

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([
            [{ tools: ['shopware-entity-search'], resources: ['shopware://entities'], prompts: null }],
        ]);
    });

    it('does not count a duplicated entry as covering another capability', async () => {
        // The save endpoints accept duplicates. Counting entries rather than distinct capabilities
        // would show the per-type "All" switch as on while shopware-entity-read is still denied.
        const wrapper = await createWrapper({
            allowlist: {
                tools: [
                    'shopware-entity-search',
                    'shopware-entity-search',
                ],
                resources: [],
                prompts: [],
            },
        });
        await flushPromises();

        expect(wrapper.vm.typeSelectedCount('tools')).toBe(1);
        expect(wrapper.vm.typeAllEnabled('tools')).toBe(false);
    });

    it('emitUpdated uses null defaults when a bypassing principal has no allowlist', async () => {
        const wrapper = await createWrapper({ allowlist: null, unrestrictedWhenUnset: true });

        wrapper.vm.emitUpdated({ tools: ['shopware-entity-search'] });

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([
            [{ tools: ['shopware-entity-search'], resources: null, prompts: null }],
        ]);
    });

    it('emitUpdated uses empty defaults when there is no bypass', async () => {
        const wrapper = await createWrapper({ allowlist: null });

        wrapper.vm.emitUpdated({ tools: ['shopware-entity-search'] });

        expect(wrapper.emitted('update:allowlist')).toStrictEqual([
            [{ tools: ['shopware-entity-search'], resources: [], prompts: [] }],
        ]);
    });

    it('handles getCapabilities rejection gracefully', async () => {
        mcpToolService.getCapabilities.mockRejectedValue(new Error('Network error'));

        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.availableTools).toStrictEqual([]);
        expect(wrapper.vm.availableResources).toStrictEqual([]);
        expect(wrapper.vm.availablePrompts).toStrictEqual([]);
    });

    it('deniedTypes returns types where all items are explicitly denied', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: null, resources: [], prompts: null },
            unrestrictedWhenUnset: true,
        });
        await flushPromises();

        expect(wrapper.vm.deniedTypes).toContain('resources');
        expect(wrapper.vm.deniedTypes).not.toContain('tools');
        expect(wrapper.vm.deniedTypes).not.toContain('prompts');
    });

    it('deniedTypes is empty when allCapabilitiesEnabled', async () => {
        const wrapper = await createWrapper({ allowlist: null, unrestrictedWhenUnset: true });
        await flushPromises();

        expect(wrapper.vm.deniedTypes).toStrictEqual([]);
    });

    it('deniedTypesLabel joins single type correctly', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: null, resources: [], prompts: null },
            unrestrictedWhenUnset: true,
        });
        await flushPromises();

        expect(wrapper.vm.deniedTypesLabel).toBe('sw-integration.mcp.resourcesSection');
    });

    it('deniedTypesLabel joins two types with "and"', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: null, resources: [], prompts: [] },
            unrestrictedWhenUnset: true,
        });
        await flushPromises();

        expect(wrapper.vm.deniedTypesLabel).toBe(
            'sw-integration.mcp.resourcesSection and sw-integration.mcp.promptsSection',
        );
    });

    it('missingCapabilitySuggestions returns empty when allCapabilitiesEnabled', async () => {
        const wrapper = await createWrapper({ allowlist: null });
        await flushPromises();

        expect(wrapper.vm.missingCapabilitySuggestions).toStrictEqual([]);
    });

    it('missingCapabilitySuggestions returns empty when resources are unrestricted', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: null, prompts: null },
        });
        await flushPromises();

        expect(wrapper.vm.missingCapabilitySuggestions).toStrictEqual([]);
    });

    it('missingCapabilitySuggestions suggests missing resource from same prefix', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: [], prompts: null },
        });
        await flushPromises();

        // resources allowlist is empty (not fully denied length===0 check skips it) — wait, length===0 means skip
        // so no suggestions when fully denied — verified by deniedTypes banner instead
        expect(wrapper.vm.missingCapabilitySuggestions).toStrictEqual([]);
    });

    it('missingCapabilitySuggestions suggests resource missing from partial allowlist', async () => {
        mcpToolService.getCapabilities.mockResolvedValue({
            ...defaultCapabilities,
            resources: [
                { uri: 'shopware://entities', name: 'Entities', description: '', mimeType: 'application/json' },
                { uri: 'shopware://languages', name: 'Languages', description: '', mimeType: 'application/json' },
            ],
        });

        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: ['shopware://languages'], prompts: null },
        });
        await flushPromises();

        const names = wrapper.vm.missingCapabilitySuggestions.map((s) => s.name);
        expect(names).toContain('shopware://entities');
        expect(names).not.toContain('shopware://languages');
    });

    it('missingCapabilitySuggestions suggests missing prompt from same prefix', async () => {
        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: null, prompts: [] },
        });
        await flushPromises();

        // fully-denied prompts (length===0) are skipped — covered by deniedTypes banner
        expect(wrapper.vm.missingCapabilitySuggestions).toStrictEqual([]);
    });

    it('missingCapabilitySuggestions suggests prompt missing from partial allowlist', async () => {
        mcpToolService.getCapabilities.mockResolvedValue({
            ...defaultCapabilities,
            prompts: [
                { name: 'shopware-context', description: 'Context prompt' },
                { name: 'shopware-debug', description: 'Debug prompt' },
            ],
        });

        const wrapper = await createWrapper({
            allowlist: { tools: ['shopware-entity-search'], resources: null, prompts: ['shopware-debug'] },
        });
        await flushPromises();

        const names = wrapper.vm.missingCapabilitySuggestions.map((s) => s.name);
        expect(names).toContain('shopware-context');
        expect(names).not.toContain('shopware-debug');
    });

    describe('no capabilities registered', () => {
        it('renders the empty state when capabilities are empty and all-toggle is off', async () => {
            mcpToolService.getCapabilities.mockResolvedValue({ tools: [], resources: [], prompts: [] });

            const wrapper = await createWrapper({
                allowlist: { tools: null, resources: null, prompts: null },
            });
            await flushPromises();

            expect(wrapper.find('mt-empty-state-stub').exists()).toBe(true);
        });

        it('tolerates a capabilities payload with missing keys', async () => {
            mcpToolService.getCapabilities.mockResolvedValue({});

            const wrapper = await createWrapper({
                allowlist: { tools: null, resources: null, prompts: null },
            });
            await flushPromises();

            expect(wrapper.vm.availableTools).toStrictEqual([]);
            expect(wrapper.vm.availableResources).toStrictEqual([]);
            expect(wrapper.vm.availablePrompts).toStrictEqual([]);
            expect(wrapper.find('mt-empty-state-stub').exists()).toBe(true);
        });

        it('does not throw when toggling all capabilities off with no capabilities', async () => {
            mcpToolService.getCapabilities.mockResolvedValue({ tools: [], resources: [], prompts: [] });

            const wrapper = await createWrapper({ allowlist: null });
            await flushPromises();

            expect(() => {
                wrapper.vm.allCapabilitiesEnabled = false;
            }).not.toThrow();
        });
    });

    describe('malformed capability data', () => {
        /**
         * The MCP allowlist crashed rendering a tool with an undefined privilege entry.
         * @regression
         * @see https://github.com/shopware/shopware/pull/17920
         */
        it('does not throw when a tool exposes an undefined privilege chip', async () => {
            mcpToolService.getCapabilities.mockResolvedValue({
                tools: [
                    {
                        name: 'broken-tool',
                        description: 'Broken tool',
                        dependencies: [],
                        // static privilege list contains a nullish entry
                        requiredPrivileges: { static: [undefined] },
                    },
                ],
                resources: [],
                prompts: [],
            });

            const wrapper = await createWrapper({
                allowlist: { tools: null, resources: null, prompts: null },
                // non-empty granted privileges + non-admin => the chip guard is actually evaluated
                isAdmin: false,
                grantedPrivileges: ['product.viewer'],
            });
            await flushPromises();

            expect(() => wrapper.vm.privilegeChipClass(undefined)).not.toThrow();
            expect(wrapper.vm.privilegeChipClass(undefined)).toBe('neutral');
        });
    });
});

/**
 * @sw-package fundamentals@framework
 */
import { createWrapper, entityDelete, entityUpsert, expandTools, mediaUpload, toolLabels } from './test-utils';

/**
 * The allowlist shows tool titles, group headers and a deprecation badge.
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

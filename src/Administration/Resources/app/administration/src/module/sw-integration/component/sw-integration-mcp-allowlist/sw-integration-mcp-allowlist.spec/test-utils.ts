/**
 * @sw-package fundamentals@framework
 */
import { mount, flushPromises } from '@vue/test-utils';
import 'src/module/sw-integration/component/sw-integration-mcp-allowlist';

/** @private */
export const entityUpsert = {
    name: 'shopware-entity-upsert',
    title: 'Entity Upsert',
    group: 'entity',
    dependencies: [],
    requiredPrivileges: { static: [], entityParam: 'entity', operations: ['create', 'update'] },
};

/** @private */
export const stateTransition = {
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

/** @private */
export const entityDelete = {
    name: 'shopware-entity-delete',
    group: 'entity',
    dependencies: [],
    requiredPrivileges: null,
};

/** @private */
export const mediaUpload = {
    name: 'shopware-media-upload',
    title: 'Media Upload',
    group: 'media',
    dependencies: [],
    requiredPrivileges: null,
};

/** @private */
export const mcpToolService = {
    getCapabilities: jest.fn(),
};

type Capability = Record<string, unknown>;

/** @private */
export async function createWrapper({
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

/** @private */
export async function expandTools(wrapper: Awaited<ReturnType<typeof createWrapper>>) {
    await wrapper.find('.sw-integration-mcp-allowlist__type-header').trigger('click');
}

/** @private */
export function toolLabels(wrapper: Awaited<ReturnType<typeof createWrapper>>) {
    return wrapper.findAll('mt-checkbox-stub[label]').map((checkbox) => checkbox.attributes('label'));
}

/** @private */
export function privilegeChip(wrapper: Awaited<ReturnType<typeof createWrapper>>, text: string) {
    const chip = wrapper.findAll('.mt-badge-stub').find((badge) => badge.text() === text);
    if (!chip) {
        throw new Error(`No privilege chip "${text}" is rendered.`);
    }

    return chip;
}

/**
 * `v-tooltip` sets its message as HTML: returns the text of every line.
 *
 * @private
 */
export function tooltipLines(element: ReturnType<typeof privilegeChip>) {
    const tooltip = document.createElement('div');
    tooltip.innerHTML = element.attributes('data-tooltip') ?? '';

    return Array.from(tooltip.childNodes)
        .map((node) => node.textContent)
        .filter((text) => !!text);
}

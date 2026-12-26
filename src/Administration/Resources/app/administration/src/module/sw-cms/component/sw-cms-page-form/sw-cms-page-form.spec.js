/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import '../../mixin/sw-cms-state.mixin';

let resizeObserverList = [];

global.ResizeObserver = class ResizeObserver {
    constructor(callback) {
        this.observerCallback = callback;
        this.observerList = [];

        resizeObserverList.push(this);
    }

    observe(el) {
        this.observerList.push(el);
    }

    unobserve() {
        // do nothing
    }

    disconnect() {
        // do nothing
    }

    _execute() {
        this.observerCallback(this.observerList);
    }
};

const defaultPage = {
    sections: [
        {
            blocks: [
                {
                    name: 'BLOCK NAME',
                    slots: [
                        {
                            type: 'text',
                        },
                    ],
                },
            ],
        },
        {
            blocks: [],
        },
    ],
};

async function createWrapper(page = defaultPage, blockRegistry = {}) {
    return mount(
        await wrapTestComponent('sw-cms-page-form', {
            sync: true,
        }),
        {
            props: {
                page,
            },
            global: {
                stubs: {
                    'sw-cms-el-config-text': {
                        template: '<div class="sw-cms-el-config-text">Config element</div>',
                        props: ['element', 'elementData'],
                    },
                    'sw-extension-component-section': true,
                    'sw-cms-form-sync': {
                        template: '<slot />',
                        props: ['element', 'contentEntity'],
                    },
                },
                provide: {
                    cmsService: {
                        getCmsBlockRegistry: () => {
                            return blockRegistry;
                        },
                        getCmsElementRegistry: () => {
                            return {
                                text: {
                                    configComponent: 'sw-cms-el-config-text',
                                },
                            };
                        },
                    },
                },
            },
        },
    );
}

describe('module/sw-cms/component/sw-cms-page-form', () => {
    beforeEach(() => {
        resizeObserverList = [];
    });

    it("should have only one empty state 'card'", async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const lengthOfEmptyStates = wrapper.findAll('.sw-cms-page-form__block-card.is--empty').length;

        expect(lengthOfEmptyStates).toBe(1);
    });

    it('should have correct path to snippet', async () => {
        const wrapper = await createWrapper();
        const textOfEmptyStateBlock = wrapper.find('.sw-cms-page-form__empty-state-text').text();

        expect(textOfEmptyStateBlock).toBe('sw-cms.section.sectionEmptyState');
    });

    it('should have an cms section with a text element', async () => {
        const wrapper = await createWrapper();
        const configElement = wrapper.getComponent('.sw-cms-el-config-text');

        expect(configElement.text()).toBe('Config element');
        expect(configElement.props()).toEqual({
            element: {
                type: 'text',
            },
            elementData: {
                configComponent: 'sw-cms-el-config-text',
            },
        });
    });

    it('display the block name', async () => {
        const wrapper = await createWrapper();
        const blockNameText = wrapper.findByText('div', 'BLOCK NAME');

        expect(blockNameText.exists()).toBe(true);
    });

    it('display the device active in viewport', async () => {
        const wrapper = await createWrapper();
        const formDeviceActions = wrapper.find('.sw-cms-page-form__device-actions');
        const blockFormDeviceActions = wrapper.find('.sw-cms-page-form__block-device-actions');

        await flushPromises();

        expect(formDeviceActions.exists()).toBeTruthy();
        expect(blockFormDeviceActions.exists()).toBeTruthy();
    });

    it('resolves distinct labels for unnamed app blocks via appBlockName', async () => {
        const appPage = {
            sections: [
                {
                    blocks: [
                        {
                            name: null,
                            type: 'app-renderer',
                            customFields: {
                                appBlockName: 'probe-block-one',
                            },
                            slots: [],
                        },
                        {
                            name: '',
                            type: 'app-renderer',
                            customFields: {
                                appBlockName: 'probe-block-two',
                            },
                            slots: [],
                        },
                    ],
                },
            ],
        };

        const wrapper = await createWrapper(appPage, {
            'app-renderer': {
                name: 'app-renderer',
                hidden: true,
            },
            'app-renderer-probe-block-one': {
                name: 'app-renderer-probe-block-one',
                label: 'Probe block ONE',
            },
            'app-renderer-probe-block-two': {
                name: 'app-renderer-probe-block-two',
                label: 'Probe block TWO',
            },
        });

        const blockCards = wrapper.findAll('.sw-cms-page-form__block-card');
        expect(blockCards).toHaveLength(2);
        expect(blockCards[0].text()).toContain('Probe block ONE');
        expect(blockCards[1].text()).toContain('Probe block TWO');
    });

    /** @characterization */
    it('shows the label of the block type for unnamed blocks that do not come from an app', async () => {
        const page = {
            sections: [
                {
                    blocks: [
                        {
                            name: '',
                            type: 'text-hero',
                            customFields: null,
                            slots: [],
                        },
                    ],
                },
            ],
        };

        const wrapper = await createWrapper(page, {
            'text-hero': {
                name: 'text-hero',
                label: 'Text hero label',
            },
        });

        expect(wrapper.get('.sw-cms-page-form__block-card').text()).toContain('Text hero label');
    });

    /** @characterization */
    it('still renders an unnamed app block when its app no longer registers it', async () => {
        const page = {
            sections: [
                {
                    blocks: [
                        {
                            name: '',
                            type: 'app-renderer',
                            customFields: {
                                appBlockName: 'removed-block',
                            },
                            slots: [
                                {
                                    type: 'text',
                                },
                            ],
                        },
                    ],
                },
            ],
        };

        const wrapper = await createWrapper(page, {
            'app-renderer': {
                name: 'app-renderer',
                hidden: true,
            },
            'app-renderer-other-block': {
                name: 'app-renderer-other-block',
                label: 'Other block',
            },
        });

        const blockCard = wrapper.get('.sw-cms-page-form__block-card');
        expect(blockCard.find('.sw-cms-el-config-text').exists()).toBe(true);
        expect(blockCard.text()).not.toContain('Other block');
    });
});

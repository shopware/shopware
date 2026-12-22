import { mount } from '@vue/test-utils';
import debounce from 'lodash/debounce';

const previewEntityUrl = jest.fn();

async function createWrapper(interactionMode?: 'select' | 'view') {
    return mount(await wrapTestComponent('sw-experience-studio-preview', { sync: true }), {
        attachTo: document.body,
        props: {
            layout: { id: 'layout-1', name: 'Summer Sale', layout: [{ id: 'element-1', component: 'Sw:Content:Text' }] },
            salesChannelId: 'storefront',
            entityType: 'category',
            entityId: 'summer-shoes',
            languageId: 'english',
            ...(interactionMode ? { interactionMode } : {}),
        },
    });
}

describe('module/sw-experience-studio/component/sw-experience-studio-preview interaction mode', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>> | null = null;

    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- Register the local preview service stub for this suite.
        Shopware.Service().register('contentSystemPreviewService', () => ({ previewEntityUrl }));
    });

    beforeEach(() => {
        jest.useFakeTimers({ doNotFake: ['nextTick', 'setImmediate'] });
        jest.spyOn(Shopware.Utils, 'debounce').mockImplementation(debounce);
        previewEntityUrl.mockReset().mockResolvedValue('https://shop.example/content-system/preview/token-1');
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        jest.useRealTimers();
        jest.restoreAllMocks();
    });

    async function loadPreview(): Promise<string | undefined> {
        await jest.advanceTimersByTimeAsync(800);
        await flushPromises();

        return wrapper?.find('iframe').attributes('src');
    }

    /** @characterization */
    it('opens the page in select mode inside a frame of the editor', async () => {
        wrapper = await createWrapper();

        expect(await loadPreview()).toBe('https://shop.example/content-system/preview/token-1');
    });

    /** @characterization */
    it('opens the page in the view mode of the Storefront preview', async () => {
        wrapper = await createWrapper('view');

        expect(await loadPreview()).toBe('https://shop.example/content-system/preview/token-1?mode=view');
    });

    /** @characterization */
    it.each([
        { interactionMode: 'select' as const, expected: [['element-1']] },
        { interactionMode: 'view' as const, expected: undefined },
    ])('reports element selections only in $interactionMode mode', async ({ interactionMode, expected }) => {
        wrapper = await createWrapper(interactionMode);
        await loadPreview();
        await wrapper.get('iframe').trigger('load');
        const iframe = wrapper.get('iframe').element as HTMLIFrameElement;

        window.dispatchEvent(
            new MessageEvent('message', {
                source: iframe.contentWindow,
                origin: new URL(iframe.src).origin,
                data: { source: 'sw-experience-studio-preview', type: 'select-element', elementId: 'element-1' },
            }),
        );

        expect(wrapper.emitted('select-element')).toEqual(expected);
    });
});

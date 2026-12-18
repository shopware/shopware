import { shallowMount } from '@vue/test-utils';
import { reactive, type Component } from 'vue';
import debounce from 'lodash/debounce';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import previewComponent from './index';

describe('module/sw-experience-studio/component/sw-experience-studio-preview', () => {
    const methods = (previewComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

    const previewEntityUrl = jest.fn<Promise<string>, [{ layout: ContentElementNode[]; rootAssociations: string[] }]>();

    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- Register the preview service stub once, the service container instantiates a provider only once.
        Shopware.Service().register('contentSystemPreviewService', () => ({ previewEntityUrl }));
    });

    beforeEach(() => {
        previewEntityUrl.mockResolvedValue('https://storefront.local/preview');
    });

    const messageHandlers: EventListener[] = [];
    afterEach(() => {
        messageHandlers.forEach((handler) => window.removeEventListener('message', handler));
        messageHandlers.length = 0;
    });

    it('schedules a debounced reload', () => {
        const debouncedLoadPreview = jest.fn();

        methods.schedulePreviewReload.call({ debouncedLoadPreview });

        expect(debouncedLoadPreview).toHaveBeenCalledTimes(1);
    });

    it('configures the preview reload debounce to 800 ms', () => {
        const debounceSpy = jest.spyOn(Shopware.Utils, 'debounce');
        const vm = {
            debouncedLoadPreview: null as (() => void) | null,
            previewMessageHandler: null as ((event: MessageEvent) => void) | null,
            isTrustedPreviewMessage: () => true,
            schedulePreviewReload: jest.fn(),
            loadPreview: jest.fn(),
            $emit: jest.fn(),
        };

        (previewComponent as unknown as { created: () => void }).created.call(vm);
        messageHandlers.push(vm.previewMessageHandler as EventListener);
        expect(debounceSpy).toHaveBeenCalledWith(expect.any(Function), 800);
    });

    it('relays element selection but ignores inline edit messages from the preview', () => {
        const created = (previewComponent as unknown as { created: () => void }).created;
        const emit = jest.fn();
        const vm = {
            debouncedLoadPreview: null as (() => void) | null,
            previewMessageHandler: null as ((event: MessageEvent) => void) | null,
            isTrustedPreviewMessage: () => true,
            schedulePreviewReload: jest.fn(),
            $emit: emit,
        };

        created.call(vm);
        messageHandlers.push(vm.previewMessageHandler as EventListener);

        const dispatch = (data: unknown) => {
            vm.previewMessageHandler?.({ data } as MessageEvent);
        };

        dispatch({ source: 'sw-experience-studio-preview', type: 'select-element', elementId: 'element-1' });
        dispatch({ source: 'sw-experience-studio-preview', type: 'inline-edit-start', elementId: 'element-1' });
        dispatch({
            source: 'sw-experience-studio-preview',
            type: 'inline-edit-commit',
            elementId: 'element-1',
            value: '<p>Overwritten</p>',
        });

        expect(emit).toHaveBeenCalledTimes(1);
        expect(emit).toHaveBeenCalledWith('select-element', 'element-1');
    });

    it('validates preview origin and source frame', () => {
        const frameWindow = {};
        const event = {
            source: frameWindow,
            origin: 'https://storefront.local',
        } as MessageEvent;

        const trusted = methods.isTrustedPreviewMessage.call(
            {
                getActiveFrameElement: () => ({ contentWindow: frameWindow }),
                getActiveFrameOrigin: () => 'https://storefront.local',
            },
            event,
        );
        expect(trusted).toBe(true);

        const untrusted = methods.isTrustedPreviewMessage.call(
            {
                getActiveFrameElement: () => ({ contentWindow: frameWindow }),
                getActiveFrameOrigin: () => 'https://other.local',
            },
            event,
        );
        expect(untrusted).toBe(false);
    });

    it('captures current active frame scroll position', () => {
        const scrollPosition = methods.captureActiveFrameScrollPosition.call({
            getActiveFrameElement: () => ({
                contentWindow: {
                    scrollY: 240,
                    scrollX: 16,
                },
            }),
        });

        expect(scrollPosition).toEqual({
            top: 240,
            left: 16,
        });
    });

    it('restores scroll position before loading frame switch', async () => {
        const restoreFrameScrollPosition = jest.fn().mockResolvedValue(undefined);
        const vm = {
            loadingFrame: 'b',
            activeFrame: 'a',
            pendingScrollPosition: {
                top: 140,
                left: 0,
            },
            restoreFrameScrollPosition,
        };

        await methods.onPreviewFrameLoad.call(vm, 'b');

        expect(vm.activeFrame).toBe('b');
        expect(vm.loadingFrame).toBeNull();
        expect(vm.pendingScrollPosition).toBeNull();
        expect(restoreFrameScrollPosition).toHaveBeenCalledWith('b', {
            top: 140,
            left: 0,
        });
    });

    it('prefers direct scroll capture before message fallback', async () => {
        const captureActiveFrameScrollPosition = jest.fn().mockReturnValue({
            top: 99,
            left: 12,
        });

        const result = await methods.requestActiveFrameScrollPosition.call({
            captureActiveFrameScrollPosition,
        });

        expect(captureActiveFrameScrollPosition).toHaveBeenCalledTimes(1);
        expect(result).toEqual({
            top: 99,
            left: 12,
        });
    });

    it('carries attributed specification values and root associations into the preview request body', async () => {
        const element: ContentElementNode = {
            id: 'element-1',
            component: 'Sw:Content:Text',
            attributedSpecifications: {
                'Sw:Content:Text': 'SwagBlog',
                headline: 'SwagPromotion',
            },
        };

        const vm = {
            layout: {
                layout: [element],
                rootAssociations: [
                    'manufacturer.media',
                    'cover',
                ],
            },
            salesChannelId: 'sales-channel-1',
            entityType: 'product',
            entityId: 'product-1',
            latestRequestId: 0,
            isPreviewLoading: false,
            previewLoadError: null as string | null,
            pendingScrollPosition: null,
            hasAnyPreviewFrame: false,
            resetPreviewFrames: jest.fn(),
            requestActiveFrameScrollPosition: jest.fn().mockResolvedValue(null),
            assignLoadingFrame: jest.fn(),
        };

        await methods.loadPreview.call(vm);

        const requestBodies = previewEntityUrl.mock.calls.map(([payload]) => payload);
        expect(requestBodies).toHaveLength(1);
        expect(requestBodies[0].layout[0].attributedSpecifications).toEqual({
            'Sw:Content:Text': 'SwagBlog',
            headline: 'SwagPromotion',
        });
        expect(requestBodies[0].rootAssociations).toEqual([
            'manufacturer.media',
            'cover',
        ]);
    });

    describe('when the layout root associations change on a mounted preview', () => {
        const assignLoadingFrame = jest.fn();
        let wrapper: Awaited<ReturnType<typeof mountPreview>>;

        function deferredUrl() {
            let resolve!: (url: string) => void;
            const promise = new Promise<string>((resolvePromise) => {
                resolve = resolvePromise;
            });

            return { promise, resolve };
        }

        async function mountPreview(layout: { layout: ContentElementNode[]; rootAssociations: string[] }) {
            return shallowMount(
                {
                    extends: await wrapTestComponent('sw-experience-studio-preview', { sync: true }),
                    methods: { assignLoadingFrame },
                } as Component,
                {
                    props: { layout, salesChannelId: 'channel', entityType: 'product', entityId: 'product' },
                    global: { renderStubDefaultSlot: true },
                },
            );
        }

        beforeEach(() => {
            jest.useFakeTimers({ doNotFake: ['nextTick', 'setImmediate'] });
            jest.spyOn(Shopware.Utils, 'debounce').mockImplementation(debounce);
            assignLoadingFrame.mockReset();
        });

        afterEach(() => {
            wrapper?.unmount();
            jest.useRealTimers();
        });

        /** @characterization */
        it('requests a new preview that carries the changed root associations', async () => {
            const layout = reactive({ layout: [] as ContentElementNode[], rootAssociations: ['manufacturer.media'] });
            wrapper = await mountPreview(layout);
            jest.advanceTimersByTime(800);
            await flushPromises();
            expect(previewEntityUrl).toHaveBeenCalledTimes(1);
            expect(previewEntityUrl.mock.calls[0][0].rootAssociations).toEqual(['manufacturer.media']);

            layout.rootAssociations = ['cover'];
            await flushPromises();
            jest.advanceTimersByTime(800);
            await flushPromises();

            expect(previewEntityUrl).toHaveBeenCalledTimes(2);
            expect(previewEntityUrl.mock.calls[1][0].rootAssociations).toEqual(['cover']);
        });

        /** @characterization */
        it('ignores the response of a request made for the previous root associations', async () => {
            const previous = deferredUrl();
            previewEntityUrl.mockReturnValueOnce(previous.promise);
            const layout = reactive({ layout: [] as ContentElementNode[], rootAssociations: ['manufacturer.media'] });
            wrapper = await mountPreview(layout);
            jest.advanceTimersByTime(800);
            await flushPromises();
            expect(previewEntityUrl).toHaveBeenCalledTimes(1);

            layout.rootAssociations = ['cover'];
            await flushPromises();
            previous.resolve('https://storefront.local/previous-associations');
            await flushPromises();
            expect(assignLoadingFrame).not.toHaveBeenCalled();
            jest.advanceTimersByTime(800);
            await flushPromises();

            expect(previewEntityUrl).toHaveBeenCalledTimes(2);
            expect(assignLoadingFrame).toHaveBeenCalledTimes(1);
            expect(assignLoadingFrame).toHaveBeenCalledWith('https://storefront.local/preview');
        });
    });
});

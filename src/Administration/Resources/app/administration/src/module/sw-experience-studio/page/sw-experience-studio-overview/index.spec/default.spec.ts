import type { LocationQuery } from 'vue-router';
import { mountOverview, overviewItem, translateWithValues } from './overview-page.fixtures';

const productDetail = overviewItem({ name: 'Product Detail', kind: 'product', usage: 0, default: true });
const productDetailWide = overviewItem({ name: 'Product Detail Wide', kind: 'product', usage: 68, assignedCount: 68 });

const EDITOR = [
    'experience_studio.viewer',
    'experience_studio.editor',
];
const DEFAULT_CHANGER = [
    ...EDITOR,
    'system.system_config',
];

const DEFAULT = '[data-detail="default"]';
const MODAL = '.default-modal';
const MAKE_DEFAULT = '.sw-experience-studio-overview-default-row__make-default';

/** Mounts the Overview, whose details offer to make the selected template the default. */
async function mountWithDefault(query: LocationQuery, privileges: string[] = DEFAULT_CHANGER) {
    const view = await mountOverview({
        items: [
            productDetail,
            productDetailWide,
        ],
        query,
        privileges,
        translate: translateWithValues,
        stubs: {
            // The modal names its template, and its buttons emit what it can emit.
            'sw-experience-studio-overview-default-modal': {
                props: ['item'],
                emits: [
                    'changed',
                    'items-changed',
                    'close',
                ],
                template: `<div class="default-modal" :data-item="item.id">
                    <button type="button" class="modal-changed" @click="$emit('changed')"></button>
                </div>`,
            },
        },
    });

    return {
        ...view,
        makeDefault: () => view.wrapper.find(`.sw-experience-studio-overview-details ${MAKE_DEFAULT}`),
        modal: () => view.wrapper.find(MODAL),
    };
}

/**
 * The merchant makes a template the default from its details, see rules R5 and R12 of
 * specs/content/experience-studio/layout-management.md.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (default)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lets only a merchant who may edit and change the system settings make a template the default', async () => {
        const editor = await mountWithDefault({ selected: 'product-detail-wide' }, EDITOR);

        expect(editor.wrapper.get(DEFAULT).text()).toBe('sw-experience-studio.overview.default.none');
        expect(editor.makeDefault().attributes('aria-disabled')).toBe('true');
        expect(editor.makeDefault().attributes('tooltip-mock-message')).toBe('sw-experience-studio.overview.default.locked');
        editor.wrapper.unmount();
        jest.restoreAllMocks();

        const viewer = await mountWithDefault({ selected: 'product-detail-wide' }, ['experience_studio.viewer']);

        expect(viewer.makeDefault().attributes('aria-disabled')).toBe('true');
        viewer.wrapper.unmount();
        jest.restoreAllMocks();

        const changer = await mountWithDefault({ selected: 'product-detail-wide' });

        expect(changer.makeDefault().attributes('aria-disabled')).toBeUndefined();

        await changer.click(`.sw-experience-studio-overview-details ${MAKE_DEFAULT}`);

        expect(changer.modal().attributes('data-item')).toBe('product-detail-wide');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the new default after the merchant confirms', async () => {
        const view = await mountWithDefault({ selected: 'product-detail-wide' });
        await view.click(`.sw-experience-studio-overview-details ${MAKE_DEFAULT}`);

        view.server.items = [
            { ...productDetail, default: false, unused: true },
            { ...productDetailWide, default: true },
        ];
        await view.click('.modal-changed');

        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(2);
        expect(view.modal().exists()).toBe(false);
        expect(view.wrapper.get(DEFAULT).text()).toBe('sw-experience-studio.overview.default.all');
        expect(view.makeDefault().exists()).toBe(false);
    });
});

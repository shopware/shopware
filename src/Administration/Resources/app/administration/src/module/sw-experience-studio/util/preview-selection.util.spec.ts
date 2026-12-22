import type CriteriaType from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import {
    getPreviewLanguageOptions,
    loadPreviewLanguageContext,
    resolvePreviewEntityId,
    resolvePreviewSalesChannel,
} from './preview-selection.util';

/**
 * @sw-package discovery
 */

type FakeLanguage = { id: string; name: string; active: boolean; parentId?: string };
type FakeChannel = { id: string; languageId: string; languages: FakeLanguage[] };

const english = { id: 'english', name: 'English', active: true };
const deutsch = { id: 'deutsch', name: 'Deutsch', active: true };

function idFilter(criteria: CriteriaType): string | null {
    const filter = criteria.filters.find((item) => (item as { field?: string }).field === 'id') as
        | { value: string }
        | undefined;

    return filter?.value ?? null;
}

function channelRepository(channels: FakeChannel[]) {
    return {
        search: jest.fn((criteria: CriteriaType) => {
            const id = idFilter(criteria);
            const matching = channels.filter((channel) => !id || channel.id === id);

            return Promise.resolve(Object.assign([...matching], { first: () => matching[0] ?? null }));
        }),
        get: jest.fn((id: string) => Promise.resolve(channels.find((channel) => channel.id === id) ?? null)),
    } as unknown as Repository<'sales_channel'>;
}

function entityRepository(ids: string[]) {
    return {
        searchIds: (criteria: CriteriaType) => Promise.resolve({ data: ids.filter((id) => criteria.ids.includes(id)) }),
        search: () => {
            const items = ids.map((id) => ({ id }));

            return Promise.resolve(Object.assign(items, { first: () => items[0] ?? null }));
        },
    } as unknown as Repository<keyof EntitySchema.EntityKeys>;
}

const storefront: FakeChannel = { id: 'storefront', languageId: 'english', languages: [english, deutsch] };

describe('module/sw-experience-studio/util/preview-selection.util', () => {
    /** @characterization */
    it('offers the active languages of a sales channel and starts with its default language', async () => {
        const repository = channelRepository([
            {
                id: 'storefront-ch',
                languageId: 'english',
                languages: [
                    { ...english, active: false },
                    { ...deutsch, parentId: 'english' },
                ],
            },
        ]);

        expect(await loadPreviewLanguageContext(repository, 'storefront-ch')).toEqual({
            salesChannelId: 'storefront-ch',
            defaultLanguageId: 'deutsch',
            languageIds: ['deutsch'],
            languageNames: { deutsch: 'Deutsch' },
            // The parent may be a language the sales channel does not offer: the storefront still inherits from it.
            languageParentIds: { deutsch: 'english' },
        });
        expect(await loadPreviewLanguageContext(repository, null)).toBeNull();
    });

    /** @characterization */
    it('offers the languages of a language context in the order of their names', () => {
        const options = getPreviewLanguageOptions({
            salesChannelId: 'storefront',
            defaultLanguageId: 'english',
            languageIds: ['english', 'deutsch', 'unnamed'],
            languageNames: { english: 'English', deutsch: 'Deutsch' },
            languageParentIds: {},
        });

        expect(options).toEqual([
            { value: 'deutsch', label: 'Deutsch' },
            { value: 'english', label: 'English' },
            { value: 'unnamed', label: 'unnamed' },
        ]);
        expect(getPreviewLanguageOptions(null)).toEqual([]);
    });

    /** @characterization */
    it('keeps a requested sales channel with a Storefront and an active language', async () => {
        const result = await resolvePreviewSalesChannel(channelRepository([storefront]), 'storefront');

        expect(result).toEqual(expect.objectContaining({ salesChannelId: 'storefront', missingSalesChannel: false }));
        expect(result.languageContext?.languageIds).toEqual(['english', 'deutsch']);
    });

    /** @characterization */
    it.each([
        { case: 'was deleted', channels: [storefront] },
        {
            case: 'has no active language',
            channels: [
                storefront,
                { id: 'storefront-ch', languageId: 'deutsch', languages: [{ ...deutsch, active: false }] },
            ],
        },
    ])('falls back to the first sales channel with a Storefront when the requested one $case', async ({ channels }) => {
        const result = await resolvePreviewSalesChannel(channelRepository(channels), 'storefront-ch');

        expect(result).toEqual(expect.objectContaining({ salesChannelId: 'storefront', missingSalesChannel: true }));
        expect(result.languageContext?.salesChannelId).toBe('storefront');
    });

    /** @characterization */
    it('keeps the only sales channel with a Storefront even without an active language', async () => {
        const channels = [{ id: 'storefront', languageId: 'english', languages: [{ ...english, active: false }] }];

        expect(await resolvePreviewSalesChannel(channelRepository(channels), 'storefront')).toEqual({
            salesChannelId: 'storefront',
            languageContext: null,
            missingSalesChannel: true,
        });
    });

    /** @characterization */
    it('keeps an existing preview entity and falls back to the first one otherwise', async () => {
        const repository = entityRepository(['summer-shoes', 'winter-boots']);

        expect(await resolvePreviewEntityId(repository, 'winter-boots')).toEqual({
            entityId: 'winter-boots',
            missingEntity: false,
        });
        expect(await resolvePreviewEntityId(repository, 'deleted')).toEqual({
            entityId: 'summer-shoes',
            missingEntity: true,
        });
        expect(await resolvePreviewEntityId(repository, null)).toEqual({ entityId: 'summer-shoes', missingEntity: false });
        expect(await resolvePreviewEntityId(entityRepository([]), null)).toEqual({ entityId: null, missingEntity: false });
    });
});

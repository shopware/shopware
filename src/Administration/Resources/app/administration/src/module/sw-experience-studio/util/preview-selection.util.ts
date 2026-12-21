import type CriteriaType from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import { getStorefrontSalesChannelCriteria } from './sales-channel-criteria.util';

// The fallbacks of the preview selections that a frame of the Experience Studio and the preview tab share,
// so a saved or linked selection that can no longer be used falls back the same way in both.

const { Criteria } = Shopware.Data;

/**
 * The active languages of a sales channel, and the one a preview starts with.
 *
 * @private
 * @sw-package discovery
 */
export type PreviewLanguageContext = {
    salesChannelId: string;
    defaultLanguageId: string;
    languageIds: string[];
    languageNames: Record<string, string>;
    /** May name a language outside `languageIds`: the storefront inherits from an unassigned or inactive parent too. */
    languageParentIds: Record<string, string | null>;
};

/**
 * @private
 * @sw-package discovery
 */
export type PreviewSalesChannel = {
    salesChannelId: string | null;
    languageContext: PreviewLanguageContext | null;
    /** The requested sales channel was deleted, has no Storefront or has no active language. */
    missingSalesChannel: boolean;
};

/**
 * The active languages of a sales channel, or `null` when the sales channel does not exist or has no active
 * language. The default language of the sales channel comes first when it is active, otherwise its first active one.
 *
 * @private
 * @sw-package discovery
 */
export async function loadPreviewLanguageContext(
    salesChannelRepository: Repository<'sales_channel'>,
    salesChannelId: string | null,
): Promise<PreviewLanguageContext | null> {
    if (!salesChannelId) {
        return null;
    }

    const criteria = new Criteria(1, 1);
    criteria.addAssociation('languages');
    const salesChannel = await salesChannelRepository.get(
        salesChannelId as EntityKey<'sales_channel'>,
        Shopware.Context.api,
        criteria,
    );
    const languages = salesChannel?.languages?.filter((language) => language.active) ?? [];
    const defaultLanguage = languages.find((language) => language.id === salesChannel?.languageId) ?? languages[0];

    if (!defaultLanguage) {
        return null;
    }

    return {
        salesChannelId,
        defaultLanguageId: defaultLanguage.id,
        languageIds: languages.map((language) => language.id),
        languageNames: Object.fromEntries(languages.map((language) => [language.id, language.name] as const)),
        languageParentIds: Object.fromEntries(
            languages.map((language) => [language.id, language.parentId ?? null] as const),
        ),
    };
}

/**
 * The languages a preview offers for its language context, in the order of their names.
 *
 * @private
 * @sw-package discovery
 */
export function getPreviewLanguageOptions(context: PreviewLanguageContext | null): Array<{ value: string; label: string }> {
    if (!context) {
        return [];
    }

    return context.languageIds
        .map((value) => ({ value, label: context.languageNames[value] ?? value }))
        .sort((first, second) => first.label.localeCompare(second.label));
}

async function findStorefrontSalesChannel(
    salesChannelRepository: Repository<'sales_channel'>,
    requestedId: string | null,
    defaultCriteria: CriteriaType,
): Promise<{ salesChannelId: string | null; missingReference: boolean }> {
    if (requestedId) {
        const criteria = getStorefrontSalesChannelCriteria(1);
        criteria.addFilter(Criteria.equals('id', requestedId));
        const requested = await salesChannelRepository.search(criteria, Shopware.Context.api);

        if (requested.length) {
            return { salesChannelId: requestedId, missingReference: false };
        }
    }

    const channels = await salesChannelRepository.search(defaultCriteria, Shopware.Context.api);

    return { salesChannelId: channels.first()?.id ?? null, missingReference: !!requestedId };
}

/**
 * Keeps the requested sales channel when it has a Storefront and an active language. Otherwise the preview falls
 * back to the first sales channel with a Storefront, as without a requested one.
 *
 * @param defaultCriteria finds the sales channel to fall back to; it must not be changed
 * @private
 * @sw-package discovery
 */
export async function resolvePreviewSalesChannel(
    salesChannelRepository: Repository<'sales_channel'>,
    requestedId: string | null,
    defaultCriteria: CriteriaType = getStorefrontSalesChannelCriteria(1),
): Promise<PreviewSalesChannel> {
    const resolved = await findStorefrontSalesChannel(salesChannelRepository, requestedId, defaultCriteria);
    const languageContext = await loadPreviewLanguageContext(salesChannelRepository, resolved.salesChannelId);

    if (!resolved.salesChannelId || languageContext) {
        return {
            salesChannelId: resolved.salesChannelId,
            languageContext,
            missingSalesChannel: resolved.missingReference,
        };
    }

    const fallback = await findStorefrontSalesChannel(salesChannelRepository, null, defaultCriteria);

    if (!fallback.salesChannelId || fallback.salesChannelId === resolved.salesChannelId) {
        return { salesChannelId: resolved.salesChannelId, languageContext: null, missingSalesChannel: true };
    }

    return {
        salesChannelId: fallback.salesChannelId,
        languageContext: await loadPreviewLanguageContext(salesChannelRepository, fallback.salesChannelId),
        missingSalesChannel: true,
    };
}

/**
 * Keeps the requested preview entity while it exists. Otherwise the preview falls back to the first entity of
 * the repository's type, or to none when there is no entity of that type.
 *
 * @private
 * @sw-package discovery
 */
export async function resolvePreviewEntityId(
    entityRepository: Pick<Repository<keyof EntitySchema.EntityKeys>, 'search' | 'searchIds'>,
    requestedId: string | null | undefined,
): Promise<{ entityId: string | null; missingEntity: boolean }> {
    if (requestedId) {
        const criteria = new Criteria(1, 1);
        criteria.setIds([requestedId]);
        const found = await entityRepository.searchIds(criteria, Shopware.Context.api);

        if (found.data.includes(requestedId)) {
            return { entityId: requestedId, missingEntity: false };
        }
    }

    const first = await entityRepository.search(new Criteria(1, 1), Shopware.Context.api);

    return { entityId: first.first()?.id ?? null, missingEntity: !!requestedId };
}

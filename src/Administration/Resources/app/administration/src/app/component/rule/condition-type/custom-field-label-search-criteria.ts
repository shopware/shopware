import Criteria from 'src/core/data/criteria.data';
import { searchRankingPoint } from 'src/app/service/search-ranking.service';

const { MIDDLE_SEARCH_RANKING } = searchRankingPoint as { MIDDLE_SEARCH_RANKING: number };

/**
 * @sw-package fundamentals@after-sales
 *
 * @private
 * @description Criteria for custom field selects that also finds custom fields by their label in the given locales.
 * The label queries are derived from the term on every request, because the entity select sets and resets the term itself.
 */
export default class CustomFieldLabelSearchCriteria extends Criteria {
    private readonly labelLocales: string[];

    constructor(page: number, limit: number, labelLocales: string[]) {
        super(page, limit);

        this.labelLocales = [...new Set(labelLocales.filter(Boolean))];
    }

    parse(): ReturnType<Criteria['parse']> {
        const params = super.parse();
        const term = this.term?.trim();

        if (!term) {
            return params;
        }

        const labelQueries = this.labelLocales.map((locale) => ({
            score: MIDDLE_SEARCH_RANKING,
            query: Criteria.contains(`config.label.${locale}`, term),
        }));

        return {
            ...params,
            query: [
                ...(params.query ?? []),
                ...labelQueries,
            ],
        };
    }
}

/**
 * @sw-package fundamentals@after-sales
 */
import Criteria from 'src/core/data/criteria.data';
import CustomFieldLabelSearchCriteria from './custom-field-label-search-criteria';

const labelQuery = (locale: string, term: string) => ({
    score: 250,
    query: Criteria.contains(`config.label.${locale}`, term),
});

/**
 * Custom fields could only be found by their technical name, not by the label merchants see.
 * @regression
 * @see https://github.com/shopware/shopware/issues/23792
 */
describe('src/app/component/rule/condition-type/custom-field-label-search-criteria', () => {
    /** @regression */
    it('should search the label in every locale for the term', () => {
        const criteria = new CustomFieldLabelSearchCriteria(1, 25, [
            'de-DE',
            'en-GB',
        ]).setTerm('Loyalty tier');

        expect(criteria.parse()).toEqual(
            expect.objectContaining({
                term: 'Loyalty tier',
                query: [
                    labelQuery('de-DE', 'Loyalty tier'),
                    labelQuery('en-GB', 'Loyalty tier'),
                ],
            }),
        );
    });

    /** @characterization */
    it('should not search labels without a term', () => {
        const criteria = new CustomFieldLabelSearchCriteria(1, 25, ['en-GB']);

        expect(criteria.parse().query).toBeUndefined();
        expect(criteria.setTerm('').parse().query).toBeUndefined();
        expect(criteria.setTerm('   ').parse().query).toBeUndefined();
    });

    /** @characterization */
    it('should drop the label queries when the term is reset', () => {
        const criteria = new CustomFieldLabelSearchCriteria(1, 25, ['en-GB']).setTerm('Loyalty');
        const copy = Criteria.fromCriteria(criteria).setTerm(null as unknown as string);

        expect(criteria.parse().query).toEqual([labelQuery('en-GB', 'Loyalty')]);
        expect(copy.parse().query).toBeUndefined();
    });

    /** @characterization */
    it('should search each locale once and keep existing queries', () => {
        const criteria = new CustomFieldLabelSearchCriteria(1, 25, [
            'en-GB',
            'en-GB',
            '',
        ])
            .addQuery(Criteria.equals('name', 'loyalty'), 500)
            .setTerm(' Loyalty ');

        expect(criteria.parse().query).toEqual([
            { score: 500, query: Criteria.equals('name', 'loyalty') },
            labelQuery('en-GB', 'Loyalty'),
        ]);
    });
});

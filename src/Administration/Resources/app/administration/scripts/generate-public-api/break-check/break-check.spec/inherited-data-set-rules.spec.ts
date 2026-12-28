/**
 * @sw-package framework
 *
 * What the break check reports for a data set that an extend child publishes with the code of its parent.
 */
import type { ExampleSources } from '../../testing/example-components';
import { check, methods, summary } from './sources';

const PUBLISHED = methods(
    "createdComponent() {\nShopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });\n}",
).options;

const WITHOUT_DATA_SET = methods('createdComponent() {\n}').options;

function withTile(cardOptions: string | undefined, tileOptions = ''): ExampleSources {
    return { card: '', tile: '', cardOptions, tileOptions };
}

describe('scripts/generate-public-api/break-check/break-check data sets of an extend child', () => {
    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports a data set that the parent drops once, with the child that publishes it too', () => {
        expect(check(withTile(PUBLISHED), withTile(WITHOUT_DATA_SET))).toMatchObject([
            {
                rule: 'dataset_missing',
                element: 'component:sw-example-card/dataset:sw-example-card__item',
                alsoAffects: ['sw-example-tile'],
            },
        ]);
    });

    /**
     * The page of the child stops publishing the data set, while the page of the parent still does.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports a data set that the child drops when it replaces the method that publishes it', () => {
        const replaced = methods('createdComponent() {\nthis.load();\n}').options;

        expect(summary(check(withTile(PUBLISHED), withTile(PUBLISHED, replaced)))).toEqual([
            'Break  dataset_missing  sw-example-tile/dataset:sw-example-card__item  current, major',
        ]);
    });

    it('reports nothing when the child replaces the method that publishes a data set and calls it with $super', () => {
        const calling = methods("createdComponent() {\nthis.$super('createdComponent');\nthis.load();\n}").options;

        expect(check(withTile(PUBLISHED), withTile(PUBLISHED, calling))).toEqual([]);
    });
});

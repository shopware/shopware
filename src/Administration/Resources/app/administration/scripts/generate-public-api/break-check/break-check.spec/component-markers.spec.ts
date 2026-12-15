/**
 * @sw-package framework
 *
 * A component that goes away takes the position identifiers and data sets it offered with it. A `@deprecated`
 * marker of the component as a whole announces that, as the marker of a service does for its members.
 */
import { componentsTree, MAJOR, OPTIONS, treeOf } from '../../testing/example-components';
import type { Card, Components } from '../../testing/example-components';
import { buildModel } from '../../read/build-model';
import { snapshotOf } from '../../snapshot/snapshot';
import { classifyChanges } from '../break-check';
import { checkComponents, summary, template } from './sources';

const OFFERING: Card = template('<mt-card position-identifier="sw-example"></mt-card>');

function markedAtExport(marker: string): Card {
    return { ...OFFERING, preamble: `/** ${marker} */` };
}

const REGISTRY = 'src/module/sw-example/index.js';

const CARD = 'src/module/sw-example/component/sw-example-card';

/** The card after its migration to a `.vue` file, which the old index file re-exports. */
function behindShim(marker: string): Record<string, string> {
    return {
        [REGISTRY]: "Shopware.Component.register('sw-example-card', () => import('./component/sw-example-card'));",
        [`${CARD}/index.js`]: `/** ${marker} */\nexport { default } from './sw-example-card.vue';`,
        [`${CARD}/sw-example-card.vue`]: '<template><mt-card position-identifier="sw-example"></mt-card></template>',
    };
}

function removed(card: Card & Pick<Components[string], 'registeredBy'>): string[] {
    return summary(checkComponents({ 'sw-example-card': card, 'sw-example-panel': {} }, { 'sw-example-panel': {} }));
}

describe('scripts/generate-public-api/break-check/break-check markers of a component', () => {
    /** @characterization */
    it('allows what a removed component offered when the comment at its export default announces the removal', () => {
        expect(removed(markedAtExport('@deprecated tag:v6.7.0 - Will be removed.'))).toEqual([
            'Allowed  deprecated_removal  sw-example-card/position:sw-example  current, major',
        ]);
    });

    /** @characterization */
    it('allows the same when the comment above the registration announces it', () => {
        const card = {
            ...OFFERING,
            registeredBy: (call: string) => `/** @deprecated tag:v6.7.0 - Will be removed. */\n${call}`,
        };

        expect(removed(card)).toEqual(['Allowed  deprecated_removal  sw-example-card/position:sw-example  current, major']);
    });

    /** @characterization */
    it('allows the same when the comment above the re-export of a .vue file announces it', () => {
        const before = treeOf(behindShim('@deprecated tag:v6.7.0 - Will be removed.'));
        const after = treeOf({ [REGISTRY]: '' });

        expect(summary(classifyChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS)))).toEqual([
            'Allowed  deprecated_removal  sw-example-card/position:sw-example  current, major',
        ]);
    });

    /** @characterization */
    it('keeps it a break when the marker names the major after the next one', () => {
        expect(removed(markedAtExport('@deprecated tag:v6.9.0 - Will be removed.'))).toEqual([
            'Break  position_missing  sw-example-card/position:sw-example  current, major',
        ]);
    });

    /** @characterization */
    it('keeps it a break when the marker is a @bc-change', () => {
        expect(removed(markedAtExport('@bc-change BecomesPrivate version:v6.8.0'))).toEqual([
            'Break  position_missing  sw-example-card/position:sw-example  current, major',
        ]);
    });

    /** @characterization */
    it('keeps it a break without a marker', () => {
        expect(removed(OFFERING)).toEqual(['Break  position_missing  sw-example-card/position:sw-example  current, major']);
    });

    /** @characterization */
    it('allows a component marked for the next major to stop registering in the major state', () => {
        const card = markedAtExport('@deprecated tag:v6.8.0 - Will be removed.');
        const after = { 'sw-example-card': { ...card, registeredBy: (call: string) => `if (!${MAJOR}) {\n${call}\n}` } };

        expect(summary(checkComponents({ 'sw-example-card': card }, after))).toEqual([
            'Allowed  deprecated_removal  sw-example-card/position:sw-example  major',
        ]);
    });

    /** @characterization */
    it('shows the marker on the component line of the report', () => {
        const { files } = snapshotOf(
            componentsTree({ 'sw-example-card': markedAtExport('@deprecated tag:v6.8.0 - Will be removed.') }),
            OPTIONS,
        );

        expect(files['module/sw-example/component/sw-example-card.api.md']).toContain(
            'component sw-example-card  public  js  [deprecated tag:v6.8.0]\n',
        );
    });

    /** @characterization */
    it('shows the marker above the re-export of a .vue file on the component line of the report', () => {
        const { files } = snapshotOf(treeOf(behindShim('@deprecated tag:v6.8.0 - Will be removed.')), OPTIONS);

        expect(files['module/sw-example/component/sw-example-card.api.md']).toContain(
            'component sw-example-card  public  vue  [deprecated tag:v6.8.0]\n',
        );
    });

    /** @characterization */
    it('shows a @bc-change marker on the component line of the report', () => {
        const { files } = snapshotOf(
            componentsTree({ 'sw-example-card': markedAtExport('@bc-change BecomesPrivate version:v6.8.0') }),
            OPTIONS,
        );

        expect(files['module/sw-example/component/sw-example-card.api.md']).toContain(
            'component sw-example-card  public  js  [bc-change BecomesPrivate v6.8.0]\n',
        );
    });
});

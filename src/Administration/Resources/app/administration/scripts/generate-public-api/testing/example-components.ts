/**
 * @sw-package framework
 *
 * Small source trees for the specs: the component `sw-example-card`, given by its templates or by the parts of
 * its script, on demand `sw-example-tile` that extends it, or any components beside each other.
 */
import { sourceTreeOf } from '../source/source-tree';
import type { SourceTree } from '../source/source-tree';

/** @private */
export const OPTIONS = { majorFlags: ['v6.8.0.0'] };

/** @private */
export const MAJOR = "feature.isActive('v6.8.0.0')";

const REGISTRY = 'src/module/sw-example/index.js';

const FOLDER = 'src/module/sw-example/component';

function registrationOf(name: string): string {
    return `Shopware.Component.register('${name}', () => import('./component/${name}'));`;
}

/** @private */
export const CARD_FILE = `${FOLDER}/sw-example-card/sw-example-card.html.twig`;

/**
 * @private
 *
 * The templates of the card and of the tile. Without `tile` only the card is registered. `cardOptions` and
 * `tileOptions` are the rest of the options objects besides the template.
 */
export interface ExampleSources {
    card: string;
    tile?: string;
    privateCard?: boolean;
    cardOptions?: string;
    tileOptions?: string;
}

/** @private */
export function treeOf(files: Record<string, string>): SourceTree {
    return sourceTreeOf(Object.keys(files), (file) => files[file]);
}

/**
 * @private
 *
 * What a component is made of. `options` is the body of its options object, `script` the whole file instead,
 * `preamble` what stands before the export, and `template` its Twig template. `sfc` is the content of a `.vue`
 * file that the index file re-exports instead, as after the SFC migration.
 */
export interface Card {
    options?: string;
    script?: string;
    preamble?: string;
    template?: string;
    sfc?: string;
    extension?: 'js' | 'ts';
}

function componentFiles(
    name: string,
    { options = '', script, preamble = '', template = '', sfc, extension = 'js' }: Card,
): Record<string, string> {
    const index = `${FOLDER}/${name}/index.${extension}`;

    if (sfc !== undefined) {
        return {
            [index]: script ?? [preamble, `export { default } from './${name}.vue';`].join('\n'),
            [`${FOLDER}/${name}/${name}.vue`]: sfc,
        };
    }

    return {
        [index]:
            script ??
            [
                `import template from './${name}.html.twig';`,
                preamble,
                `export default { template, ${options} };`,
            ].join('\n'),
        [`${FOLDER}/${name}/${name}.html.twig`]: template,
    };
}

/** @private */
export function exampleTree({ card, tile, privateCard, cardOptions, tileOptions }: ExampleSources): SourceTree {
    return treeOf({
        [REGISTRY]: [
            registrationOf('sw-example-card'),
            ...(tile === undefined
                ? []
                : [
                      "Shopware.Component.extend('sw-example-tile', 'sw-example-card', () => import('./component/sw-example-tile'));",
                  ]),
        ].join('\n'),
        ...componentFiles('sw-example-card', {
            template: card,
            options: cardOptions,
            preamble: privateCard ? '\n/** @private */' : '',
        }),
        ...(tile === undefined ? {} : componentFiles('sw-example-tile', { template: tile, options: tileOptions })),
    });
}

/**
 * @private
 *
 * Components that do not extend each other, by their names. `registeredBy` wraps the call that registers the
 * component, for example in a feature check.
 */
export type Components = Record<string, Card & { registeredBy?: (call: string) => string }>;

/** @private */
export function componentsTree(components: Components): SourceTree {
    const registrations = Object.entries(components).map(([name, { registeredBy = (call: string) => call }]) =>
        registeredBy(registrationOf(name)),
    );
    const files = Object.entries(components).flatMap(([name, card]) => Object.entries(componentFiles(name, card)));

    return treeOf({ [REGISTRY]: registrations.join('\n'), ...Object.fromEntries(files) });
}

/** @private */
export function cardTree(card: Card): SourceTree {
    return componentsTree({ 'sw-example-card': card });
}

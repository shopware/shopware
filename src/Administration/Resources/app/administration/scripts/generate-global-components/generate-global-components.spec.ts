/**
 * @sw-package framework
 *
 * `src/global-components.d.ts` is checked in, so a component without a type fails here instead of showing up as an
 * unknown component in the template that uses it.
 */
import fs from 'node:fs';
import path from 'node:path';
import ts from 'typescript';
import { sourceTreeOf } from '../generate-public-api/source/source-tree';
import { readGlobalNames } from './global-names';
import { DECLARATIONS_FILE, generateDeclarations } from './index';
import { REGENERATE_COMMAND, renderDeclarations } from './render-declarations';

const ADAPTER = `
import MtButton from '@shopware-ag/meteor-component-library/dist/esm/MtButton';
import { MtDropdownMenuRoot } from '@shopware-ag/meteor-component-library';

const meteorComponents = { MtButton, MtDropdownMenuRoot } as const;
const lazyMeteorComponents = {
    MtDataTable: () => import('@shopware-ag/meteor-component-library/dist/esm/MtDataTable'),
};
`;

const FILES: Record<string, string> = {
    'src/app/adapter/view/vue.adapter.ts': ADAPTER,
    'src/app/component/index.ts': `
        Shopware.Component.register('sw-twig', () => import('./sw-twig/index'));
        Shopware.Component.register('sw-single-file', () => import('./sw-single-file.vue'));
        Shopware.Component.register('sw-migrated', () => import('./sw-migrated/index'));
        Shopware.Component.extend('sw-child', 'sw-twig', () => import('./sw-single-file.vue'));
        Shopware.Component.register('mt-button', () => import('./sw-twig/index'));
    `,
    'src/app/component/sw-twig/index.ts': "import template from './sw-twig.html.twig'; export default { template };",
    'src/app/component/sw-twig/sw-twig.html.twig': '<div></div>',
    'src/app/component/sw-single-file.vue': '<template><div></div></template>',
    'src/app/component/sw-migrated/index.ts': "export { default } from './sw-migrated.vue';",
    'src/app/component/sw-migrated/sw-migrated.vue': '<template><div></div></template>',
    'src/app/directive/tooltip.directive.ts': "Shopware.Directive.register('tooltip', {});",
};

/** The directives with a value type in `src/template-types.d.ts`. The type check skips the errors of `.d.ts` files. */
function typedDirectives(): string[] {
    const file = path.join(path.dirname(DECLARATIONS_FILE), 'template-types.d.ts');
    const source = ts.createSourceFile(file, fs.readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true);

    return source.statements
        .filter(ts.isInterfaceDeclaration)
        .filter(({ name }) => name.text === 'DirectiveValues')
        .flatMap(({ members }) => members.map(({ name }) => (name as ts.Identifier | ts.StringLiteral).text));
}

function namesOf(files: Record<string, string>) {
    return readGlobalNames(
        sourceTreeOf(Object.keys(files), (file) => files[file]),
        { majorFlags: ['v6.8.0.0'] },
    );
}

function typeOf(name: string, files = FILES) {
    return namesOf(files).components.find((component) => component.name === name)?.type;
}

describe('scripts/generate-global-components', () => {
    /** @characterization */
    it('has checked-in types that match the Administration sources', () => {
        expect(
            fs.readFileSync(DECLARATIONS_FILE, 'utf8') === generateDeclarations(),
            `src/global-components.d.ts is stale. Run \`${REGENERATE_COMMAND}\` and commit the result.`,
        ).toBe(true);
    });

    /** @characterization */
    it('has a value type for every directive in `DirectiveValues`', () => {
        const directives = [...generateDeclarations().matchAll(/GlobalDirective<'([^']+)'>/g)].map(([, name]) => name);

        expect(typedDirectives().sort()).toEqual(directives.sort());
    });

    /** @characterization */
    it('gives single-file components the type of their file', () => {
        expect(typeOf('sw-single-file')).toEqual({ module: 'src/app/component/sw-single-file.vue', name: 'default' });
        expect(typeOf('sw-migrated')).toEqual({
            module: 'src/app/component/sw-migrated/sw-migrated.vue',
            name: 'default',
        });
    });

    /** @characterization */
    it('has no real type for Twig components and extended components', () => {
        expect(typeOf('sw-twig')).toBeNull();
        expect(typeOf('sw-child')).toBeNull();
    });

    /** @characterization */
    it('takes the Meteor components from the Vue adapter, which wins over a registration of the same name', () => {
        expect(typeOf('mt-button')).toEqual({
            module: '@shopware-ag/meteor-component-library/dist/esm/MtButton',
            name: 'default',
        });
        expect(typeOf('mt-dropdown-menu-root')).toEqual({
            module: '@shopware-ag/meteor-component-library',
            name: 'MtDropdownMenuRoot',
        });
        expect(typeOf('mt-data-table')).toEqual({
            module: '@shopware-ag/meteor-component-library/dist/esm/MtDataTable',
            name: 'default',
        });
    });

    /** @characterization */
    it('fails when the Vue adapter no longer lists the Meteor components where it looks for them', () => {
        const files = { ...FILES, 'src/app/adapter/view/vue.adapter.ts': 'const components = {};' };

        expect(() => namesOf(files)).toThrow('no object literal meteorComponents');
    });

    /** @characterization */
    it('renders components by tag and directives by the variable Vue looks up', () => {
        const declarations = renderDeclarations({
            components: [
                { name: 'sw-block', type: null },
                { name: 'sw-single-file', type: { module: 'src/app/component/sw-single-file.vue', name: 'default' } },
                { name: 'sw-twig', type: null },
            ],
            directives: ['click-outside'],
        });

        expect(declarations).toContain("'sw-block': SwBlock;");
        expect(declarations).toContain(
            "'sw-single-file': (typeof import('./app/component/sw-single-file.vue'))['default'];",
        );
        expect(declarations).toContain("'sw-twig': TwigComponent;");
        expect(declarations).toContain("vClickOutside: GlobalDirective<'click-outside'>;");
    });

    /** @characterization */
    it('fails when a component with a hand-written type is gone', () => {
        expect(() => renderDeclarations({ components: [], directives: [] })).toThrow('sw-block');
    });
});

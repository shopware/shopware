/**
 * @sw-package framework
 *
 * Acceptance spec of the opt-in `vuex-migration` codemod next to `vuex-state`: a plugin with a Vuex module of its own
 * and a call into a former core module, upgraded with a real `--write` run. The rule specs in
 * `eslint-rules/deprecation-rules/migrate-vuex-state.spec` pin the exact output.
 */

import path from 'path';
import { upgradeExtensions } from '../upgrade';
import type { ExtensionUpgrade } from '../upgrade';
import { cleanupTempProject, writeFile } from '../test-helpers';
import { PLUGIN, SOURCE, commitAll, createUpgradeProject, readSource } from './fixtures';

jest.setTimeout(120_000);

const text = (...rows: string[]) => `${rows.join('\n')}\n`;

const FILES: Record<string, string> = {
    'vuex/main.js': text(
        "import flowState from './acme-flow.store';",
        '',
        "Shopware.State.registerModule('acmeFlow', flowState);",
    ),
    'vuex/acme-flow.store.js': text(
        'export default {',
        '    namespaced: true,',
        '    state: () => ({ warning: null }),',
        '    mutations: {',
        '        setWarning(state, warning) {',
        '            state.warning = warning;',
        '        },',
        '    },',
        '};',
    ),
    'vuex/acme-panel.js': text(
        'export default {',
        '    computed: {',
        '        flow() {',
        "            return Shopware.State.get('acmeFlow');",
        '        },',
        '    },',
        '',
        '    methods: {',
        '        warn() {',
        "            Shopware.State.commit('acmeFlow/setWarning', 'x');",
        "            Shopware.State.commit('swOrder/setCart', null);",
        '        },',
        '    },',
        '};',
    ),
};

function report(extension: ExtensionUpgrade, id: string) {
    const found = extension.codemods.find((candidate) => candidate.codemod.id === id);

    if (!found) {
        throw new Error(`No report for ${id}`);
    }

    return found;
}

const spots = (extension: ExtensionUpgrade, id: string) =>
    report(extension, id)
        .manual.map(({ file, line }) => `${path.basename(file)}:${line}`)
        .sort();

describe('scripts/extensionTooling/upgrade vuex-migration', () => {
    let projectRoot: string;
    let administrationRoot: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createUpgradeProject('sw-tooling-upgrade-vuex-'));

        Object.entries(FILES).forEach(([file, content]) => writeFile(path.join(projectRoot, SOURCE, file), content));
        commitAll(path.join(projectRoot, PLUGIN));
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    it('explains a blocked module and leaves only the core module call to vuex-state', async () => {
        const [extension] = (
            await upgradeExtensions({ projectRoot, administrationRoot, optIns: ['vuex-migration'], write: true })
        ).extensions;

        expect(extension.errors).toEqual([]);
        expect(report(extension, 'vuex-migration').changes).toBe(4);
        expect(spots(extension, 'vuex-migration')).toEqual(['acme-panel.js:5']);
        expect(spots(extension, 'vuex-state')).toEqual(['acme-panel.js:14']);
        expect(readSource(projectRoot, 'vuex/main.js')).toContain(
            'TODO Codemod(6.8, vuex-migration): acmeFlow stays on Vuex because code reads the whole module state',
        );
        expect(readSource(projectRoot, 'vuex/acme-panel.js')).not.toContain(
            "vuex-state): Shopware.State (Vuex) is removed. Use Shopware.Store.get('acmeFlow')",
        );
    });

    it('leaves every use to vuex-state without the opt-in', async () => {
        const [extension] = (await upgradeExtensions({ projectRoot, administrationRoot, write: true })).extensions;

        expect(report(extension, 'vuex-migration').enabled).toBe(false);
        expect(readSource(projectRoot, 'vuex/main.js')).not.toContain('vuex-migration');
        expect(spots(extension, 'vuex-state')).toEqual([
            'acme-panel.js:12',
            'acme-panel.js:14',
            'acme-panel.js:5',
            'main.js:4',
        ]);
    });
});

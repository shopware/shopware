/**
 * @sw-package framework
 */

const { createProject, text } = require('./project');

const TAG = 'TODO Codemod(6.8, vuex-migration)';
const EXPLAINED = `${TAG}: acmeFlow stays on Vuex because code reads the whole module state instead of one property. Fix this, then run the upgrade again to move acmeFlow to Pinia.`;
const POINTED = `${TAG}: acmeFlow stays on Vuex because code reads the whole module state instead of one property, see src/component/acme-panel/index.js. Once that is fixed, running the upgrade again moves acmeFlow to Pinia`;

const MAIN = ["import flowState from './state/acme-flow.store';", '', 'const { State } = Shopware;', '', "State.registerModule('acmeFlow', flowState);"];
const STORE = [
    'export default {',
    '    namespaced: true,',
    '    state: () => ({ warning: null }),',
    '    mutations: {',
    '        setWarning(state, warning) {',
    '            state.warning = warning;',
    '        },',
    '    },',
    '};',
];
const panel = (read) => [
    'export default {',
    '    computed: {',
    '        flow() {',
    `            return ${read};`,
    '        },',
    '    },',
    '',
    '    methods: {',
    '        warn() {',
    "            Shopware.State.commit('acmeFlow/setWarning', 'x');",
    '        },',
    '    },',
    '};',
];
const BLOCKED_PANEL = panel("Shopware.State.get('acmeFlow')");

describe('vuex-migration comments on a blocked module', () => {
    let project;

    afterEach(() => {
        project?.cleanup();
    });

    it('explains the blocker where it sits and points every other spot of the module to it', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': BLOCKED_PANEL });
        project.run();

        expect(project.read('component/acme-panel/index.js')).toBe(
            text([
                'export default {',
                '    computed: {',
                '        flow() {',
                `            // ${EXPLAINED}`,
                "            return Shopware.State.get('acmeFlow');",
                '        },',
                '    },',
                '',
                '    methods: {',
                '        warn() {',
                `            // ${POINTED} and turns this into Shopware.Store.get('acmeFlow').setWarning('x').`,
                "            Shopware.State.commit('acmeFlow/setWarning', 'x');",
                '        },',
                '    },',
                '};',
            ]),
        );
        expect(project.read('main.js')).toBe(
            text([...MAIN.slice(0, 4), `// ${POINTED} and turns this into Shopware.Store.register({ id: 'acmeFlow', ...flowState }).`, MAIN[4]]),
        );
        expect(project.read('state/acme-flow.store.js')).toBe(text([`// ${POINTED}.`, ...STORE]));
    });

    it('changes nothing on a second run and keeps reporting the blocker', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': BLOCKED_PANEL });
        project.run();

        const second = project.run();

        expect(second.filter(({ changed }) => changed)).toEqual([]);
        expect(second.flatMap(({ file, messages }) => messages.map(({ line, message, fix }) => ({ file, line, message, fix })))).toEqual([
            { file: 'component/acme-panel/index.js', line: 5, message: EXPLAINED.slice(TAG.length + 2), fix: undefined },
        ]);
    });

    it('removes its comments and moves the module once the blocker is fixed', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': BLOCKED_PANEL });
        project.run();
        project.write(
            'component/acme-panel/index.js',
            project.read('component/acme-panel/index.js').replace(`            // ${EXPLAINED}\n`, '').replace("get('acmeFlow');", "get('acmeFlow').warning;"),
        );
        project.run();

        expect(project.read('main.js')).toBe(text([MAIN[0], '', "Shopware.Store.register({ id: 'acmeFlow', ...flowState });"]));
        expect(project.read('state/acme-flow.store.js')).not.toContain(TAG);
        expect(project.read('component/acme-panel/index.js')).toBe(
            text(panel("Shopware.Store.get('acmeFlow').warning").map((line) => line.replace("Shopware.State.commit('acmeFlow/setWarning', 'x')", "Shopware.Store.get('acmeFlow').setWarning('x')"))),
        );
    });

    it('replaces a comment whose blocker changed', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': BLOCKED_PANEL });
        project.run();
        project.write(
            'component/acme-panel/index.js',
            project.read('component/acme-panel/index.js').replace("get('acmeFlow');", "get('acmeFlow')?.warning;"),
        );
        project.run();

        expect(project.read('main.js')).toBe(
            text([
                ...MAIN.slice(0, 4),
                `// ${TAG}: acmeFlow stays on Vuex because code reads the module with optional chaining, see src/component/acme-panel/index.js. Once that is fixed, running the upgrade again moves acmeFlow to Pinia and turns this into Shopware.Store.register({ id: 'acmeFlow', ...flowState }).`,
                MAIN[4],
            ]),
        );
        expect(project.read('component/acme-panel/index.js').match(/TODO Codemod/g)).toHaveLength(2);
    });

    it('writes a template comment above a template that reads the module through $store', () => {
        project = createProject({
            'main.js': MAIN,
            'state/acme-flow.store.js': STORE,
            'component/acme-panel/acme-panel.html.twig': ['{% block acme_panel %}', '    <div :title="$store.state.acmeFlow.warning">', '        {{ $store.state.acmeFlow.warning }}', '    </div>', '{% endblock %}'],
        });
        project.run();

        const comment = `{# ${TAG}: acmeFlow stays on Vuex because a template uses it. Fix this, then run the upgrade again to move acmeFlow to Pinia. #}`;

        expect(project.read('component/acme-panel/acme-panel.html.twig')).toBe(
            text([
                '{% block acme_panel %}',
                `    ${comment}`,
                '    <div :title="$store.state.acmeFlow.warning">',
                `        ${comment}`,
                '        {{ $store.state.acmeFlow.warning }}',
                '    </div>',
                '{% endblock %}',
            ]),
        );
    });

    it('explains a blocker of every module once, naming them all', () => {
        project = createProject({
            'main.js': [...MAIN, "State.registerModule('acmeOther', { namespaced: true });"],
            'state/acme-flow.store.js': STORE,
            'component/acme-panel/index.js': ['Shopware.State.watch(() => null, () => {});'],
        });
        project.run();

        expect(project.read('component/acme-panel/index.js')).toBe(
            text([
                `// ${TAG}: The Vuex modules acmeFlow and acmeOther stay on Vuex because watch() reaches the whole Vuex store, so the codemod cannot tell which modules it touches. Fix this, then run the upgrade again to move them to Pinia.`,
                'Shopware.State.watch(() => null, () => {});',
            ]),
        );
    });

    it('changes nothing without source folders or without a module of the extension', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': BLOCKED_PANEL });

        expect(project.run({ sourceDirectories: [] }).filter(({ changed }) => changed)).toEqual([]);

        project.write('main.js', ["Shopware.State.commit('swOrder/setCart', null);"]);

        expect(project.run().filter(({ changed }) => changed)).toEqual([]);
    });

    it('leaves the modules it handles out of vuex-state, which still marks the core modules', () => {
        project = createProject({
            'main.js': MAIN,
            'state/acme-flow.store.js': STORE,
            'component/acme-panel/index.js': [...BLOCKED_PANEL, "Shopware.State.commit('swOrder/setCart', null);"],
        });
        project.run({ withState: true });

        const panelText = project.read('component/acme-panel/index.js');

        expect(panelText.match(/TODO Codemod\(6\.8, vuex-state\)/g)).toHaveLength(1);
        expect(panelText).toContain("vuex-state): Shopware.State (Vuex) is removed. Pinia has no mutations: call an action or assign the state on Shopware.Store.get('swOrder').\nShopware.State.commit('swOrder/setCart', null);");
        expect(project.read('main.js')).not.toContain('vuex-state');
    });
});

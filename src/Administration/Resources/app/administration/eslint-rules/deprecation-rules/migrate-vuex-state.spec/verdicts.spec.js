/**
 * @sw-package framework
 */

const path = require('path');
const { getVuexIndex } = require('../upgrade-helpers/vuex-index');
const { createProject } = require('./project');

const MAIN = ["import flowState from './state/acme-flow.store';", '', "Shopware.State.registerModule('acmeFlow', flowState);"];
const STORE = [
    'export default {',
    '    namespaced: true,',
    '',
    '    state() {',
    '        return { warning: null, count: 0 };',
    '    },',
    '',
    '    mutations: {',
    '        setWarning(state, warning) {',
    '            state.warning = warning;',
    '        },',
    '    },',
    '',
    '    actions: {',
    '        reset({ commit }) {',
    "            commit('setWarning', null);",
    '        },',
    '    },',
    '',
    '    getters: {',
    '        hasWarning(state) {',
    '            return state.warning !== null;',
    '        },',
    '    },',
    '};',
];
const PANEL = [
    'export default {',
    '    methods: {',
    '        warn() {',
    "            Shopware.State.commit('acmeFlow/setWarning', 'x');",
    "            return Shopware.State.get('acmeFlow').warning;",
    '        },',
    '    },',
    '};',
];

/** The store definition with `from` replaced by `to`. */
const store = (from, to) => STORE.join('\n').replace(from, to);
const mapping = (...entries) => [
    'const { mapVuexState, mapVuexGetters, mapVuexMutations, mapVuexActions } = Shopware.Component.getComponentHelper();',
    `export default { computed: { ${entries.join(', ')} } };`,
];
const panel = (...lines) => ['export default {', '    methods: {', '        warn() {', ...lines.map((line) => `            ${line}`), '        },', '    },', '};'];

/**
 * The blockers of acmeFlow for an extension with `files` on top of the baseline, as `<file>: <reason>`.
 */
function blockers(files) {
    const project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': PANEL, ...files });

    try {
        return getVuexIndex([project.src])
            .modules.get('acmeFlow')
            .blockers.map((found) => `${path.relative(project.src, found.file)}: ${found.reason}`);
    } finally {
        project.cleanup();
    }
}

describe('vuex-migration verdicts', () => {
    it('lets a module through whose definition, registration and uses all have a one to one rewrite', () => {
        expect(blockers({})).toEqual([]);
    });

    it('reads the script of a .vue file as script, whatever case and spacing its closing tag has', () => {
        expect(
            blockers({
                'component/acme-card.vue': ['<template><div /></template>', '<SCRIPT>', '// Reads $store.state.acmeFlow.warning.', "export default { computed: { warning() { return this.$store.state.acmeFlow.warning; } } };", '</script >'],
            }),
        ).toEqual([]);
    });

    it('lets a module through that components map with the mapVuex helpers', () => {
        expect(
            blockers({
                'component/acme-card/index.js': mapping(
                    "...mapVuexState('acmeFlow', ['warning'])",
                    "...mapVuexState('acmeFlow', { first: 'warning', twice: (state) => state.count * 2, fixed: () => 1 })",
                    "...mapVuexGetters('acmeFlow', ['hasWarning'])",
                    "...mapVuexMutations('acmeFlow', { warn: 'setWarning' })",
                    "...mapVuexActions('acmeFlow', ['reset'])",
                ),
            }),
        ).toEqual([]);
    });

    it.each([
        ['nested modules', store('namespaced: true,', 'namespaced: true,\n    modules: {},'), 'its definition uses modules'],
        ['plugins', store('namespaced: true,', 'namespaced: true,\n    plugins: [],'), 'its definition uses plugins'],
        ['a module that is not namespaced', store('namespaced: true,', 'namespaced: false,'), 'it is not namespaced: true'],
        ['state that is neither a function nor an object', store('state() {\n        return { warning: null, count: 0 };\n    },', 'state: initialState,'), 'its state is neither a function nor an object literal'],
        ['state keys built at runtime', store('return { warning: null, count: 0 };', 'return { ...defaults };'), 'the codemod cannot read the keys of its state'],
        ['a mutation that uses this', store('state.warning = warning;', 'this.warning = warning;'), 'its mutation setWarning uses this'],
        ['a mutation with a third parameter', store('setWarning(state, warning)', 'setWarning(state, warning, extra)'), 'its mutation setWarning takes more than one payload parameter'],
        ['a mutation that returns a value', store('state.warning = warning;', 'return (state.warning = warning);'), 'its mutation setWarning returns a value'],
        ['a mutation that destructures the state', store('setWarning(state, warning) {\n            state.warning = warning;', 'setWarning({ warning: old }, warning) {\n            old.x = warning;'), 'its mutation setWarning destructures the state'],
        ['a mutation that reads the state in a nested function', store('state.warning = warning;', '[1].forEach(function () { state.count += 1; });'), 'its mutation setWarning reads state inside a nested function'],
        ['an action that reads rootState', store('reset({ commit })', 'reset({ commit, rootState })'), 'its action reset uses rootState'],
        ['an action that passes its context on', store('reset({ commit }) {\n            commit(\'setWarning\', null);', 'reset(context) {\n            helper(context);'), 'its action reset uses its context object instead of destructuring it'],
        ['an action that commits an unknown mutation', store("commit('setWarning', null);", "commit('nope', null);"), "its action reset calls commit('nope'), which is no mutation of the module"],
        ['an action that commits to the root', store("commit('setWarning', null);", "commit('setWarning', null, { root: true });"), 'its action reset passes options to commit'],
        ['an action that uses this', store("commit('setWarning', null);", 'this.x = 1;'), 'its action reset uses this'],
        ['a getter that reads other getters', store('hasWarning(state) {', 'hasWarning(state, getters) {\n            getters.x;'), 'its getter hasWarning reads other getters'],
        ['a getter that reads the root state', store('hasWarning(state) {', 'hasWarning(state, getters, rootState) {'), 'its getter hasWarning reads the root state'],
        ['a mutation and an action with one name', store('reset({ commit })', 'setWarning({ commit })'), 'its action setWarning has the name of a mutation'],
        ['a state key named like a getter', store('hasWarning(state)', 'count(state)'), 'its getter count has the name of a state key'],
    ])('blocks a module with %s', (_, definition, reason) => {
        expect(blockers({ 'state/acme-flow.store.js': definition })).toContain(`state/acme-flow.store.js: ${reason}`);
    });

    it.each([
        ['options', "Shopware.State.registerModule('acmeFlow', flowState, { preserveState: true });", 'registerModule() passes options such as preserveState'],
        ['a used result', "const registered = Shopware.State.registerModule('acmeFlow', flowState);", 'the result of registerModule() is used'],
        ['a definition the codemod cannot follow', "Shopware.State.registerModule('acmeFlow', createStore());", 'the codemod cannot follow its definition to an object literal'],
    ])('blocks a module registered with %s', (_, registration, reason) => {
        expect(blockers({ 'main.js': [...MAIN, registration] })).toContain(`main.js: ${reason}`);
    });

    it('blocks a module whose definition is also registered under another id', () => {
        expect(blockers({ 'main.js': [...MAIN, "Shopware.State.registerModule('acmeOther', flowState);"] })).toContain(
            'state/acme-flow.store.js: its definition is also registered as acmeOther',
        );
    });

    it('blocks a module whose definition is also a nested module of another one', () => {
        const parent = ['export default {', '    namespaced: true,', '    modules: { flow: flowState },', '};'];

        expect(
            blockers({
                'main.js': [...MAIN, "import parent from './state/parent';", "Shopware.State.registerModule('acmeParent', parent);"],
                'state/parent.js': ["import flowState from './acme-flow.store';", '', ...parent],
            }),
        ).toContain('state/parent.js: its definition is also a nested module of acmeParent');
    });

    it('blocks a module whose definition lies outside the source folders', () => {
        const project = createProject({
            'main.js': ["import flowState from '../shared/acme-flow.store';", "Shopware.State.registerModule('acmeFlow', flowState);"],
        });

        try {
            project.write('../shared/acme-flow.store.js', STORE);

            expect(getVuexIndex([project.src]).modules.get('acmeFlow').blockers[0].reason).toBe('its definition lies outside the source folders');
        } finally {
            project.cleanup();
        }
    });

    it.each([
        ['reads the whole module state', panel("const flow = Shopware.State.get('acmeFlow');"), 'code reads the whole module state instead of one property'],
        ['reads the module with optional chaining', panel("Shopware.State.get('acmeFlow')?.warning;"), 'code reads the module with optional chaining'],
        ['reads a state key the module does not declare', panel("Shopware.State.get('acmeFlow').nope;"), 'code reads nope from the state, which the state does not declare'],
        ['reads a getter the module does not declare', panel("Shopware.State.getters['acmeFlow/nope'];"), 'code reads the getter nope, which the module does not declare'],
        ['commits an unknown mutation', panel("Shopware.State.commit('acmeFlow/nope');"), 'commit() names nope, which is no mutation of the module'],
        ['dispatches an unknown action', panel("Shopware.State.dispatch('acmeFlow/nope');"), 'dispatch() names nope, which is no action of the module'],
        ['commits with options', panel("Shopware.State.commit('acmeFlow/setWarning', 'x', { root: true });"), 'commit() passes options'],
        ['maps a state key the module does not declare', mapping("...mapVuexState('acmeFlow', ['nope'])"), 'mapVuexState() maps nope, which the module does not declare'],
        ['maps a getter the module does not declare', mapping("...mapVuexGetters('acmeFlow', { flag: 'nope' })"), 'mapVuexGetters() maps nope, which the module does not declare'],
        ['maps a function that reads the getters', mapping("...mapVuexState('acmeFlow', { flag: (state, getters) => getters.hasWarning })"), 'mapVuexState() maps a function that reads the getters'],
        ['maps a function that reads the whole state', mapping("...mapVuexState('acmeFlow', { keys: (state) => Object.keys(state) })"), 'mapVuexState() maps a function that reads the whole state'],
        ['maps a mutation through a function', mapping("...mapVuexMutations('acmeFlow', { warn: (commit) => commit('setWarning', 'x') })"), 'mapVuexMutations() maps something other than a list or an object of names'],
        ['maps with a helper from elsewhere', ['const mapVuexState = Shopware.Component.getComponentHelper().mapVuexState;', "export default { computed: { ...mapVuexState('acmeFlow', ['warning']) } };"], 'mapVuexState() does not come from Shopware.Component.getComponentHelper()'],
    ])('blocks a module when code %s', (_, lines, reason) => {
        expect(blockers({ 'component/acme-panel/index.js': lines })).toContain(`component/acme-panel/index.js: ${reason}`);
    });

    it.each([
        ['a .html.twig template', 'component/acme-panel/acme-panel.html.twig', ['<div>{{ $store.state.acmeFlow.warning }}</div>']],
        ['a .vue template', 'component/acme-card.vue', ['<template>', "    <div @click=\"$store.commit('acmeFlow/setWarning', 1)\" />", '</template>']],
    ])('blocks a module that %s reads through $store', (_, file, lines) => {
        expect(blockers({ [file]: lines })).toContain(`${file}: a template uses it`);
    });

    it.each([
        ['a non-literal commit path', panel('Shopware.State.commit(`acmeFlow/${name}`);'), 'commit() does not name its module and mutation with a literal'],
        ['commit with an object', panel("Shopware.State.commit({ type: 'acmeFlow/setWarning' });"), 'commit() does not name its module and mutation with a literal'],
        ['watch', panel('Shopware.State.watch((state) => state.acmeFlow.warning, () => {});'), 'watch() reaches the whole Vuex store, so the codemod cannot tell which modules it touches'],
        ['subscribe', panel('Shopware.State.subscribe(() => {});'), 'subscribe() reaches the whole Vuex store, so the codemod cannot tell which modules it touches'],
        ['list', panel('Shopware.State.list();'), 'list() reaches the whole Vuex store, so the codemod cannot tell which modules it touches'],
        ['a store passed on', panel('track(this.$store);'), 'the Vuex store is passed on or destructured, so the codemod cannot follow it'],
        ['a registration under a computed id', panel('Shopware.State.registerModule(name, {});'), 'registerModule() does not name its module with a literal'],
    ])('blocks every module on %s, which may reach any of them', (_, lines, reason) => {
        expect(blockers({ 'component/acme-panel/index.js': lines })).toContain(`component/acme-panel/index.js: ${reason}`);
    });

    it('blocks every module on a template $store that names no module', () => {
        expect(blockers({ 'component/acme-panel/acme-panel.html.twig': ['<div>{{ $store.getters.anything }}</div>'] })).toContain(
            'component/acme-panel/acme-panel.html.twig: a template uses the Vuex store without naming the module',
        );
    });

    it('blocks every module on a file it cannot parse that may use Vuex', () => {
        expect(blockers({ 'component/broken.js': ['Shopware.State.get(('] })).toContain('component/broken.js: the codemod cannot parse this file');
    });

    it('leaves out core modules, specs and other ids of Shopware.State', () => {
        const project = createProject({
            'main.js': MAIN,
            'state/acme-flow.store.js': STORE,
            'component/acme-panel/index.js': panel("Shopware.State.commit('swOrder/setCart', cart);"),
            'component/acme-panel/index.spec.js': panel("Shopware.State.get('acmeFlow');"),
        });

        try {
            const index = getVuexIndex([project.src]);

            expect([...index.modules.keys()]).toEqual(['acmeFlow']);
            expect(index.modules.get('acmeFlow').blockers).toEqual([]);
        } finally {
            project.cleanup();
        }
    });
});

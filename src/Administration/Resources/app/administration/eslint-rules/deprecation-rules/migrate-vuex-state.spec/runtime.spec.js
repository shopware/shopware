/**
 * @sw-package framework
 */

const { createStore } = require('vuex');
const { setActivePinia } = require('pinia');
const Store = require('../../../src/app/store/index.ts').default;
const { createProject, text } = require('./project');

/** `Shopware` with the Vuex store of 6.7, which also offers `State.get(id)`. */
function vuexShopware() {
    const store = createStore({});

    store.get = (id) => store.state[id];

    return { State: store };
}

/** `Shopware` with the Pinia stores of the Administration. */
function piniaShopware() {
    Store.instance.clear();
    setActivePinia(Store.instance._rootState);

    return { Store: Store.instance };
}

/**
 * Runs `code` with `Shopware`, then each step `[name, ...args]` on what the code exports, and returns the result of
 * every step.
 */
async function resultsOf(code, Shopware, steps) {
    const module = { exports: {} };

    // eslint-disable-next-line no-new-func
    new Function('Shopware', 'module', code)(Shopware, module);

    const results = [];

    for (const [name, ...args] of steps) {
        // eslint-disable-next-line no-await-in-loop
        const result = await module.exports[name](...args);

        results.push([name, JSON.parse(JSON.stringify(result ?? null))]);
    }

    return results;
}

/**
 * Migrates `lines`, then runs the steps against the original on Vuex and against the migrated code on Pinia.
 */
async function compare(lines, steps) {
    const project = createProject({ 'extension.js': lines });

    try {
        project.run();

        const migrated = project.read('extension.js');

        expect(migrated).not.toContain('Shopware.State');

        return {
            vuex: await resultsOf(text(lines), vuexShopware(), steps),
            pinia: await resultsOf(migrated, piniaShopware(), steps),
        };
    } finally {
        project.cleanup();
    }
}

const READ_WARNING = "module.exports.read = () => Shopware.State.get('acmeFlow').warning;";

describe('vuex-migration keeps what the module does', () => {
    beforeEach(() => {
        // Vuex reports a module it registers a second time.
        jest.spyOn(console, 'error').mockImplementation(() => {});
        jest.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
        Store.instance.clear();
    });

    /**
     * @behavior
     */
    it('keeps a module registered once at the start', async () => {
        const { vuex, pinia } = await compare(
            [
                'const definition = {',
                '    namespaced: true,',
                '    state() {',
                "        return { showWarningModal: { enabled: false, type: '' } };",
                '    },',
                '    mutations: {',
                '        setShowWarningModal(state, show) {',
                '            state.showWarningModal = show;',
                '        },',
                '    },',
                '};',
                '',
                "Shopware.State.registerModule('acmeFlow', definition);",
                '',
                "module.exports.read = () => Shopware.State.get('acmeFlow').showWarningModal;",
                "module.exports.show = (type) => Shopware.State.commit('acmeFlow/setShowWarningModal', { enabled: true, type });",
            ],
            [['read'], ['show', 'delay'], ['read']],
        );

        expect(pinia).toEqual(vuex);
        expect(vuex[2]).toEqual(['read', { enabled: true, type: 'delay' }]);
    });

    /**
     * @behavior
     */
    it('keeps what actions commit, dispatch and return, and what getters read', async () => {
        const { vuex, pinia } = await compare(
            [
                'const definition = {',
                '    namespaced: true,',
                "    state: () => ({ unit: 'W', frequency: 1 }),",
                '    mutations: {',
                '        setUnit: (state, unit) => {',
                '            state.unit = unit;',
                '        },',
                '        setFrequency: (state, frequency) => {',
                '            state.frequency = frequency;',
                '        },',
                '    },',
                '    actions: {',
                '        change({ commit, getters }, { unit, frequency }) {',
                "            commit('setUnit', unit);",
                "            commit('setFrequency', frequency);",
                '',
                '            return getters.label;',
                '        },',
                "        reset: ({ dispatch }) => dispatch('change', { unit: 'W', frequency: 1 }),",
                '    },',
                '    getters: {',
                '        label: (state) => `${state.frequency}${state.unit}`,',
                '    },',
                '};',
                '',
                "Shopware.State.registerModule('acmeInterval', definition);",
                '',
                "module.exports.label = () => Shopware.State.getters['acmeInterval/label'];",
                "module.exports.change = (value) => Shopware.State.dispatch('acmeInterval/change', value);",
                "module.exports.reset = () => Shopware.State.dispatch('acmeInterval/reset');",
            ],
            [['label'], ['change', { unit: 'M', frequency: 3 }], ['label'], ['reset'], ['label']],
        );

        expect(pinia).toEqual(vuex);
        expect(vuex).toEqual([
            ['label', '1W'],
            ['change', '3M'],
            ['label', '3M'],
            ['reset', '1W'],
            ['label', '1W'],
        ]);
    });

    /**
     * @behavior
     */
    it('starts a module with function state fresh when a function registers it again', async () => {
        const { vuex, pinia } = await compare(
            [
                'const definition = {',
                '    namespaced: true,',
                '    state: () => ({ warning: null }),',
                '    mutations: {',
                '        setWarning(state, warning) {',
                '            state.warning = warning;',
                '        },',
                '    },',
                '};',
                '',
                'module.exports.register = () => {',
                "    Shopware.State.registerModule('acmeFlow', definition);",
                '};',
                "module.exports.warn = () => Shopware.State.commit('acmeFlow/setWarning', 'x');",
                READ_WARNING,
            ],
            [['register'], ['warn'], ['read'], ['register'], ['read']],
        );

        expect(pinia).toEqual(vuex);
        expect(vuex[4]).toEqual(['read', null]);
    });

    /**
     * @behavior
     */
    it('starts a module with inline object state fresh when a function registers it again', async () => {
        const { vuex, pinia } = await compare(
            [
                'module.exports.register = () => {',
                "    Shopware.State.registerModule('acmeFlow', {",
                '        namespaced: true,',
                '        state: { warning: null },',
                '        mutations: {',
                '            setWarning(state, warning) {',
                '                state.warning = warning;',
                '            },',
                '        },',
                '    });',
                '};',
                "module.exports.warn = () => Shopware.State.commit('acmeFlow/setWarning', 'x');",
                READ_WARNING,
            ],
            [['register'], ['warn'], ['read'], ['register'], ['read']],
        );

        expect(pinia).toEqual(vuex);
        expect(vuex[4]).toEqual(['read', null]);
    });

    /**
     * @behavior
     */
    it('keeps the values of a shared state object after the module is unregistered and registered again', async () => {
        const { vuex, pinia } = await compare(
            [
                'const definition = {',
                '    namespaced: true,',
                '    state: {',
                '        warning: null,',
                '    },',
                '    mutations: {',
                '        setWarning(state, warning) {',
                '            state.warning = warning;',
                '        },',
                '    },',
                '};',
                '',
                'module.exports.register = () => {',
                "    Shopware.State.registerModule('acmeFlow', definition);",
                '};',
                "module.exports.unregister = () => Shopware.State.unregisterModule('acmeFlow');",
                "module.exports.warn = () => Shopware.State.commit('acmeFlow/setWarning', 'x');",
                READ_WARNING,
            ],
            [['register'], ['warn'], ['unregister'], ['register'], ['read']],
        );

        expect(pinia).toEqual(vuex);
        expect(vuex[4]).toEqual(['read', 'x']);
    });
});

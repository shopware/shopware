/**
 * @sw-package framework
 */

const vuex = require('vuex');
const pinia = require('pinia');
const Store = require('../../../src/app/store/index.ts').default;
const { createProject, text } = require('./project');

/**
 * `Shopware` with the Vuex store of 6.7, which also offers `State.get(id)`, and the `this` of a component that reads
 * it.
 */
function vuexPlatform() {
    const store = vuex.createStore({});
    const helpers = {
        mapVuexState: vuex.mapState,
        mapVuexGetters: vuex.mapGetters,
        mapVuexMutations: vuex.mapMutations,
        mapVuexActions: vuex.mapActions,
    };

    store.get = (id) => store.state[id];

    return { Shopware: { State: store, Component: { getComponentHelper: () => helpers } }, component: { $store: store } };
}

/** `Shopware` with the Pinia stores of the Administration, and the `this` of a component that reads them. */
function piniaPlatform() {
    const helpers = { mapState: pinia.mapState, mapActions: pinia.mapActions };

    Store.instance.clear();
    pinia.setActivePinia(Store.instance._rootState);

    return {
        Shopware: { Store: Store.instance, Component: { getComponentHelper: () => helpers } },
        component: { $pinia: Store.instance._rootState },
    };
}

/**
 * Runs `code` with `Shopware`, then each step `[name, ...args]` on what the code exports, with `this` the
 * component, and returns the result of every step.
 */
async function resultsOf(code, { Shopware, component }, steps) {
    const module = { exports: {} };

    // eslint-disable-next-line no-new-func
    new Function('Shopware', 'module', code)(Shopware, module);

    const results = [];

    for (const [name, ...args] of steps) {
        // eslint-disable-next-line no-await-in-loop
        const result = await module.exports[name].apply(component, args);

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

        expect(migrated).not.toMatch(/Shopware\.State|mapVuex/);

        return {
            vuex: await resultsOf(text(lines), vuexPlatform(), steps),
            pinia: await resultsOf(migrated, piniaPlatform(), steps),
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

    /**
     * @behavior
     */
    it('keeps what components map with the mapVuex helpers', async () => {
        const { vuex: vuexResults, pinia: piniaResults } = await compare(
            [
                'const { mapVuexState, mapVuexGetters, mapVuexMutations, mapVuexActions } = Shopware.Component.getComponentHelper();',
                '',
                'const definition = {',
                '    namespaced: true,',
                '    state: () => ({ warning: null }),',
                '    mutations: {',
                '        setWarning(state, warning) {',
                '            state.warning = warning;',
                '        },',
                '    },',
                '    actions: {',
                '        reset({ commit }) {',
                "            commit('setWarning', null);",
                '',
                "            return 'reset';",
                '        },',
                '    },',
                '    getters: {',
                '        hasWarning: (state) => state.warning !== null,',
                '    },',
                '};',
                '',
                "Shopware.State.registerModule('acmeFlow', definition);",
                '',
                'const component = {',
                '    computed: {',
                "        ...mapVuexState('acmeFlow', ['warning']),",
                "        ...mapVuexState('acmeFlow', { loud: (state) => `${state.warning}!` }),",
                "        ...mapVuexGetters('acmeFlow', ['hasWarning']),",
                '    },',
                '    methods: {',
                "        ...mapVuexMutations('acmeFlow', { warn: 'setWarning' }),",
                "        ...mapVuexActions('acmeFlow', ['reset']),",
                '    },',
                '};',
                '',
                'module.exports.read = function read() {',
                '    return Object.values(component.computed).map((computed) => computed.call(this));',
                '};',
                'module.exports.warn = function warn(warning) {',
                '    return component.methods.warn.call(this, warning);',
                '};',
                'module.exports.reset = function reset() {',
                '    return component.methods.reset.call(this);',
                '};',
            ],
            [['read'], ['warn', 'x'], ['read'], ['reset'], ['read']],
        );

        expect(piniaResults).toEqual(vuexResults);
        expect(vuexResults).toEqual([
            ['read', [null, 'null!', false]],
            ['warn', null],
            ['read', ['x', 'x!', true]],
            ['reset', 'reset'],
            ['read', [null, 'null!', false]],
        ]);
    });
});

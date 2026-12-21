/**
 * @sw-package framework
 */

const { createProject, text } = require('./project');

const STORE = [
    'export default {',
    '    namespaced: true,',
    '',
    '    state: () => ({ warning: null, list: [] }),',
    '',
    '    mutations: {',
    '        setWarning(state, warning) {',
    '            state.warning = warning;',
    '        },',
    '        reset: (state) => {',
    '            state.list = [];',
    '        },',
    '        push: state => state.list.push(1),',
    '    },',
    '',
    '    actions: {',
    '        load({ commit, state, getters }, value) {',
    "            commit('setWarning', value + getters.count + state.list.length);",
    "            commit('reset');",
    '        },',
    "        reload: ({ dispatch }) => dispatch('load', 'again'),",
    '    },',
    '',
    '    getters: {',
    '        count: (state) => state.list.length,',
    '    },',
    '};',
];
const MAIN = ["import flowState from './state/acme-flow.store';", '', 'const { State } = Shopware;', '', "State.registerModule('acmeFlow', flowState);"];
const PANEL = [
    'export default {',
    '    computed: {',
    '        warning() {',
    "            return Shopware.State.get('acmeFlow').warning + this.$store.getters['acmeFlow/count'];",
    '        },',
    '    },',
    '',
    '    methods: {',
    '        warn() {',
    "            Shopware.State.commit('acmeFlow/setWarning', 'x');",
    "            Shopware.State.commit('acmeFlow/reset');",
    '',
    "            return Shopware.State.dispatch('acmeFlow/load', 'y');",
    '        },',
    '    },',
    '};',
];

describe('vuex-migration rewrites', () => {
    let project;

    afterEach(() => {
        project?.cleanup();
    });

    /**
     * @behavior
     */
    it('moves a module to a Pinia store in its definition, its registration and every use', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': PANEL });
        project.run();

        expect(project.read('main.js')).toBe(text([MAIN[0], '', "Shopware.Store.register({ id: 'acmeFlow', ...flowState });"]));
        expect(project.read('state/acme-flow.store.js')).toBe(
            text([
                'export default {',
                '    state: () => ({ warning: null, list: [] }),',
                '',
                '    actions: {',
                '        setWarning(warning) {',
                '            this.warning = warning;',
                '        },',
                '        reset() {',
                '            this.list = [];',
                '        },',
                '        push() {',
                '            this.list.push(1);',
                '        },',
                '',
                '        async load(value) {',
                "            this.setWarning(value + this.count + this.list.length);",
                '            this.reset();',
                '        },',
                '        async reload() {',
                "            return this.load('again');",
                '        },',
                '    },',
                '',
                '    getters: {',
                '        count: (state) => state.list.length,',
                '    },',
                '};',
            ]),
        );
        expect(project.read('component/acme-panel/index.js')).toBe(
            text([
                'export default {',
                '    computed: {',
                '        warning() {',
                "            return Shopware.Store.get('acmeFlow').warning + Shopware.Store.get('acmeFlow').count;",
                '        },',
                '    },',
                '',
                '    methods: {',
                '        warn() {',
                "            Shopware.Store.get('acmeFlow').setWarning('x');",
                "            Shopware.Store.get('acmeFlow').reset();",
                '',
                "            return Shopware.Store.get('acmeFlow').load('y');",
                '        },',
                '    },',
                '};',
            ]),
        );
    });

    /**
     * @behavior
     */
    it('changes nothing on a second run', () => {
        project = createProject({ 'main.js': MAIN, 'state/acme-flow.store.js': STORE, 'component/acme-panel/index.js': PANEL });
        project.run();

        expect(project.run().filter(({ changed }) => changed)).toEqual([]);
    });

    /**
     * @behavior
     */
    it('keeps the types of a TypeScript definition', () => {
        project = createProject({
            'main.ts': ["import intervalStore from './interval.store';", '', "Shopware.State.registerModule('acmeInterval', intervalStore);"],
            'interval.store.ts': [
                'export default {',
                '    namespaced: true,',
                '    state: (): IntervalState => ({ unit: \'W\' }),',
                '    mutations: {',
                '        setUnit: (state: IntervalState, unit: string): void => {',
                '            state.unit = unit;',
                '        },',
                '    },',
                '',
                '    actions: {},',
                '};',
            ],
        });
        project.run();

        expect(project.read('interval.store.ts')).toBe(
            text([
                'export default {',
                '    state: (): IntervalState => ({ unit: \'W\' }),',
                '    actions: {',
                '        setUnit(unit: string): void {',
                '            this.unit = unit;',
                '        },',
                '    },',
                '};',
            ]),
        );
    });

    /**
     * @behavior
     */
    it('keeps the object state of a top-level definition shared between registrations, as Vuex did', () => {
        project = createProject({
            'main.js': [
                'const definition = {',
                '    namespaced: true,',
                '    state: {',
                '        warning: null,',
                '    },',
                '};',
                '',
                "Shopware.State.registerModule('acmeFlow', definition);",
            ],
        });
        project.run();

        expect(project.read('main.js')).toBe(
            text([
                '// Vuex used this object as the state of every registration, so its values outlived unregistering.',
                'const acmeFlowState = {',
                '    warning: null,',
                '};',
                '',
                'const definition = {',
                '    state: () => acmeFlowState,',
                '};',
                '',
                "Shopware.Store.register({ id: 'acmeFlow', ...definition });",
            ]),
        );
    });

    /**
     * @behavior
     */
    it('gives the moved state object a name the file does not use yet', () => {
        project = createProject({
            'main.js': [
                "const acmeFlowState = 'taken';",
                '',
                "Shopware.State.registerModule('acmeFlow', { namespaced: true, state: { warning: acmeFlowState } });",
            ],
        });
        project.run();

        expect(project.read('main.js')).toBe(
            text([
                "const acmeFlowState = 'taken';",
                '',
                '// Vuex used this object as the state of every registration, so its values outlived unregistering.',
                'const acmeFlowState2 = { warning: acmeFlowState };',
                '',
                "Shopware.Store.register({ id: 'acmeFlow', state: () => acmeFlowState2 });",
            ]),
        );
    });

    /**
     * @behavior
     */
    it('starts a module registered inside a function fresh on every registration, as Vuex did', () => {
        project = createProject({
            'component/acme-panel/index.js': [
                'export default {',
                '    created() {',
                "        Shopware.State.registerModule('acmeFlow', { namespaced: true, state: { warning: null } });",
                '    },',
                '};',
            ],
        });
        project.run();

        expect(project.read('component/acme-panel/index.js')).toBe(
            text([
                'export default {',
                '    created() {',
                '        // Vuex started this module fresh on every registration.',
                "        Shopware.Store.unregister('acmeFlow');",
                "        Shopware.Store.register({ id: 'acmeFlow', state: () => ({ warning: null }) });",
                '    },',
                '};',
            ]),
        );
    });

    /**
     * @behavior
     */
    it('leaves the registration as it is when the extension unregisters the module itself', () => {
        project = createProject({
            'component/acme-panel/index.js': [
                'export default {',
                '    created() {',
                "        Shopware.State.registerModule('acmeFlow', { namespaced: true, state: () => ({ warning: null }) });",
                '    },',
                '',
                '    unmounted() {',
                "        Shopware.State.unregisterModule('acmeFlow');",
                '    },',
                '};',
            ],
        });
        project.run();

        expect(project.read('component/acme-panel/index.js')).toBe(
            text([
                'export default {',
                '    created() {',
                "        Shopware.Store.register({ id: 'acmeFlow', state: () => ({ warning: null }) });",
                '    },',
                '',
                '    unmounted() {',
                "        Shopware.Store.unregister('acmeFlow');",
                '    },',
                '};',
            ]),
        );
    });

    /**
     * @behavior
     */
    it('removes the State alias only once nothing else uses it', () => {
        project = createProject({
            'main.js': ['const { Component, State } = Shopware;', '', "State.registerModule('acmeFlow', { namespaced: true, state: () => ({}) });", "Component.register('acme-panel', {});"],
            'other.js': ['const State = Shopware.State;', '', "State.registerModule('acmeOther', { namespaced: true, state: () => ({}) });", "State.commit('swOrder/setCart', null);"],
        });
        project.run();

        expect(project.read('main.js')).toBe(
            text(['const { Component } = Shopware;', '', "Shopware.Store.register({ id: 'acmeFlow', state: () => ({}) });", "Component.register('acme-panel', {});"]),
        );
        expect(project.read('other.js')).toBe(
            text(['const State = Shopware.State;', '', "Shopware.Store.register({ id: 'acmeOther', state: () => ({}) });", "State.commit('swOrder/setCart', null);"]),
        );
    });

    /**
     * @behavior
     */
    it('maps the store with mapState() and mapActions() instead of the mapVuex helpers', () => {
        project = createProject({
            'main.js': MAIN,
            'state/acme-flow.store.js': STORE,
            'component/acme-card/index.ts': [
                'const { mapVuexState, mapVuexGetters, mapVuexMutations, mapVuexActions } = Shopware.Component.getComponentHelper() as ComponentHelper;',
                '',
                'export default {',
                '    computed: {',
                "        ...mapVuexState<AcmeState>('acmeFlow', ['warning']),",
                "        ...mapVuexState('acmeFlow', { first: (state) => state.list[0] }),",
                "        ...mapVuexGetters('acmeFlow', ['count']),",
                "        ...mapVuexState('swProductDetail', ['product']),",
                '    },',
                '',
                '    methods: {',
                "        ...mapVuexMutations('acmeFlow', ['setWarning']),",
                "        ...mapVuexActions('acmeFlow', { reloadFlow: 'reload' }),",
                '    },',
                '};',
            ],
        });
        project.run();

        expect(project.read('component/acme-card/index.ts')).toBe(
            text([
                'const { mapVuexState, mapState, mapActions } = Shopware.Component.getComponentHelper() as ComponentHelper;',
                '',
                'export default {',
                '    computed: {',
                "        ...mapState(() => Shopware.Store.get('acmeFlow'), ['warning']),",
                "        ...mapState(() => Shopware.Store.get('acmeFlow'), { first: (state) => state.list[0] }),",
                "        ...mapState(() => Shopware.Store.get('acmeFlow'), ['count']),",
                "        ...mapVuexState('swProductDetail', ['product']),",
                '    },',
                '',
                '    methods: {',
                "        ...mapActions(() => Shopware.Store.get('acmeFlow'), ['setWarning']),",
                "        ...mapActions(() => Shopware.Store.get('acmeFlow'), { reloadFlow: 'reload' }),",
                '    },',
                '};',
            ]),
        );
    });

    /**
     * @behavior
     */
    it('adds the Pinia helpers to a destructuring that already has one of them', () => {
        project = createProject({
            'main.js': MAIN,
            'state/acme-flow.store.js': STORE,
            'component/acme-card/index.js': [
                'const {',
                '    mapState,',
                '    mapVuexState,',
                '    mapVuexMutations,',
                '} = Shopware.Component.getComponentHelper();',
                '',
                'export default {',
                "    computed: mapVuexState('acmeFlow', ['warning']),",
                "    methods: mapVuexMutations('acmeFlow', ['setWarning']),",
                '};',
            ],
        });
        project.run();

        expect(project.read('component/acme-card/index.js')).toBe(
            text([
                'const {',
                '    mapState,',
                '    mapActions,',
                '} = Shopware.Component.getComponentHelper();',
                '',
                'export default {',
                "    computed: mapState(() => Shopware.Store.get('acmeFlow'), ['warning']),",
                "    methods: mapActions(() => Shopware.Store.get('acmeFlow'), ['setWarning']),",
                '};',
            ]),
        );
    });
});

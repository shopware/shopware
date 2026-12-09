/**
 * @sw-package framework
 *
 * How plugin code reaches the members of a unit, in the words of a finding. A plugin overrides a method of a
 * component and calls the original through `$super`, while it calls a service or a store from outside. The
 * rules are the same for all of them, so each kind of unit brings the clauses that differ, and the code of a
 * plugin that uses one of its members.
 */
import type { PluginExample } from './finding';
import { PLURAL_COUNT_PLACEHOLDERS, positionKind, routeParameters } from '../model/members';
import type { Member, MemberKind, SharedNameKind } from '../model/members';

/**
 * @private
 *
 * The member a plugin uses in an example. `parameters` are those the source names for a method at the base
 * commit, `null` for every other member.
 */
export interface UsedMember<Kind extends MemberKind = MemberKind> {
    member: Member<Kind>;
    parameters: string[] | null;
}

/**
 * @private
 *
 * The clauses of the findings about a method or a property of one unit. Each one completes a sentence such as
 * `The method is gone, so <clause>.`
 */
export interface PluginUse {
    /** How plugin code names the unit itself. */
    unit: string;
    /** What happens to plugin code once the unit is gone. */
    withoutUnit: string;
    withoutMethod: (method: string) => string;
    withoutProperty: (property: string) => string;
    /** Who gets a Promise from a method that returned a plain value before. */
    gettingPromise: (method: string) => string;
    /** Who chained on the Promise that a method no longer returns. */
    losingPromise: (method: string) => string;
    /** The calls that pass arguments to the method, as the subject of a clause in the plural. */
    calls: (method: string) => string;
    withoutParameter: (method: string) => string;
    /** What a new optional parameter means for existing plugin code, `null` when it means nothing. */
    newOptionalParameter: string | null;
    /** Plugin code that uses the unit as a whole, when plugin code names it. */
    unitExample?: PluginExample;
    /** Plugin code that uses the member, when there is a usual way to. */
    memberExample: <Kind extends MemberKind>(used: UsedMember<Kind>) => PluginExample | undefined;
}

const INDENT = '    ';

function script(lines: string[], broken: number): PluginExample {
    return { language: 'javascript', lines, broken };
}

function template(lines: string[], broken: number): PluginExample {
    return { language: 'twig', lines, broken };
}

/**
 * @private
 *
 * A plugin template that overrides `block` without `{% parent %}`. The line that breaks is the block itself, or
 * its content when `brokenContent` is what no longer works there.
 */
export function blockOverride(block: string, brokenContent?: string): PluginExample {
    return template(
        [`{% block ${block} %}`, `${INDENT}${brokenContent ?? '<my-plugin-content />'}`, '{% endblock %}'],
        brokenContent === undefined ? 0 : 1,
    );
}

/** An override of the component with one member in `section`. `broken` is the index of the line in `member`. */
function componentOverride(
    component: string,
    section: 'computed' | 'methods',
    member: string[],
    broken: number,
): PluginExample {
    return script(
        [
            `Shopware.Component.override('${component}', {`,
            `${INDENT}${section}: {`,
            ...member.map((line) => `${INDENT}${INDENT}${line}`),
            `${INDENT}},`,
            '});',
        ],
        broken + 2,
    );
}

/** A method of a plugin override that reads `expression`, as the methods of the component itself do. */
function readInOverride(component: string, expression: string): PluginExample {
    return componentOverride(component, 'methods', ['onPluginAction() {', `${INDENT}return ${expression};`, '},'], 1);
}

function argumentsOf({ parameters }: Pick<UsedMember, 'parameters'>): string {
    return parameters?.join(', ') ?? '...args';
}

const SDK = '@shopware-ag/meteor-admin-sdk';

/** Code of an extension that calls the Extension SDK. `broken` is the index of the line in `call`. */
function sdkCall(module: 'ui' | 'data', call: string[], broken: number): PluginExample {
    return script([`import { ${module} } from '${SDK}';`, '', ...call], broken + 2);
}

/** An extension adds a tab to tabs, and a component section to every other host. */
function positionExample({ name, host }: Member<'position'>): PluginExample {
    if (positionKind(host) === 'tabs') {
        return sdkCall(
            'ui',
            [
                `ui.tabs('${name}').addTabItem({`,
                `${INDENT}label: 'My extension',`,
                `${INDENT}componentSectionId: 'my-extension-tab',`,
                '});',
            ],
            0,
        );
    }

    return sdkCall(
        'ui',
        [
            'ui.componentSection.add({',
            `${INDENT}component: 'card',`,
            `${INDENT}positionId: '${name}',`,
            `${INDENT}props: { title: 'My extension', locationId: 'my-extension-card' },`,
            '});',
        ],
        2,
    );
}

/** How a plugin uses each kind of member of a component. A mixin has members of its own, so it has no one way. */
const COMPONENT_EXAMPLES: { [Kind in MemberKind]?: (component: string, used: UsedMember<Kind>) => PluginExample } = {
    inject: (component, { member: { name } }) => readInOverride(component, `this.${name}`),
    provide: (_component, { member: { name } }) =>
        script(["Shopware.Component.register('my-plugin-component', {", `${INDENT}inject: ['${name}'],`, '});'], 1),
    prop: (component, { member: { name } }) => template([`<${component} :${name}="value" />`], 0),
    emit: (component, { member: { name } }) => template([`<${component} @${name}="onPluginAction" />`], 0),
    slot: (component, { member: { name } }) =>
        template(
            [
                `<${component}>`,
                `${INDENT}<template #${name}>`,
                `${INDENT}${INDENT}<my-plugin-content />`,
                `${INDENT}</template>`,
                `</${component}>`,
            ],
            1,
        ),
    data: (component, { member: { name } }) => readInOverride(component, `this.${name}`),
    computed: (component, { member: { name } }) =>
        componentOverride(component, 'computed', [`${name}() {`, `${INDENT}return this.$super('${name}');`, '},'], 1),
    method: (component, used) =>
        componentOverride(
            component,
            'methods',
            [
                `${used.member.name}(${argumentsOf(used)}) {`,
                `${INDENT}return this.$super(${[`'${used.member.name}'`, argumentsOf(used)].filter(Boolean).join(', ')});`,
                '},',
            ],
            1,
        ),
    ref: (component, { member: { name } }) => readInOverride(component, `this.$refs.${name}`),
};

function componentMemberExample<Kind extends MemberKind>(component: string, used: UsedMember<Kind>) {
    const example = COMPONENT_EXAMPLES[used.member.kind] as
        | ((component: string, used: UsedMember<Kind>) => PluginExample)
        | undefined;

    return example?.(component, used);
}

const COMPONENT_MEMBERS: Omit<PluginUse, 'unit' | 'withoutUnit' | 'memberExample'> = {
    withoutMethod: (method) => `plugin overrides that call $super('${method}') throw at runtime`,
    withoutProperty: (property) => `plugin overrides that read this.${property} get undefined`,
    gettingPromise: (method) => `plugin overrides that use the return value of $super('${method}') get a Promise instead`,
    losingPromise: (method) => `plugin overrides that chain a .then() on $super('${method}') fail`,
    calls: (method) => `plugin calls and $super('${method}', ...) calls`,
    withoutParameter: (method) => `plugin overrides of ${method} that read it get undefined`,
    newOptionalParameter: 'Plugin overrides that call $super with explicit arguments do not pass it on.',
};

/** @private */
export function componentUse(name: string): PluginUse {
    return {
        unit: name,
        withoutUnit: `plugin templates that render ${name} fail to resolve it`,
        ...COMPONENT_MEMBERS,
        unitExample: template([`<${name} />`], 0),
        memberExample: (used) => componentMemberExample(name, used),
    };
}

const CALLED: readonly MemberKind[] = ['method', 'action'];

/** Plugin code calls a method of the object and reads every other member of it. */
function objectMemberExample<Kind extends MemberKind>(unit: string, used: UsedMember<Kind>): PluginExample {
    const { kind, name } = used.member;

    return script([CALLED.includes(kind) ? `${unit}.${name}(${argumentsOf(used)});` : `const value = ${unit}.${name};`], 0);
}

/** The wording for an object that plugin code gets from the accessor `unit` and calls from outside. */
function objectUse(unit: string): Omit<PluginUse, 'withoutUnit'> {
    const member = (memberName: string): string => `${unit}.${memberName}`;

    return {
        unit,
        withoutMethod: (method) => `plugin code that calls ${member(method)}() throws at runtime`,
        withoutProperty: (property) => `plugin code that reads ${member(property)} gets undefined`,
        gettingPromise: (method) => `plugin code that uses the return value of ${member(method)}() gets a Promise instead`,
        losingPromise: (method) => `plugin code that chains a .then() on ${member(method)}() fails`,
        calls: (method) => `plugin calls of ${member(method)}()`,
        withoutParameter: (method) => `the value that plugin calls of ${member(method)}() pass for it is ignored`,
        newOptionalParameter: null,
        unitExample: script([`const value = ${unit};`], 0),
        memberExample: (used) => objectMemberExample(unit, used),
    };
}

/** @private */
export function serviceUse(name: string): PluginUse {
    const use = objectUse(`Shopware.Service('${name}')`);

    return { ...use, withoutUnit: `plugin code that uses ${use.unit} gets undefined` };
}

/**
 * @private
 *
 * The wording for an object of the global `Shopware` object, which plugin code names by its path. The object
 * is gone as a unit while the object above it still holds it, when the snapshot can no longer read it.
 */
export function globalUse(path: string): PluginUse {
    return {
        ...objectUse(path),
        withoutUnit: `the snapshot no longer lists the members of ${path}, and plugin code that uses them can break unnoticed`,
    };
}

/** @private */
export function storeUse(name: string): PluginUse {
    const use = objectUse(`Shopware.Store.get('${name}')`);

    return { ...use, withoutUnit: `plugin code that calls ${use.unit} throws at runtime` };
}

/** Plugin code opens a route by its name, with a value for every parameter of its path. */
function routeExample({ name, path }: Member<'route'>): PluginExample {
    const parameters = routeParameters(path).map(({ name: parameter }) => parameter);

    return script(
        [
            `this.$router.push({ name: '${name}'${parameters.length === 0 ? '' : `, params: { ${parameters.join(', ')} }`} });`,
        ],
        0,
    );
}

/** A plugin hangs its own entry of the main menu below a core entry. */
function navigationExample({ name }: Member<'navigation'>): PluginExample {
    return script(
        [
            "Shopware.Module.register('my-plugin', {",
            `${INDENT}navigation: [`,
            `${INDENT}${INDENT}{ id: 'my-plugin', label: 'my-plugin.title', path: 'my.plugin.index', parent: '${name}' },`,
            `${INDENT}],`,
            '});',
        ],
        2,
    );
}

/** The values for the placeholders of a snippet: a list for `{0}`, an object for named ones. */
function snippetValues(placeholders: string[]): string {
    if (placeholders.length === 0) {
        return '';
    }

    if (placeholders.every((placeholder) => /^\d+$/.test(placeholder))) {
        return `, [${placeholders.map((placeholder) => `value${placeholder}`).join(', ')}]`;
    }

    const values = placeholders.map((placeholder) =>
        /^[A-Za-z_$][\w$]*$/.test(placeholder) ? placeholder : `'${placeholder}': value`,
    );

    return `, { ${values.join(', ')} }`;
}

/**
 * Plugin code translates a key with a value for every placeholder. A text with plural forms also gets the plural
 * count, which fills `{count}` and `{n}`.
 */
function snippetExample({ name, placeholders, forms, list }: Member<'snippet'>): PluginExample {
    if (list) {
        return script([`const texts = this.$tm('${name}');`], 0);
    }

    if (forms === 1) {
        return script([`const text = this.$t('${name}'${snippetValues(placeholders)});`], 0);
    }

    const values = snippetValues(placeholders.filter((placeholder) => !PLURAL_COUNT_PLACEHOLDERS.includes(placeholder)));

    return script([`const text = this.$t('${name}'${values}, count);`], 0);
}

/** How plugin code uses a name that all units share. It names no unit, so the example is the same in each of them. */
const SHARED_NAME_EXAMPLES: { [Kind in SharedNameKind]: (member: Member<Kind>) => PluginExample } = {
    position: positionExample,
    dataset: ({ name }) => sdkCall('data', [`const value = await data.get({ id: '${name}' });`], 0),
    route: routeExample,
    navigation: navigationExample,
    snippet: snippetExample,
};

/**
 * @private
 *
 * Plugin code that uses the member by its name alone, `undefined` for a member that belongs to its unit.
 */
export function sharedNameExample<Kind extends MemberKind>(member: Member<Kind>): PluginExample | undefined {
    const examples: Partial<Record<MemberKind, (member: never) => PluginExample>> = SHARED_NAME_EXAMPLES;

    return (examples[member.kind] as ((member: Member<Kind>) => PluginExample) | undefined)?.(member);
}

/**
 * @private
 *
 * Plugin code names a module by its id in the module registry. Its routes and navigation entries are used
 * without the module, see `sharedNameExample`.
 */
export function moduleUse(id: string): PluginUse {
    const use = objectUse(`Shopware.Module.getModuleRegistry().get('${id}')`);

    return { ...use, withoutUnit: `plugin code that reads ${use.unit} gets undefined` };
}

/**
 * A unit that plugin code has no name for. It is never reported as a whole, so `withoutUnit` only completes the
 * type, and there is no code to show for it.
 */
function unnamedUse(unit: string): PluginUse {
    const use = objectUse(unit);

    return {
        ...use,
        withoutUnit: `plugin code that uses ${use.unit} breaks`,
        unitExample: undefined,
        memberExample: () => undefined,
    };
}

/**
 * @private
 *
 * Plugin code reaches the members of a class through every service that is an instance of it, see `unnamedUse`.
 */
export function classUse(name: string): PluginUse {
    return unnamedUse(`<instance of ${name}>`);
}

/**
 * @private
 *
 * Plugin code uses the keys of a snippet folder without the folder, see `unnamedUse` and `sharedNameExample`.
 */
export function snippetFolderUse(name: string): PluginUse {
    return unnamedUse(`<snippet folder ${name}>`);
}

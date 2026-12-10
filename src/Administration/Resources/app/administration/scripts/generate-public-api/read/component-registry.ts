/**
 * @sw-package framework
 *
 * Finds the `Component.register`, `Component.extend` and `Component.override` calls and the files behind them.
 */
import ts from 'typescript';
import { existingInSomeState } from '../model/flag-states';
import type { FlagContext, FlagStates } from '../model/flag-states';
import type { Registration } from '../model/model';
import type { SourceTree } from '../source/source-tree';
import { guardStates } from './flag-conditions';
import { isScriptFile, parseScript, resolveModule, scriptLanguage } from './modules';
import { distinctMarkers } from './member-reading';
import { unitDoc } from './registered-units';
import type { UnitDoc } from './registered-units';
import { statementOf } from './script-nodes';

const CALL_KINDS = [
    'register',
    'extend',
    'override',
] as const satisfies readonly (Registration['kind'] | 'override')[];

type CallKind = (typeof CALL_KINDS)[number];

/**
 * @private
 *
 * One `Component.override` call of core. The runtime applies the overrides of a component by `index`, and
 * those with the same index in the order they are registered. The generator takes those in file order.
 */
export interface Override {
    target: string;
    index: number;
    registeredIn: string;
    template: string | null;
    states: FlagStates;
}

/**
 * @private
 *
 * The calls that run in some flag state. `usedTemplates` are the templates of every call, also of one that runs in
 * no state, because the source still uses them.
 */
export interface ComponentCalls {
    registrations: Registration[];
    overrides: Override[];
    usedTemplates: ReadonlySet<string>;
}

/** `exportDoc` is what the comment above the `export default` of the source says. */
type ComponentFiles = Pick<Registration, 'source' | 'sfc' | 'template' | 'language'> & { exportDoc: UnitDoc };

// Only saves parsing the files without a registration. The syntax tree decides what counts as one.
const COMPONENT_CALL = new RegExp(`\\bComponent\\s*\\.\\s*(?:${CALL_KINDS.join('|')})\\s*\\(`);

const COMPONENT_FACTORY = /(?:^|\.)Component$/;

function importedFile(source: ts.SourceFile, suffix: string, tree: SourceTree): string | null {
    const specifiers = source.statements
        .filter(ts.isImportDeclaration)
        .map((statement) => statement.moduleSpecifier)
        .filter(ts.isStringLiteral)
        .map(({ text }) => text)
        .filter((specifier) => specifier.endsWith(suffix));

    if (specifiers.length > 1) {
        throw new Error(`${source.fileName}: more than one ${suffix} import, so the template of the component is unclear.`);
    }

    return specifiers.length === 1 ? resolveModule(specifiers[0], source.fileName, tree) : null;
}

/** The `.vue` file of `export { default } from './sw-example.vue'`, the shim the SFC migration writes. */
function reExportedSfc(source: ts.SourceFile): ts.ExportDeclaration | undefined {
    return source.statements
        .filter(ts.isExportDeclaration)
        .find(
            ({ moduleSpecifier }) =>
                moduleSpecifier && ts.isStringLiteral(moduleSpecifier) && moduleSpecifier.text.endsWith('.vue'),
        );
}

function componentFiles(file: string, tree: SourceTree): ComponentFiles {
    if (file.endsWith('.vue')) {
        return { source: file, sfc: null, template: null, language: 'vue', exportDoc: unitDoc() };
    }

    const source = parseScript(file, tree);
    const shim = reExportedSfc(source);

    if (shim) {
        return {
            source: file,
            sfc: resolveModule((shim.moduleSpecifier as ts.StringLiteral).text, file, tree),
            template: null,
            language: 'vue',
            exportDoc: unitDoc({ node: shim, source }),
        };
    }

    const defaultExport = source.statements.find(ts.isExportAssignment);

    return {
        source: file,
        sfc: null,
        template: importedFile(source, '.html.twig', tree),
        language: scriptLanguage(file),
        exportDoc: unitDoc(defaultExport === undefined ? null : { node: defaultExport, source }),
    };
}

/**
 * @private
 *
 * The file that holds the blocks of a component, if any.
 */
export function markupOf({ language, source, sfc, template }: Registration): string | null {
    return sfc ?? template ?? (language === 'vue' ? source : null);
}

function literalText(node: ts.Node | undefined): string | undefined {
    return node && ts.isStringLiteralLike(node) ? node.text : undefined;
}

/** The module of `() => import('./sw-example')`, or of `import('./sw-example')` as older commits pass it. */
function lazyImport(config: ts.Expression): string | undefined {
    const call = ts.isArrowFunction(config) ? config.body : config;

    return ts.isCallExpression(call) && call.expression.kind === ts.SyntaxKind.ImportKeyword
        ? literalText(call.arguments[0])
        : undefined;
}

/** What the comment above the `export default` of the component and the one above its registration decide. */
function componentDoc(
    exportDoc: UnitDoc,
    registrationDoc: UnitDoc,
): Pick<Registration, 'visibility' | 'visibilitySource' | 'markers'> {
    const markers = distinctMarkers([...exportDoc.markers, ...registrationDoc.markers]);

    if (exportDoc.isPrivate) {
        return { visibility: 'private', visibilitySource: 'export', markers };
    }

    return registrationDoc.isPrivate
        ? { visibility: 'private', visibilitySource: 'registration', markers }
        : { visibility: 'public', visibilitySource: 'default', markers };
}

interface ComponentCall {
    kind: CallKind;
    call: ts.CallExpression;
}

const CALL_ARGUMENTS = {
    register: ['name', 'config'],
    extend: ['name', 'parent', 'config'],
    override: ['name', 'config', 'index'],
} as const;

type CallArguments = Partial<Record<(typeof CALL_ARGUMENTS)[CallKind][number], ts.Expression>>;

function callArguments({ kind, call }: ComponentCall): CallArguments {
    return Object.fromEntries(CALL_ARGUMENTS[kind].map((role, position) => [role, call.arguments[position]]));
}

interface NamedComponent {
    name: string;
    where: string;
    files: ComponentFiles;
}

function namedComponent(componentCall: ComponentCall, source: ts.SourceFile, tree: SourceTree): NamedComponent {
    const where = `${source.fileName}: Component.${componentCall.kind}`;
    const { name: nameArgument, config } = callArguments(componentCall);
    const name = literalText(nameArgument);

    if (name === undefined || !config) {
        throw new Error(`${where} needs a literal component name and a component, so the snapshot can name it.`);
    }

    const specifier = lazyImport(config);

    if (specifier === undefined && !ts.isObjectLiteralExpression(config)) {
        throw new Error(`${where}('${name}') has to pass an object literal or () => import('...').`);
    }

    return {
        name,
        where: `${where}('${name}')`,
        files: componentFiles(
            specifier === undefined ? source.fileName : resolveModule(specifier, source.fileName, tree),
            tree,
        ),
    };
}

function registrationOf(
    componentCall: ComponentCall & { kind: Registration['kind'] },
    source: ts.SourceFile,
    tree: SourceTree,
    flags: FlagContext,
): Registration {
    const { kind, call } = componentCall;
    const { name, where, files } = namedComponent(componentCall, source, tree);
    const parent = kind === 'extend' ? literalText(callArguments(componentCall).parent) : null;

    if (parent === undefined) {
        throw new Error(`${where} needs the name of the extended component as a literal.`);
    }

    const { exportDoc, ...componentSource } = files;

    return {
        ...componentSource,
        ...componentDoc(exportDoc, unitDoc({ node: statementOf(call), source })),
        kind,
        name,
        extends: parent,
        registeredIn: source.fileName,
        states: guardStates(call, flags),
    };
}

function overrideIndex(index: ts.Expression | undefined, where: string): number {
    if (index === undefined || index.kind === ts.SyntaxKind.NullKeyword) {
        return 0;
    }

    const value = Number(index.getText());

    if (Number.isNaN(value)) {
        throw new Error(`${where} needs its index as a number, so the snapshot knows the order of the overrides.`);
    }

    return value;
}

function overrideOf(componentCall: ComponentCall, source: ts.SourceFile, tree: SourceTree, flags: FlagContext): Override {
    const { name, where, files } = namedComponent(componentCall, source, tree);

    return {
        target: name,
        index: overrideIndex(callArguments(componentCall).index, where),
        registeredIn: source.fileName,
        template: files.template,
        states: guardStates(componentCall.call, flags),
    };
}

function callKind(node: ts.Node): CallKind | undefined {
    if (!ts.isCallExpression(node) || !ts.isPropertyAccessExpression(node.expression)) {
        return undefined;
    }

    const { name, expression } = node.expression;

    return COMPONENT_FACTORY.test(expression.getText()) ? CALL_KINDS.find((kind) => kind === name.text) : undefined;
}

function componentCallsIn(node: ts.Node): ComponentCall[] {
    const kind = callKind(node);
    const calls: ComponentCall[] = kind && ts.isCallExpression(node) ? [{ kind, call: node }] : [];

    ts.forEachChild(node, (child) => {
        calls.push(...componentCallsIn(child));
    });

    return calls;
}

function isRegistration(call: ComponentCall): call is ComponentCall & { kind: Registration['kind'] } {
    return call.kind !== 'override';
}

/**
 * @private
 *
 * Every component registration and core override of the tree, in the order of the files and of the calls in them.
 */
export function componentCalls(tree: SourceTree, flags: FlagContext): ComponentCalls {
    const registrations: Registration[] = [];
    const overrides: Override[] = [];

    tree.files
        .filter((file) => isScriptFile(file) && COMPONENT_CALL.test(tree.read(file)))
        .forEach((file) => {
            const source = parseScript(file, tree);

            componentCallsIn(source).forEach((call) => {
                if (isRegistration(call)) {
                    registrations.push(registrationOf(call, source, tree, flags));
                } else {
                    overrides.push(overrideOf(call, source, tree, flags));
                }
            });
        });

    return {
        registrations: existingInSomeState(registrations),
        overrides: existingInSomeState(overrides),
        usedTemplates: new Set(
            [...registrations.map(markupOf), ...overrides.map(({ template }) => template)].filter(
                (template) => template !== null,
            ),
        ),
    };
}

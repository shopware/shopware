/**
 * @sw-package framework
 */

/**
 * The single structural read of the JavaScript/TypeScript files the SFC migration codemod works on.
 * Discovery is deliberately conservative: a source file that cannot be read or parsed is retained as
 * a diagnostic, while comments, strings, tests, and fixtures never become registrations.
 *
 * Only what later stages actually consume is retained. ASTs are dropped once a file is analysed, so
 * scanning the whole Administration tree does not keep thousands of them alive.
 */

import * as fs from 'fs';
import * as path from 'path';
import { parse, type ParserPlugin } from '@babel/parser';
import { traverseFast, VISITOR_KEYS } from '@babel/types';
import type * as t from '@babel/types';
import { globSync } from 'glob';
import { keyName, unwrapExpression, unwrapOptions } from './ast';

type SourceRange = {
    start: number;
    end: number;
};

type SourceDiagnostic = {
    file: string;
    /** `<stage>/<code>`, printed verbatim in the run report — data, never branched on. */
    label: string;
    message: string;
    /** The only two things a consumer asks about: does it refuse a component, does it count as an error. */
    isTemplateBinding?: boolean;
    isScanError?: boolean;
    range?: SourceRange;
};

type RegistrationKind = 'register' | 'extend' | 'override';

type RegistrationReference = {
    kind: RegistrationKind;
    name: string;
    parent?: string;
    specifier?: string;
    resolvedDir?: string;
    file: string;
    range: SourceRange;
    /** The call carries the component's options itself (`Component.register('name', { … })`) instead of loading them. */
    inline: boolean;
    /** For an inline call that is a top-level statement of its own: that statement, and the options argument in it. */
    inlineStatement?: { range: SourceRange; options: SourceRange };
};

/** An inline registration that owns no component directory, carried by call site instead. */
type InlineRegistration = {
    file: string;
    line: number;
    kind: RegistrationKind;
    name: string;
    /** Why it owns no component directory. */
    reason: string;
};

/** Where a component's Twig template lives, and the import statement that has to be removed. */
type TemplateBinding = {
    twigPath: string;
    importRange: SourceRange;
};

type ComponentSource = {
    file: string;
    /**
     * The file's source. For an inline registration, its call is rewritten in place into an
     * `export default` of the options, with every offset kept, so the conversion reads it like any
     * other component.
     */
    source: string;
    template: TemplateBinding | null;
    diagnostics: SourceDiagnostic[];
    /**
     * Set when the options come from an inline registration rather than from a default export.
     * `bootCode` names what else in the file runs at plugin boot, which a lazy registration would
     * delay until the component is first used.
     */
    inlineRegistration?: { bootCode: string | null };
};

type ComponentSourceIndex = {
    /** Every scanned file, mapped to its own scan diagnostics. */
    files: Map<string, SourceDiagnostic[]>;
    components: Map<string, ComponentSource>;
    registrationsByFile: Map<string, RegistrationReference[]>;
    registrationsByDir: Map<string, RegistrationReference[]>;
    duplicateNames: Set<string>;
    inlineRegistrations: InlineRegistration[];
    diagnostics: SourceDiagnostic[];
};

type ComponentSourceIndexOptions = {
    adminSrc?: string;
    readFile?: (file: string) => string;
};

const DEFAULT_ADMIN_SRC = path.resolve(__dirname, '../../../src');
const SOURCE_PLUGINS: ParserPlugin[] = [
    'typescript',
    'decorators-legacy',
    'classProperties',
    'dynamicImport',
    'importMeta',
    'topLevelAwait',
];
const EXCLUDED_DIRECTORY_NAMES = new Set([
    'node_modules',
    'test',
    'tests',
    'spec',
    'specs',
    '__tests__',
    'fixture',
    'fixtures',
    '__fixtures__',
    'docs',
    'technical-docs',
]);
const SPEC_OR_TEST_FILE = /(?:\.spec|\.test)\.[jt]s$/;
const INDEX_FILE = /^index\.[jt]s$/;
const STYLESHEET = /\.(?:s?css|less)$/;
const TYPE_DECLARATIONS = new Set([
    'TSTypeAliasDeclaration',
    'TSInterfaceDeclaration',
    'TSEnumDeclaration',
    'TSDeclareFunction',
    'TSModuleDeclaration',
]);
/**
 * Calls a declaration may make at plugin boot, Shopware lookups and pure built-ins: they register
 * nothing, so delaying them changes nothing. `new` counts as a call of its constructor.
 */
const INERT_CALLS = new Set([
    'Component.getComponentHelper',
    'Component.getComponentRegistry',
    'Application.getContainer',
    'Service',
    'Mixin.getByName',
    'Filter.getByName',
    'Store.get',
    'Object.freeze',
    'Set',
    'Map',
]);

function isContained(root: string, candidate: string): boolean {
    const relative = path.relative(path.resolve(root), path.resolve(candidate));

    return relative === '' || (relative !== '..' && !relative.startsWith(`..${path.sep}`) && !path.isAbsolute(relative));
}

function isExcludedSourceFile(file: string, scanRoot: string): boolean {
    const relative = path.relative(scanRoot, file);
    const parts = relative.split(path.sep);
    const basename = parts.pop() ?? '';

    return parts.some((part) => EXCLUDED_DIRECTORY_NAMES.has(part)) || SPEC_OR_TEST_FILE.test(basename);
}

/**
 * Only a registration call or a default export can make a file interesting, and both leave a literal
 * token behind. Checking for it costs a substring scan and skips parsing the vast majority of files.
 */
function mayHoldComponentSource(source: string): boolean {
    return source.includes('Component.') || source.includes('export default');
}

function rangeOf(node: t.Node): SourceRange {
    return { start: node.start as number, end: node.end as number };
}

function registrationKind(callee: t.Node): RegistrationKind | null {
    if (callee.type !== 'MemberExpression' || callee.computed || callee.property.type !== 'Identifier') {
        return null;
    }

    const kind = callee.property.name;

    if (kind !== 'register' && kind !== 'extend' && kind !== 'override') {
        return null;
    }

    const object = callee.object;

    if (object.type === 'Identifier' && object.name === 'Component') {
        return kind;
    }

    return object.type === 'MemberExpression' &&
        !object.computed &&
        object.object.type === 'Identifier' &&
        object.object.name === 'Shopware' &&
        object.property.type === 'Identifier' &&
        object.property.name === 'Component'
        ? kind
        : null;
}

function stringValue(node: t.Node | undefined): string | null {
    return node?.type === 'StringLiteral' ? node.value : null;
}

/** The module specifier of `import('x')`, `() => import('x')` and their type-wrapped forms. */
function importSpecifier(node: t.Node | undefined): string | null {
    const expression = node ? unwrapExpression(node) : null;

    if (expression?.type === 'ImportExpression') {
        return stringValue(expression.source);
    }

    if (expression?.type === 'CallExpression' && expression.callee.type === 'Import' && expression.arguments.length === 1) {
        return stringValue(expression.arguments[0]);
    }

    if (expression?.type === 'ArrowFunctionExpression' && expression.body.type !== 'BlockStatement') {
        return importSpecifier(expression.body);
    }

    return null;
}

function resolveModuleDir(
    specifier: string,
    file: string,
    scanRoot: string,
    adminSrc: string,
): { dir?: string; outsideRoot: boolean } {
    let resolved: string;

    if (specifier.startsWith('.')) {
        resolved = path.resolve(path.dirname(file), specifier);
    } else if (specifier.startsWith('src/')) {
        resolved = path.resolve(adminSrc, specifier.slice('src/'.length));
    } else {
        return { outsideRoot: false };
    }

    const moduleFile = [
        path.join(resolved, 'index.js'),
        path.join(resolved, 'index.ts'),
        `${resolved}.js`,
        `${resolved}.ts`,
    ].find((candidate) => fs.existsSync(candidate));

    if (!moduleFile) {
        return { outsideRoot: false };
    }

    const dir = path.dirname(moduleFile);

    return isContained(scanRoot, dir) ? { dir, outsideRoot: false } : { outsideRoot: true };
}

function findTemplateBinding(
    file: string,
    options: t.ObjectExpression,
    ast: t.File,
): { binding: TemplateBinding | null; diagnostics: SourceDiagnostic[] } {
    const refuse = (
        code: string,
        message: string,
        range: SourceRange,
    ): { binding: null; diagnostics: SourceDiagnostic[] } => ({
        binding: null,
        diagnostics: [
            {
                file,
                label: `template-binding/${code}`,
                message,
                isTemplateBinding: true,
                range,
            },
        ],
    });

    const templateOptions = options.properties.filter(
        (property): property is t.ObjectProperty => property.type === 'ObjectProperty' && keyName(property) === 'template',
    );

    if (templateOptions.length === 0) {
        return { binding: null, diagnostics: [] };
    }

    if (templateOptions.length > 1) {
        return refuse('template-binding-ambiguous', 'multiple template options found', {
            start: templateOptions[0].start as number,
            end: templateOptions[templateOptions.length - 1].end as number,
        });
    }

    const optionRange = rangeOf(templateOptions[0]);
    const value = unwrapExpression(templateOptions[0].value);

    if (value.type !== 'Identifier') {
        return refuse(
            'template-binding-missing',
            'template option is not a statically resolvable import binding',
            optionRange,
        );
    }

    const twigImports = ast.program.body.filter(
        (statement): statement is t.ImportDeclaration =>
            statement.type === 'ImportDeclaration' && statement.source.value.endsWith('.html.twig'),
    );
    const bound = twigImports.filter((statement) =>
        statement.specifiers.some((specifier) => specifier.local.name === value.name),
    );
    const defaultBound = bound.filter((statement) =>
        statement.specifiers.some(
            (specifier) => specifier.type === 'ImportDefaultSpecifier' && specifier.local.name === value.name,
        ),
    );

    if (defaultBound.length === 0) {
        return bound.length > 0
            ? refuse(
                  'template-binding-not-default',
                  `template binding '${value.name}' is not a default Twig import`,
                  optionRange,
              )
            : refuse(
                  'template-binding-missing',
                  `template binding '${value.name}' has no unique default Twig import`,
                  optionRange,
              );
    }

    const [statement] = defaultBound;
    const specifierText = statement.source.value;
    const importRange = rangeOf(statement);

    if (!specifierText.startsWith('.')) {
        return refuse(
            'template-path-outside-component',
            `template import '${specifierText}' is not a relative component template`,
            importRange,
        );
    }

    if (defaultBound.length > 1) {
        return refuse(
            'template-binding-ambiguous',
            `template binding '${value.name}' resolves to multiple default Twig imports`,
            optionRange,
        );
    }

    const twigPath = path.resolve(path.dirname(file), specifierText);

    if (!isContained(path.dirname(file), twigPath)) {
        return refuse(
            'template-path-outside-component',
            `template import '${specifierText}' escapes the component directory`,
            importRange,
        );
    }

    return {
        binding: { twigPath, importRange },
        diagnostics: fs.existsSync(twigPath)
            ? []
            : [
                  {
                      file,
                      label: 'template-binding/template-file-not-found',
                      message: `template file not found: ${twigPath}`,
                      isTemplateBinding: true,
                      range: importRange,
                  },
              ],
    };
}

/** The top-level statements that consist of one expression, by that expression: `x(…);` and `export default x(…);`. */
function topLevelExpressionStatements(ast: t.File): Map<t.Node, t.Statement> {
    const statements = new Map<t.Node, t.Statement>();

    for (const statement of ast.program.body) {
        if (statement.type === 'ExpressionStatement') {
            statements.set(unwrapExpression(statement.expression), statement);
        } else if (statement.type === 'ExportDefaultDeclaration') {
            statements.set(unwrapExpression(statement.declaration), statement);
        }
    }

    return statements;
}

/**
 * Rewrites an inline registration statement into an `export default` of its options. The rest of
 * the statement is blanked rather than removed, so every offset into the file stays valid — the
 * Twig import range included.
 */
function inlineOptionsAsDefaultExport(source: string, statement: { range: SourceRange; options: SourceRange }): string {
    const { range, options } = statement;

    return [
        source.slice(0, range.start),
        'export default'.padEnd(options.start - range.start),
        source.slice(options.start, options.end),
        ' '.repeat(range.end - options.end),
        source.slice(range.end),
    ].join('');
}

/** `a.b.c` for a callee written as a plain member chain, without a leading `Shopware.`. */
function calleePath(callee: t.Node): string | null {
    if (callee.type === 'Identifier') {
        return callee.name;
    }

    if (callee.type !== 'MemberExpression' || callee.computed || callee.property.type !== 'Identifier') {
        return null;
    }

    const object = calleePath(callee.object);

    if (object === null) {
        return null;
    }

    return object === 'Shopware' ? callee.property.name : `${object}.${callee.property.name}`;
}

/**
 * Whether evaluating a declaration runs code: a call or `new` not in {@link INERT_CALLS}, an
 * assignment, and the like. Function bodies and instance members only run once called, so they are
 * not searched.
 */
function runsCode(node: t.Node): boolean {
    switch (node.type) {
        case 'FunctionDeclaration':
        case 'FunctionExpression':
        case 'ArrowFunctionExpression':
        case 'ObjectMethod':
        case 'ClassMethod':
        case 'ClassPrivateMethod':
            return false;
        case 'ClassProperty':
        case 'ClassPrivateProperty':
        case 'ClassAccessorProperty':
            if (!node.static) {
                return false;
            }
            break;
        case 'CallExpression':
        case 'OptionalCallExpression':
        case 'NewExpression': {
            const callee = calleePath(node.callee);

            if (callee === null || !INERT_CALLS.has(callee)) {
                return true;
            }
            break;
        }
        case 'TaggedTemplateExpression':
        case 'ImportExpression':
        case 'AssignmentExpression':
        case 'UpdateExpression':
        case 'AwaitExpression':
        case 'YieldExpression':
            return true;
        default:
            break;
    }

    return (VISITOR_KEYS[node.type] ?? []).some((key) => {
        const child: unknown = Reflect.get(node, key);
        const children = Array.isArray(child) ? child : [child];

        return children.some((entry) => isNode(entry) && runsCode(entry));
    });
}

function isNode(value: unknown): value is t.Node {
    return typeof value === 'object' && value !== null && typeof (value as { type?: unknown }).type === 'string';
}

/**
 * What in a file runs at plugin boot besides its inline registration. A lazy registration moves the
 * whole module into the `.vue`, which only loads when the component is first used: imports with
 * bindings, stylesheets, and declarations that call nothing but {@link INERT_CALLS} are fine to delay,
 * everything else is named. An import with bindings is taken to register nothing when it loads.
 */
function bootCode(ast: t.File, file: string, registrationStatement: SourceRange): string | null {
    const fileName = path.basename(file);

    for (const statement of ast.program.body) {
        const isRegistration = statement.start === registrationStatement.start;

        if (
            statement.type === 'ExportNamedDeclaration' ||
            statement.type === 'ExportAllDeclaration' ||
            statement.type === 'ExportDefaultDeclaration'
        ) {
            return `${fileName} has exports other modules may import`;
        }

        if (isRegistration) {
            continue;
        }

        if (statement.type === 'ImportDeclaration') {
            if (statement.specifiers.length === 0 && !STYLESHEET.test(statement.source.value)) {
                return `${fileName} imports '${statement.source.value}' for its side effects at plugin boot`;
            }

            continue;
        }

        if (
            statement.type === 'FunctionDeclaration' ||
            statement.type === 'EmptyStatement' ||
            TYPE_DECLARATIONS.has(statement.type)
        ) {
            continue;
        }

        if ((statement.type !== 'VariableDeclaration' && statement.type !== 'ClassDeclaration') || runsCode(statement)) {
            return `${fileName} runs code besides the registration at plugin boot`;
        }
    }

    return null;
}

/** Why an inline registration owns no component directory, or null when it does. */
function inlineOwnershipBlocker(
    registration: RegistrationReference,
    exportDefault: t.ExportDefaultDeclaration | undefined,
): string | null {
    if (registration.kind === 'override') {
        return "Component.override config (patches another component's template)";
    }

    if (!INDEX_FILE.test(path.basename(registration.file))) {
        return 'not in an index.js or index.ts';
    }

    if (!registration.inlineStatement) {
        return 'not a top-level statement';
    }

    // `export default Component.register(…)` is the registration itself, not a second component.
    if (exportDefault && exportDefault.start !== registration.inlineStatement.range.start) {
        return 'its file has a default export of its own';
    }

    return null;
}

function extractRegistrations(
    ast: t.File,
    file: string,
    scanRoot: string,
    adminSrc: string,
): {
    registrations: RegistrationReference[];
    diagnostics: SourceDiagnostic[];
    /** The options object of each inline registration, for the template binding read off the same AST. */
    inlineOptions: Map<RegistrationReference, t.ObjectExpression>;
} {
    const registrations: RegistrationReference[] = [];
    const diagnostics: SourceDiagnostic[] = [];
    const inlineOptions = new Map<RegistrationReference, t.ObjectExpression>();
    const topLevelStatements = topLevelExpressionStatements(ast);

    traverseFast(ast, (node) => {
        if (node.type !== 'CallExpression') {
            return;
        }

        const kind = registrationKind(node.callee);

        if (!kind || node.arguments.length < 2) {
            return;
        }

        const name = stringValue(node.arguments[0]);

        if (!name) {
            return;
        }

        const parent = kind === 'extend' ? (stringValue(node.arguments[1]) ?? undefined) : undefined;
        const loader = node.arguments[kind === 'extend' ? 2 : 1];
        const specifier = importSpecifier(loader);
        const options = !specifier && loader ? unwrapOptions(loader) : null;
        const inline = options !== null;

        if (!specifier && !inline) {
            return;
        }

        const statement = inline ? topLevelStatements.get(node) : undefined;
        const reference: RegistrationReference = {
            kind,
            name,
            ...(parent ? { parent } : {}),
            ...(specifier ? { specifier } : {}),
            file,
            range: rangeOf(node),
            inline,
            ...(statement ? { inlineStatement: { range: rangeOf(statement), options: rangeOf(loader) } } : {}),
        };

        if (options) {
            inlineOptions.set(reference, options);
        }

        if (specifier) {
            const resolved = resolveModuleDir(specifier, file, scanRoot, adminSrc);

            if (resolved.dir) {
                reference.resolvedDir = resolved.dir;
            } else if (resolved.outsideRoot) {
                diagnostics.push({
                    file,
                    label: 'registration/registration-path-outside-root',
                    message: `registration import '${specifier}' resolves outside the scan root`,
                    isScanError: true,
                    range: reference.range,
                });
            }
        }

        registrations.push(reference);
    });

    return { registrations, diagnostics, inlineOptions };
}

/** Reads and parses one file, mapping every failure to a diagnostic rather than an exception. */
function parseSourceFile(
    file: string,
    readFile: (file: string) => string,
): { source: string; ast: t.File | null; diagnostics: SourceDiagnostic[] } {
    let source: string;

    try {
        source = readFile(file);
    } catch (error) {
        return {
            source: '',
            ast: null,
            diagnostics: [
                {
                    file,
                    label: 'scan/read-failed',
                    message: `could not read source: ${error instanceof Error ? error.message : String(error)}`,
                    isScanError: true,
                },
            ],
        };
    }

    if (!mayHoldComponentSource(source)) {
        return { source, ast: null, diagnostics: [] };
    }

    try {
        return { source, ast: parse(source, { sourceType: 'module', plugins: SOURCE_PLUGINS }), diagnostics: [] };
    } catch (error) {
        return {
            source,
            ast: null,
            diagnostics: [
                {
                    file,
                    label: 'scan/parse-failed',
                    message: `could not parse source: ${error instanceof Error ? error.message : String(error)}`,
                    isScanError: true,
                },
            ],
        };
    }
}

function collectComponentSourceIndex(scanRoot: string, options: ComponentSourceIndexOptions = {}): ComponentSourceIndex {
    const absoluteScanRoot = path.resolve(scanRoot);
    const adminSrc = path.resolve(options.adminSrc ?? DEFAULT_ADMIN_SRC);
    const readFile = options.readFile ?? ((file: string): string => fs.readFileSync(file, 'utf8'));
    const index: ComponentSourceIndex = {
        files: new Map(),
        components: new Map(),
        registrationsByFile: new Map(),
        registrationsByDir: new Map(),
        duplicateNames: new Set(),
        inlineRegistrations: [],
        diagnostics: [],
    };
    const dirsByName = new Map<string, Set<string>>();
    const sourceFiles = globSync('**/*.{js,ts}', {
        cwd: absoluteScanRoot,
        absolute: true,
        nodir: true,
        ignore: '**/node_modules/**',
    })
        .map((file) => path.resolve(file))
        .filter((file) => !isExcludedSourceFile(file, absoluteScanRoot))
        .sort();

    for (const file of sourceFiles) {
        const parsed = parseSourceFile(file, readFile);

        index.files.set(file, parsed.diagnostics);
        index.diagnostics.push(...parsed.diagnostics);

        if (!parsed.ast) {
            index.registrationsByFile.set(file, []);
            continue;
        }

        const extracted = extractRegistrations(parsed.ast, file, absoluteScanRoot, adminSrc);
        const exportDefault = parsed.ast.program.body.find(
            (statement): statement is t.ExportDefaultDeclaration => statement.type === 'ExportDefaultDeclaration',
        );
        const inlineComponents: RegistrationReference[] = [];

        for (const registration of extracted.registrations.filter((candidate) => candidate.inline)) {
            const blocker = inlineOwnershipBlocker(registration, exportDefault);

            if (blocker !== null) {
                index.inlineRegistrations.push({
                    file,
                    line: parsed.source.slice(0, registration.range.start).split('\n').length,
                    kind: registration.kind,
                    name: registration.name,
                    reason: blocker,
                });
                continue;
            }

            // The call holds the component itself, so the directory of its index file is the one registered.
            registration.resolvedDir = path.dirname(file);
            inlineComponents.push(registration);
        }

        // A file's component is its one inline registration or its default export. Files with neither
        // are registries or barrels; several inline registrations make the directory ambiguous.
        const inlineComponent = inlineComponents.length === 1 ? inlineComponents[0] : undefined;
        const exportOptions = exportDefault ? unwrapOptions(exportDefault.declaration) : null;
        const componentOptions = inlineComponent ? (extracted.inlineOptions.get(inlineComponent) ?? null) : exportOptions;
        const template = componentOptions
            ? findTemplateBinding(file, componentOptions, parsed.ast)
            : { binding: null, diagnostics: [] };
        const diagnostics = [...extracted.diagnostics, ...template.diagnostics];

        index.diagnostics.push(...diagnostics);
        index.registrationsByFile.set(file, extracted.registrations);

        if (inlineComponent?.inlineStatement) {
            index.components.set(file, {
                file,
                source: inlineOptionsAsDefaultExport(parsed.source, inlineComponent.inlineStatement),
                template: template.binding,
                diagnostics,
                inlineRegistration: { bootCode: bootCode(parsed.ast, file, inlineComponent.inlineStatement.range) },
            });
        } else if (exportDefault || inlineComponents.length > 0) {
            index.components.set(file, {
                file,
                source: parsed.source,
                template: template.binding,
                diagnostics,
            });
        }

        for (const registration of extracted.registrations) {
            if (!registration.resolvedDir) {
                continue;
            }

            index.registrationsByDir.set(registration.resolvedDir, [
                ...(index.registrationsByDir.get(registration.resolvedDir) ?? []),
                registration,
            ]);
            dirsByName.set(
                registration.name,
                (dirsByName.get(registration.name) ?? new Set()).add(registration.resolvedDir),
            );
        }
    }

    for (const [dir, registrations] of index.registrationsByDir) {
        if (registrations.length > 1) {
            index.diagnostics.push({
                file: registrations[0].file,
                label: 'registration/registration-ambiguous',
                message: `multiple registrations resolve to '${dir}'`,
                range: registrations[0].range,
            });
        }
    }

    for (const [name, dirs] of dirsByName) {
        if (dirs.size > 1) {
            index.duplicateNames.add(name);
        }
    }

    return index;
}

export {
    collectComponentSourceIndex,
    isContained,
    type ComponentSource,
    type ComponentSourceIndex,
    type ComponentSourceIndexOptions,
    type InlineRegistration,
    type RegistrationKind,
    type RegistrationReference,
    type SourceDiagnostic,
    type SourceRange,
    type TemplateBinding,
};

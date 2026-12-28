/**
 * @sw-package framework
 *
 * Finds the components and directives that every template can use without an import: the ones registered through
 * `Shopware.Component` and `Shopware.Directive`, and the Meteor components the Vue adapter registers.
 */
import kebabCase from 'lodash/kebabCase';
import ts from 'typescript';
import { byCodePoint } from '../generate-public-api/helpers/code-point-order';
import { createFlagContext } from '../generate-public-api/model/flag-states';
import type { FlagOptions } from '../generate-public-api/model/flag-states';
import type { Registration } from '../generate-public-api/model/model';
import { componentCalls } from '../generate-public-api/read/component-registry';
import { Declarations } from '../generate-public-api/read/declarations';
import { parseScript } from '../generate-public-api/read/modules';
import { readDirectives } from '../generate-public-api/read/registries/named-registrations';
import type { SourceTree } from '../generate-public-api/source/source-tree';

const VUE_ADAPTER = 'src/app/adapter/view/vue.adapter.ts';

const METEOR_COMPONENTS = 'meteorComponents';

const LAZY_METEOR_COMPONENTS = 'lazyMeteorComponents';

/** An export of a module, `default` for the default export. */
interface ModuleExport {
    module: string;
    name: string;
}

/**
 * @private
 *
 * A component by the name templates use. `type` is the export that holds its real type, `null` when it has none,
 * because its template is a Twig file or it changes another component at runtime.
 */
export interface GlobalComponent {
    name: string;
    type: ModuleExport | null;
}

/** @private */
export interface GlobalNames {
    components: GlobalComponent[];
    directives: string[];
}

/** `Component.extend` merges the parent in at runtime, so the type of the file alone would miss its props. */
function registeredType({ kind, language, sfc, source }: Registration): ModuleExport | null {
    return kind === 'register' && language === 'vue' ? { module: sfc ?? source, name: 'default' } : null;
}

function importsOf(source: ts.SourceFile): Map<string, ModuleExport> {
    const imports = new Map<string, ModuleExport>();

    source.statements.filter(ts.isImportDeclaration).forEach(({ importClause, moduleSpecifier }) => {
        const module = (moduleSpecifier as ts.StringLiteral).text;

        if (importClause?.name) {
            imports.set(importClause.name.text, { module, name: 'default' });
        }

        if (importClause?.namedBindings && ts.isNamedImports(importClause.namedBindings)) {
            importClause.namedBindings.elements.forEach(({ name, propertyName }) => {
                imports.set(name.text, { module, name: (propertyName ?? name).text });
            });
        }
    });

    return imports;
}

function objectNamed(name: string, source: ts.SourceFile): ts.ObjectLiteralExpression {
    let found: ts.ObjectLiteralExpression | undefined;

    const visit = (node: ts.Node): void => {
        if (ts.isVariableDeclaration(node) && node.name.getText() === name && node.initializer) {
            const value = ts.isAsExpression(node.initializer) ? node.initializer.expression : node.initializer;

            found = ts.isObjectLiteralExpression(value) ? value : found;
        }

        ts.forEachChild(node, visit);
    };

    visit(source);

    if (!found) {
        throw new Error(`${source.fileName}: no object literal ${name}, so the Meteor components are unknown.`);
    }

    return found;
}

/** The module of `() => import('…')`. */
function lazyModule(value: ts.Expression): string | undefined {
    const call = ts.isArrowFunction(value) ? value.body : value;

    if (!ts.isCallExpression(call) || call.expression.kind !== ts.SyntaxKind.ImportKeyword) {
        return undefined;
    }

    const [specifier] = call.arguments;

    return ts.isStringLiteral(specifier) ? specifier.text : undefined;
}

function meteorExport(property: ts.ObjectLiteralElementLike, imports: Map<string, ModuleExport>): ModuleExport | undefined {
    if (ts.isShorthandPropertyAssignment(property)) {
        return imports.get(property.name.text);
    }

    const module = ts.isPropertyAssignment(property) ? lazyModule(property.initializer) : undefined;

    return module === undefined ? undefined : { module, name: 'default' };
}

function meteorComponents(tree: SourceTree): GlobalComponent[] {
    const source = parseScript(VUE_ADAPTER, tree);
    const imports = importsOf(source);

    return [
        METEOR_COMPONENTS,
        LAZY_METEOR_COMPONENTS,
    ].flatMap((list) =>
        objectNamed(list, source).properties.map((property) => {
            const type = meteorExport(property, imports);

            if (!type || !property.name) {
                throw new Error(`${VUE_ADAPTER}: cannot tell which component ${property.getText()} in ${list} is.`);
            }

            // The adapter derives the name the same way
            return { name: kebabCase(property.name.getText()), type };
        }),
    );
}

/** @private The names in the order of the generated file. */
export function readGlobalNames(tree: SourceTree, options: FlagOptions): GlobalNames {
    const flags = createFlagContext(options);
    const registered = componentCalls(tree, flags).registrations.map((registration) => ({
        name: registration.name,
        type: registeredType(registration),
    }));

    // The adapter registers the Meteor components last, so they win over a registration of the same name
    const components = new Map(
        [
            ...registered,
            ...meteorComponents(tree),
        ].map((component) => [component.name, component]),
    );
    const directives = readDirectives(tree, new Declarations(tree), flags).flatMap(({ members }) =>
        members.map(({ name }) => name),
    );

    return {
        components: [...components.values()].sort((a, b) => byCodePoint(a.name, b.name)),
        directives: [...new Set(directives)].sort(byCodePoint),
    };
}

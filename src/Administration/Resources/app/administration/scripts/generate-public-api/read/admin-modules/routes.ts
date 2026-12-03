/**
 * @sw-package framework
 *
 * Reads the routes and the navigation of a module manifest. The names and paths of the routes are built as
 * `src/core/factory/module.factory.ts` builds them when it registers the module, so they are what the router
 * knows at runtime.
 */
import ts from 'typescript';
import { FLAG_STATES, perState } from '../../model/flag-states';
import type { FlagContext, FlagState } from '../../model/flag-states';
import type { Member } from '../../model/members';
import type { ModuleUnit } from '../../model/model';
import type { Declarations } from '../declarations';
import { expressionTruths } from '../flag-conditions';
import { entriesOf } from '../member-reading';
import type { Reading } from '../member-reading';
import { isFunctionNode, optionOf, returnedValues, withoutTypeSyntax } from '../script-nodes';
import type { FunctionNode } from '../script-nodes';

/** One manifest while it is read. */
interface ManifestReading {
    reading: Reading;
    declarations: Declarations;
    flags: FlagContext;
    prefix: ModuleUnit['routePrefix'];
}

type RouteDetails = Pick<Member<'route'>, 'component' | 'redirect' | 'alias' | 'privilege' | 'parentPath' | 'appSystemView'>;

type PerState<Value> = Record<FlagState, Value>;

function plainString(expression: ts.Expression | undefined): string | null {
    return expression !== undefined && ts.isStringLiteralLike(expression) ? expression.text : null;
}

/**
 * @private
 *
 * The plain string an option of the manifest holds, `null` for an option that is not set. A value the reader
 * cannot follow to a string is noted under `section`, so no option is dropped without a trace.
 */
export function literalIn(expression: ts.Expression | undefined, section: string, reading: Reading): string | null {
    const value = expression && withoutTypeSyntax(expression);

    if (value !== undefined && !ts.isStringLiteralLike(value)) {
        reading.unresolved(section, value);
    }

    return plainString(value);
}

/** The same for an option of a route in each flag state, which a check of a major flag can decide. */
function stringIn(expression: ts.Expression | undefined, { reading, flags }: ManifestReading): PerState<string | null> {
    const value = expression && withoutTypeSyntax(expression);
    const truths =
        value !== undefined && ts.isConditionalExpression(value)
            ? expressionTruths(reading.text(value.condition), flags)
            : null;

    if (value !== undefined && ts.isConditionalExpression(value) && FLAG_STATES.every((state) => truths?.[state] != null)) {
        return perState((state) => plainString(withoutTypeSyntax(truths?.[state] ? value.whenTrue : value.whenFalse)));
    }

    const literal = literalIn(value, 'routes', reading);

    return perState(() => literal);
}

/**
 * The path a route writes. The paths of its children build on it, so a path that a major flag decides is noted
 * and read as it is in the current state.
 */
function ownPathOf(route: ts.ObjectLiteralExpression, manifest: ManifestReading): string {
    const path = optionOf(route, 'path');
    const { current, major } = stringIn(path, manifest);

    if (path !== undefined && current !== major) {
        manifest.reading.unresolved('routes', path);
    }

    return current ?? '';
}

function objectOption(object: ts.ObjectLiteralExpression | undefined, name: string): ts.ObjectLiteralExpression | undefined {
    const value = object && optionOf(object, name);

    return value !== undefined && ts.isObjectLiteralExpression(value) ? value : undefined;
}

/**
 * The object a function returns: the literal behind its one `return`, also when a constant of the function holds
 * it. Whatever else the function does to that object is noted, because only the syntax of the literal is read.
 */
function returnedLiteral(fn: FunctionNode, reading: Reading): ts.ObjectLiteralExpression | null {
    const [returned, ...others] = returnedValues(fn);
    const value = returned && withoutTypeSyntax(returned);
    const statements = fn.body !== undefined && ts.isBlock(fn.body) ? [...fn.body.statements] : [];

    if (value === undefined || others.length > 0) {
        return null;
    }

    if (ts.isObjectLiteralExpression(value)) {
        return value;
    }

    const declaration = statements
        .filter(ts.isVariableStatement)
        .flatMap(({ declarationList }) => [...declarationList.declarations])
        .find(({ name }) => ts.isIdentifier(value) && ts.isIdentifier(name) && name.text === value.text);
    const literal = declaration?.initializer && withoutTypeSyntax(declaration.initializer);

    if (literal === undefined || !ts.isObjectLiteralExpression(literal)) {
        return null;
    }

    statements
        .filter((statement) => !ts.isReturnStatement(statement) && statement !== declaration?.parent.parent)
        .forEach((statement) => reading.unresolved('routes', statement));

    return literal;
}

/** The object literal an expression gives: itself, the constant it names, or what a function of the file returns. */
function objectBehind(
    expression: ts.Expression | undefined,
    { reading, declarations }: ManifestReading,
): ts.ObjectLiteralExpression | null {
    if (expression === undefined) {
        return null;
    }

    const { node, source } = declarations.valueOf(expression, reading.source);

    if (source !== reading.source) {
        return null;
    }

    if (ts.isObjectLiteralExpression(node)) {
        return node;
    }

    const called = ts.isCallExpression(node) ? declarations.valueOf(node.expression, source) : undefined;

    return called !== undefined && called.source === source && isFunctionNode(called.node)
        ? returnedLiteral(called.node, reading)
        : null;
}

/** `{ name: 'sw.order.index' }` redirects to that route, a string to that path. */
function redirectTarget(redirect: ts.Expression | undefined, manifest: ManifestReading): PerState<string | null> {
    const target = redirect !== undefined && ts.isObjectLiteralExpression(redirect) ? optionOf(redirect, 'name') : redirect;

    return stringIn(target, manifest);
}

/** The factory prefixes the alias of a top-level route like its path, and leaves the one of a child as it is. */
function aliasOf(alias: string | null, parent: Member<'route'> | null, coreRoute: boolean, prefix: string): string | null {
    return alias === null || alias === '' || parent !== null || coreRoute ? alias : `/${prefix}/${alias}`;
}

function detailsIn(
    route: ts.ObjectLiteralExpression,
    place: { parent: Member<'route'> | null; coreRoute: boolean },
    manifest: ManifestReading,
): PerState<RouteDetails> {
    const meta = objectOption(route, 'meta');
    const components = objectOption(route, 'components');
    const appSystem = objectOption(meta, 'appSystem');
    const component = stringIn(optionOf(route, 'component'), manifest);
    const defaultComponent = stringIn(components && optionOf(components, 'default'), manifest);
    const redirect = redirectTarget(optionOf(route, 'redirect'), manifest);
    const alias = stringIn(optionOf(route, 'alias'), manifest);
    const privilege = stringIn(meta && optionOf(meta, 'privilege'), manifest);
    const parentPath = stringIn(meta && optionOf(meta, 'parentPath'), manifest);
    const appSystemView = stringIn(appSystem && optionOf(appSystem, 'view'), manifest);

    return perState((state) => ({
        component: component[state] ?? defaultComponent[state],
        redirect: redirect[state],
        alias: aliasOf(alias[state], place.parent, place.coreRoute, manifest.prefix.path),
        privilege: privilege[state],
        parentPath: parentPath[state],
        appSystemView: appSystemView[state],
    }));
}

/** One member for both flag states, or one per state when a major flag decides something about the route. */
function perDetails(route: Omit<Member<'route'>, keyof RouteDetails>, details: PerState<RouteDetails>): Member<'route'>[] {
    const isSame = JSON.stringify(details.current) === JSON.stringify(details.major);

    return isSame
        ? [{ ...route, ...details.current }]
        : FLAG_STATES.map((state) => ({ ...route, ...details[state], states: perState((other) => other === state) }));
}

function readRoute(
    key: string,
    member: ts.ObjectLiteralElementLike,
    parent: Member<'route'> | null,
    manifest: ManifestReading,
): Member<'route'>[] {
    const { reading, prefix } = manifest;
    const route = objectBehind(ts.isPropertyAssignment(member) ? member.initializer : undefined, manifest);

    if (route === null) {
        reading.unresolved('routes', member);

        return [];
    }

    const coreRoute = optionOf(route, 'coreRoute')?.kind === ts.SyntaxKind.TrueKeyword;
    const ownPath = ownPathOf(route, manifest);
    const withPrefix = coreRoute ? ownPath : `/${prefix.path}/${ownPath}`;
    const routes = perDetails(
        {
            kind: 'route',
            ...reading.common(`${parent?.name ?? prefix.name}.${key}`, member),
            path: parent === null ? withPrefix : `${parent.path}/${ownPath}`,
            ancestors: parent === null ? [] : [...parent.ancestors, parent.name],
            coreRoute,
            hasPropsMapper: optionOf(route, 'props') !== undefined,
        },
        detailsIn(route, { parent, coreRoute }, manifest),
    );

    return [...routes, ...readRoutes(optionOf(route, 'children'), routes[0], manifest)];
}

/** The routes an option holds by their keys, each with the routes below it. */
function readRoutes(
    option: ts.Expression | undefined,
    parent: Member<'route'> | null,
    manifest: ManifestReading,
): Member<'route'>[] {
    const routes = objectBehind(option, manifest);

    if (routes === null) {
        if (option !== undefined) {
            manifest.reading.unresolved('routes', option);
        }

        return [];
    }

    return entriesOf(routes, 'routes', manifest.reading).flatMap(({ name, member }) =>
        readRoute(name, member, parent, manifest),
    );
}

/**
 * @private
 *
 * The routes of the manifest on every level, each under its full name.
 */
export function moduleRoutes(manifest: ts.ObjectLiteralExpression, context: ManifestReading): Member<'route'>[] {
    return readRoutes(optionOf(manifest, 'routes'), null, context);
}

/**
 * @private
 *
 * The entries of the navigation that have an id. An entry without one is nothing a plugin can name.
 */
export function moduleNavigation(manifest: ts.ObjectLiteralExpression, reading: Reading): Member<'navigation'>[] {
    const navigation = optionOf(manifest, 'navigation');

    if (navigation === undefined) {
        return [];
    }

    if (!ts.isArrayLiteralExpression(navigation)) {
        reading.unresolved('navigation', navigation);

        return [];
    }

    return navigation.elements.flatMap((entry): Member<'navigation'>[] => {
        if (!ts.isObjectLiteralExpression(entry)) {
            reading.unresolved('navigation', entry);

            return [];
        }

        const option = (name: string): string | null => literalIn(optionOf(entry, name), 'navigation', reading);
        const id = option('id');

        return id === null
            ? []
            : [
                  {
                      kind: 'navigation',
                      ...reading.common(id, entry),
                      path: option('path'),
                      parent: option('parent'),
                      privilege: option('privilege'),
                  },
              ];
    });
}

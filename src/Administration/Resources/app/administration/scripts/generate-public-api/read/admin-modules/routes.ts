/**
 * @sw-package framework
 *
 * Reads the routes and the navigation of a module manifest. The names and paths of the routes are built as
 * `src/core/factory/module.factory.ts` builds them when it registers the module, so they are what the router
 * knows at runtime.
 */
import ts from 'typescript';
import { BOTH_STATES, existingIn, FLAG_STATES, perState } from '../../model/flag-states';
import type { FlagContext, FlagState, FlagStates } from '../../model/flag-states';
import type { Member } from '../../model/members';
import type { ModuleUnit } from '../../model/model';
import type { Declarations } from '../declarations';
import { expressionTruths } from '../flag-conditions';
import { entriesOf } from '../member-reading';
import type { Reading } from '../member-reading';
import { isFunctionNode, memberName, returnedValues, withoutTypeSyntax } from '../script-nodes';
import type { FunctionNode } from '../script-nodes';

/** What reading the routes of one manifest needs. */
interface RouteContext {
    reading: Reading;
    declarations: Declarations;
    flags: FlagContext;
    prefix: ModuleUnit['routePrefix'];
}

type RouteDetails = Pick<Member<'route'>, 'component' | 'redirect' | 'alias' | 'privilege' | 'parentPath' | 'appSystemView'>;

type PerState<Value> = Record<FlagState, Value>;

function isUnset(expression: ts.Expression): boolean {
    return expression.kind === ts.SyntaxKind.NullKeyword || (ts.isIdentifier(expression) && expression.text === 'undefined');
}

/**
 * The plain string an expression of the manifest is, `null` for an option that is not set. A value the reader
 * cannot follow to a string is noted under `section`, so no option is dropped without a trace.
 */
function literalIn(expression: ts.Expression | undefined, section: string, reading: Reading): string | null {
    const value = expression && withoutTypeSyntax(expression);

    if (value === undefined || isUnset(value)) {
        return null;
    }

    if (!ts.isStringLiteralLike(value)) {
        reading.unresolved(section, value);

        return null;
    }

    return value.text;
}

/**
 * What an object of the manifest writes under `name`. Only what the object writes itself is read, so an option
 * that it takes over from a variable of the same name is noted under `section`.
 */
function writtenIn(
    object: ts.ObjectLiteralExpression | undefined,
    name: string,
    section: string,
    reading: Reading,
): ts.Expression | undefined {
    const member = object?.properties.find((candidate) => memberName(candidate) === name);

    if (member !== undefined && ts.isShorthandPropertyAssignment(member)) {
        reading.unresolved(section, member);
    }

    return member !== undefined && ts.isPropertyAssignment(member) ? member.initializer : undefined;
}

/**
 * @private
 *
 * The plain string an object of the manifest writes under `name`.
 */
export function optionString(
    object: ts.ObjectLiteralExpression,
    name: string,
    section: string,
    reading: Reading,
): string | null {
    return literalIn(writtenIn(object, name, section, reading), section, reading);
}

/**
 * @private
 *
 * A spread can bring in any option, so it is noted in every object that is read.
 */
export function noteSpreads(object: ts.ObjectLiteralExpression, section: string, reading: Reading): void {
    object.properties.filter(ts.isSpreadAssignment).forEach((member) => reading.unresolved(section, member));
}

/**
 * What `read` gives for an option, with the flag states in which it applies. A check of a major flag can decide
 * between two values, and each of them is read once.
 */
function branchesOf<Value>(
    expression: ts.Expression | undefined,
    { reading, flags }: RouteContext,
    read: (branch: ts.Expression | undefined) => Value,
): { value: Value; states: FlagStates }[] {
    const value = expression && withoutTypeSyntax(expression);
    const truths =
        value !== undefined && ts.isConditionalExpression(value)
            ? expressionTruths(reading.text(value.condition), flags)
            : null;

    if (value === undefined || !ts.isConditionalExpression(value) || FLAG_STATES.some((state) => truths?.[state] == null)) {
        return [{ value: read(value), states: BOTH_STATES }];
    }

    const branches = perState((state) => (truths?.[state] ? value.whenTrue : value.whenFalse));

    return [...new Set(Object.values(branches))].map((branch) => ({
        value: read(branch),
        states: perState((state) => branches[state] === branch),
    }));
}

/** What `read` gives for an option in each flag state. */
function perBranch<Value>(
    expression: ts.Expression | undefined,
    context: RouteContext,
    read: (branch: ts.Expression | undefined) => Value,
): PerState<Value> {
    const branches = branchesOf(expression, context, read);

    return perState((state) => branches.find(({ states }) => states[state])?.value as Value);
}

function stringPerState(expression: ts.Expression | undefined, context: RouteContext): PerState<string | null> {
    return perBranch(expression, context, (branch) => literalIn(branch, 'routes', context.reading));
}

/**
 * The path a route writes. The paths of its children build on it, so a path that a major flag decides is noted
 * and read as it is in the current state.
 */
function ownPathOf(route: ts.ObjectLiteralExpression, context: RouteContext): string {
    const path = writtenIn(route, 'path', 'routes', context.reading);
    const { current, major } = stringPerState(path, context);

    if (path !== undefined && current !== major) {
        context.reading.unresolved('routes', path);
    }

    return current ?? '';
}

/** The object literal an option holds. Another value is noted, because nothing in it is read. */
function objectOption(
    object: ts.ObjectLiteralExpression | undefined,
    name: string,
    reading: Reading,
): ts.ObjectLiteralExpression | undefined {
    const option = writtenIn(object, name, 'routes', reading);
    const value = option && withoutTypeSyntax(option);

    if (value === undefined || isUnset(value)) {
        return undefined;
    }

    if (!ts.isObjectLiteralExpression(value)) {
        reading.unresolved('routes', value);

        return undefined;
    }

    noteSpreads(value, 'routes', reading);

    return value;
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
    { reading, declarations }: RouteContext,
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
function redirectTarget(redirect: ts.Expression | undefined, context: RouteContext): PerState<string | null> {
    return perBranch(redirect, context, (branch) => {
        const value = branch && withoutTypeSyntax(branch);
        const target =
            value !== undefined && ts.isObjectLiteralExpression(value)
                ? writtenIn(value, 'name', 'routes', context.reading)
                : value;

        return literalIn(target, 'routes', context.reading);
    });
}

/** The factory prefixes the alias of a top-level route like its path, and leaves the one of a child as it is. */
function aliasOf(alias: string | null, parent: Member<'route'> | null, coreRoute: boolean, prefix: string): string | null {
    return alias === null || alias === '' || parent !== null || coreRoute ? alias : `/${prefix}/${alias}`;
}

function detailsIn(
    route: ts.ObjectLiteralExpression,
    place: { parent: Member<'route'> | null; coreRoute: boolean },
    context: RouteContext,
): PerState<RouteDetails> {
    const { reading } = context;
    const meta = objectOption(route, 'meta', reading);
    const components = objectOption(route, 'components', reading);
    const appSystem = objectOption(meta, 'appSystem', reading);
    const option = (object: ts.ObjectLiteralExpression | undefined, name: string): PerState<string | null> =>
        stringPerState(writtenIn(object, name, 'routes', reading), context);
    const component = option(route, 'component');
    const defaultComponent = option(components, 'default');
    const redirect = redirectTarget(writtenIn(route, 'redirect', 'routes', reading), context);
    const alias = option(route, 'alias');
    const privilege = option(meta, 'privilege');
    const parentPath = option(meta, 'parentPath');
    const appSystemView = option(appSystem, 'view');

    return perState((state) => ({
        component: component[state] ?? defaultComponent[state],
        redirect: redirect[state],
        alias: aliasOf(alias[state], place.parent, place.coreRoute, context.prefix.path),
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
    context: RouteContext,
): Member<'route'>[] {
    const { reading, prefix } = context;
    const route = objectBehind(ts.isPropertyAssignment(member) ? member.initializer : undefined, context);

    if (route === null) {
        reading.unresolved('routes', member);

        return [];
    }

    noteSpreads(route, 'routes', reading);

    const coreRoute = writtenIn(route, 'coreRoute', 'routes', reading)?.kind === ts.SyntaxKind.TrueKeyword;
    const ownPath = ownPathOf(route, context);
    const withPrefix = coreRoute ? ownPath : `/${prefix.path}/${ownPath}`;
    const common = reading.common(`${parent?.name ?? prefix.name}.${key}`, member);
    const routes = perDetails(
        {
            kind: 'route',
            ...common,
            // A child renders inside its parent, so plugin code cannot use it without the parent.
            isPrivate: common.isPrivate || parent?.isPrivate === true,
            path: parent === null ? withPrefix : `${parent.path}/${ownPath}`,
            ancestors: parent === null ? [] : [...parent.ancestors, parent.name],
            coreRoute,
            hasPropsMapper: route.properties.some((option) => memberName(option) === 'props'),
        },
        detailsIn(route, { parent, coreRoute }, context),
    );

    return [...routes, ...readRoutes(writtenIn(route, 'children', 'routes', reading), routes[0], context)];
}

function routesIn(
    option: ts.Expression | undefined,
    parent: Member<'route'> | null,
    context: RouteContext,
): Member<'route'>[] {
    const routes = objectBehind(option, context);

    if (routes === null) {
        if (option !== undefined && !isUnset(option)) {
            context.reading.unresolved('routes', option);
        }

        return [];
    }

    return entriesOf(routes, 'routes', context.reading).flatMap(({ name, member }) =>
        readRoute(name, member, parent, context),
    );
}

/**
 * The routes an option holds by their keys, each with the routes below it. A check of a major flag can decide
 * between two sets of routes, and each route exists in the flag states of its set.
 */
function readRoutes(
    option: ts.Expression | undefined,
    parent: Member<'route'> | null,
    context: RouteContext,
): Member<'route'>[] {
    return branchesOf(option, context, (branch) => routesIn(branch, parent, context)).flatMap(({ value, states }) =>
        existingIn(states, value),
    );
}

/**
 * @private
 *
 * The routes of the manifest on every level, each under its full name.
 */
export function moduleRoutes(manifest: ts.ObjectLiteralExpression, context: RouteContext): Member<'route'>[] {
    return readRoutes(writtenIn(manifest, 'routes', 'routes', context.reading), null, context);
}

/**
 * @private
 *
 * The entries of the navigation that have an id. An entry without one is nothing a plugin can name.
 */
export function moduleNavigation(manifest: ts.ObjectLiteralExpression, reading: Reading): Member<'navigation'>[] {
    const navigation = writtenIn(manifest, 'navigation', 'navigation', reading);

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

        noteSpreads(entry, 'navigation', reading);

        const option = (name: string): string | null => optionString(entry, name, 'navigation', reading);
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

/**
 * @sw-package framework
 *
 * Keeps the tests of deprecated code in the shape the major relies on, see
 * `adr/2026-08-06-administration-jest-feature-flag-helpers.md`: the major deletes every `it.deprecated(<major>)` test
 * by its marker, and no other test uses what the major deletes. A test declares the major flag with the flag helpers
 * instead of faking, setting or checking it by hand, and an `it.deprecated` test asserts the deprecation it reads.
 *
 * What a test uses is known by name, for the deprecated members with a runtime guard of the units whose source sits
 * in the spec's home directory. What a mounted component renders below it stays Jest's job.
 */

const { stringValue } = require('./upgrade-helpers/component-tags');
const { deprecationIndexFor, relativePath } = require('./utils/deprecation-index');
const { unwrap, featureCheckOf, majorVersionOf, isAtOrBefore } = require('./utils/flag-conditions');
const { isFunction, leadingMarkerVersions } = require('./utils/script-markers');
const { staticName, fileMarkerVersions } = require('./utils/script-scopes');
const { subjectUnitsOf, jestTestOf } = require('./utils/spec-files');

/** A named feature flag, like `DOCUMENT_GENERATION_REWORK`. A major flag matches it too, so check that first. */
const NAMED_FLAG = /^[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+$/;

/** The operators of a comparison that answers `true` for every flag but the one it names. */
const NEGATED_COMPARISONS = new Set([
    '!==',
    '!=',
]);

/** The keys under which a mount provides or mocks the feature service. */
const FEATURE_KEYS = new Set([
    'feature',
    '$feature',
]);

/** The objects whose `activeFeatureFlags` the Jest setup and the flag helpers own. */
const GLOBAL_OBJECTS = new Set([
    'global',
    'globalThis',
    'window',
]);

/** The methods of a Jest mock that replace what the spied function returns. */
const MOCK_METHODS = new Set([
    'mockImplementation',
    'mockImplementationOnce',
    'mockReturnValue',
    'mockReturnValueOnce',
]);

/** The Jest hooks whose function runs before the tests of their `describe()`, or of the file at its top level. */
const SETUP_HOOKS = new Set([
    'beforeEach',
    'beforeAll',
]);

/** The calls that build a component for a mount, with the component name as their first argument. */
const COMPONENT_BUILDERS = new Set([
    'wrapTestComponent',
    'Component.build',
    'Shopware.Component.build',
]);

/**
 * The statement a call stands in, which its marker goes above.
 */
function statementOf(call) {
    return call.parent.type === 'ExpressionStatement' ? call.parent : call;
}

/**
 * Whether `node` is a `describe()` call with a function, also `describe.each(rows)(…)` or `describe.only(…)`.
 */
function isDescribeCall(node) {
    let callee = node.type === 'CallExpression' ? node.callee : null;

    while (callee?.type === 'MemberExpression' || callee?.type === 'CallExpression') {
        callee = callee.type === 'MemberExpression' ? callee.object : callee.callee;
    }

    return callee?.type === 'Identifier' && callee.name === 'describe';
}

/**
 * The flag of a test helper for a major version, like `v6.8.0.0` for `v6.8.0`.
 */
function helperFlag(version) {
    return `${version}.0`;
}

/**
 * Whether the source of `outer` holds `inner`.
 */
function holds(outer, inner) {
    return inner.range[0] >= outer.range[0] && inner.range[1] <= outer.range[1];
}

/**
 * The function of a `beforeEach()` or `beforeAll()` call, `null` for any other call.
 */
function setupHookBodyOf(call) {
    const isHook = call.callee.type === 'Identifier' && SETUP_HOOKS.has(call.callee.name);

    return isHook ? (call.arguments.find(isFunction) ?? null) : null;
}

/**
 * Where a hook runs before every test: the function it is registered in, like the callback of its `describe()`, or
 * the whole file at its top level.
 */
function hookScopeOf(sourceCode, call) {
    return sourceCode.getAncestors(call).findLast(isFunction) ?? sourceCode.ast;
}

/**
 * An empty record of what the code in `body`, of a test or a hook, touches, calls, builds and asserts.
 */
function recordOf(call, body) {
    return { call, body, touches: [], callees: new Set(), builds: new Set(), asserts: false };
}

/**
 * Whether `node` is the value a function returns: the body of an arrow function or the argument of a `return`.
 */
function isReturnedValue(node) {
    const { parent } = node;

    return (
        (parent.type === 'ArrowFunctionExpression' && parent.body === node) ||
        (parent.type === 'ReturnStatement' && parent.argument === node)
    );
}

/**
 * Calls `visit` for `node` and every node below it.
 */
function forEachNode(sourceCode, node, visit) {
    visit(node);

    (sourceCode.visitorKeys[node.type] ?? [])
        .flatMap((key) => node[key])
        .filter((child) => typeof child?.type === 'string')
        .forEach((child) => forEachNode(sourceCode, child, visit));
}

/**
 * The flag literals that `node` holds, in strings and in object keys, as `{ majors, named, allBut }`. `allBut` holds
 * the flags of a returned comparison like `(flag) => flag !== 'DOCUMENT_GENERATION_REWORK'`, which answers every other
 * flag with `true`.
 */
function flagLiteralsIn(sourceCode, node) {
    const flags = { majors: [], named: [], allBut: [] };

    forEachNode(sourceCode, node, (current) => {
        const text = current.type === 'Property' && !current.computed ? (current.key.name ?? null) : stringValue(current);

        if (text !== null && majorVersionOf(text)) {
            flags.majors.push(text);
        } else if (text !== null && NAMED_FLAG.test(text)) {
            flags.named.push(text);
        }

        if (current.type === 'BinaryExpression' && NEGATED_COMPARISONS.has(current.operator) && isReturnedValue(current)) {
            const sides = [
                current.left,
                current.right,
            ].map(stringValue);

            flags.allBut.push(...sides.filter((side) => side !== null && NAMED_FLAG.test(side)));
        }
    });

    return flags;
}

/**
 * Whether a fake of the feature service, or a list of active flags, decides a major flag: it names one, it answers
 * every flag but a named one with `true`, or, unless it is a list, it names no flag at all and answers the major like
 * any other flag. A fake or a list that decides only named flags, and an empty list, stay allowed.
 */
function decidesMajor(sourceCode, node) {
    const { majors, named, allBut } = flagLiteralsIn(sourceCode, node);

    if (majors.length > 0 || allBut.length > 0) {
        return true;
    }

    return node.type !== 'ArrayExpression' && named.length === 0;
}

/**
 * The outermost expression of a call chain that starts with `node`, like the whole
 * `jest.spyOn(Feature, 'isActive').mockReturnValue(true)` for its `spyOn()` call.
 */
function chainOf(node) {
    let current = node;

    while (
        (current.parent.type === 'MemberExpression' && current.parent.object === current) ||
        (current.parent.type === 'CallExpression' && current.parent.callee === current)
    ) {
        current = current.parent;
    }

    return current;
}

/**
 * Whether a call chain replaces what the spied function returns, like `.mockReturnValue(true)`.
 */
function mocksResult(chain) {
    for (let current = chain; current; current = current.callee?.object ?? current.object) {
        if (current.type === 'CallExpression' && MOCK_METHODS.has(current.callee.property?.name)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether `call` is a positive `expect(…).toHaveTriggered(…)`, which asserts a deprecation of the test.
 */
function assertsDeprecation(call) {
    const { callee } = call;

    return (
        callee.type === 'MemberExpression' &&
        callee.property.name === 'toHaveTriggered' &&
        callee.object.type === 'CallExpression' &&
        callee.object.callee.name === 'expect'
    );
}

/**
 * The deprecated members with a runtime guard of `units`, by name, as `{ unit, section, member }`. Props are left
 * out: a test passes them, which the deprecation plugin reports on the mount.
 */
function guardedMembersOf(units) {
    const members = new Map();

    units.forEach((unit) => {
        Object.entries(unit.members)
            .filter(([section]) => section !== 'props')
            .forEach(([section, sectionMembers]) => {
                Object.entries(sectionMembers)
                    .filter(([name, member]) => member.guard && !members.has(name))
                    .forEach(([name, member]) => members.set(name, { unit: unit.name, kind: unit.kind, section, member }));
            });
    });

    return members;
}

/**
 * How a report names a member, like `` `sw-order-list.getDelivery()` `` for a method.
 */
function memberLabel(found, name) {
    const called = [
        'methods',
        'actions',
    ].includes(found.section);

    return `\`${found.unit}.${name}${called ? '()' : ''}\``;
}

/**
 * Whether a test still runs once the major `version` has removed what the test uses: every test does, except an
 * `it.deprecated()` test that goes with that major or an earlier one.
 */
function outlives(test, version) {
    const [flag] = test.flags;

    if (test.kind !== 'deprecated') {
        return true;
    }

    // A flag lint cannot read says nothing about when the test goes.
    if (!flag) {
        return false;
    }

    const removedWith = majorVersionOf(flag);

    return removedWith === null || !isAtOrBefore(removedWith, version);
}

/**
 * The major flag of `it.activeFeatureFlags([…])` that activates the major `version` or a later one, `null` when the
 * test is no such test.
 */
function activatingFlag(test, version) {
    if (test.kind !== 'activeFeatureFlags') {
        return null;
    }

    return test.flags.find((flag) => flag && majorVersionOf(flag) && isAtOrBefore(version, majorVersionOf(flag))) ?? null;
}

/**
 * Whether `node` is a mounted component, like `wrapper.vm` or `(wrapper.vm as any)`, whose members a test reads.
 */
function isComponentInstance(node) {
    const instance = unwrap(node);

    if (instance?.type === 'Identifier') {
        return instance.name === 'vm';
    }

    return instance?.type === 'MemberExpression' && !instance.computed && instance.property.name === 'vm';
}

/**
 * The deprecated member `name` of `members` that `object.name` reaches: a member of a component only through a
 * mounted component, a member of a service, store or global through any object. `null` otherwise.
 */
function memberReachedBy(members, object, name) {
    const found = members.get(name);

    return found && (found.kind !== 'component' || isComponentInstance(object)) ? found : null;
}

/**
 * Where a deprecated member that a test touches is declared, `{ name, found, how }`, for a read, a call, an
 * assignment or a `spyOn()`. `how` is `read` for a read or a call, which runs its guard. `null` when `node` touches
 * none.
 */
function touchOf(members, node) {
    if (node.type === 'MemberExpression' && !node.computed) {
        const found = memberReachedBy(members, node.object, node.property.name);
        const isAssigned = node.parent.type === 'AssignmentExpression' && node.parent.left === node;

        return found ? { name: node.property.name, found, how: isAssigned ? 'assign' : 'read' } : null;
    }

    const isSpy = node.type === 'CallExpression' && staticName(node.callee)?.endsWith('spyOn');
    const [object, method] = isSpy ? node.arguments : [];
    const found = isSpy ? memberReachedBy(members, object, stringValue(method)) : null;

    return found ? { name: stringValue(method), found, how: 'spy' } : null;
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description:
                'Tests of deprecated code are `it.deprecated()` tests with a marker, and declare major flags with the ' +
                'flag helpers',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/src/Administration/Resources/app/administration/technical-docs/07-testing/01-overview.md#feature-flags',
        },

        schema: [],

        messages: {
            markerMissing:
                "`it.deprecated('{{flag}}')` needs a marker directly above it, so the major finds the test: " +
                '`// @deprecated tag:{{version}} - The test will be removed with …`.',
            markerVersion:
                "The marker above `it.deprecated('{{flag}}')` names {{found}}, but the test goes with {{version}}. " +
                'Write `@deprecated tag:{{version}}`.',
            plainTouches:
                'This test uses {{what}}, which {{version}} removes, so it breaks there. ' +
                "Test the deprecated behaviour in an `it.deprecated('{{flag}}')` test with its marker, and keep this " +
                'test on what stays.',
            majorTouches:
                'This test activates {{activeFlag}}, but uses {{what}}, which {{version}} removes. ' +
                "Test the deprecated behaviour in an `it.deprecated('{{flag}}')` test with its marker, and keep this " +
                'test on what stays.',
            unasserted:
                'This test reads the deprecated {{what}} without asserting it. ' +
                "Add `expect(deprecations).toHaveTriggered('…')` with the start of its message.",
            localFeatureMock:
                'This local feature fake decides the major flags for the mounted component, where the flag helpers ' +
                'cannot change them. Remove it and declare the major flag on the test with `it.activeFeatureFlags([…])` ' +
                'or `it.deprecated(…)`.',
            manualFlag:
                '{{what}} sets the major flags by hand, around the flag helpers. ' +
                'Declare the major flag on the test with `it.activeFeatureFlags([…])` or `it.deprecated(…)` instead.',
            flagCheck:
                "This test checks {{flag}} itself. Split it into an `it.activeFeatureFlags(['{{flag}}'])` and an " +
                "`it.deprecated('{{flag}}')` test.",
            deprecatedSubjectPlain:
                'This test mounts `<{{component}}>`, which {{version}} removes, so it breaks there. ' +
                "Make it an `it.deprecated('{{flag}}')` test with its marker.",
        },
    },

    create(context) {
        const { sourceCode } = context;
        const filename = context.physicalFilename ?? context.filename;
        const index = deprecationIndexFor(filename);
        const subjects = index ? subjectUnitsOf(index, relativePath(index.root, filename)) : [];
        const members = guardedMembersOf(subjects);
        const deprecatedComponents = new Map(
            subjects
                .filter((unit) => unit.kind === 'component' && unit.guard)
                .map((unit) => [
                    unit.name,
                    unit.guard.version,
                ]),
        );
        const fileMarkers = fileMarkerVersions(sourceCode);
        // The tests and setup hooks around the visited node, innermost last, each with its record.
        const open = [];
        const finishedTests = [];
        const finishedHooks = [];
        const mountersByName = new Map();
        const reported = new Set();
        let allowsDeprecations = false;

        /**
         * Reports a problem of `check` at a node only the first time, for a use in a hook that several tests run.
         */
        function reportOnce(check, descriptor) {
            const key = `${check}:${descriptor.node.range.join(':')}`;

            if (!reported.has(key)) {
                reported.add(key);
                context.report(descriptor);
            }
        }

        /**
         * A test's record with what the `beforeEach()` and `beforeAll()` hooks around it touch, call and build, since
         * they run for the test. `loggedTouches` leaves out the `beforeAll()` touches, which run before the setup's
         * `beforeEach()` starts the deprecation log of the test.
         */
        function withSetupHooks(current) {
            const hooks = finishedHooks.filter((hook) => holds(hook.scope, current.call));
            const eachHooks = hooks.filter(({ hook }) => hook === 'beforeEach');

            return {
                ...current,
                touches: [
                    ...current.touches,
                    ...hooks.flatMap((hook) => hook.touches),
                ],
                loggedTouches: [
                    ...current.touches,
                    ...eachHooks.flatMap((hook) => hook.touches),
                ],
                callees: new Set([
                    ...current.callees,
                    ...hooks.flatMap((hook) => [...hook.callees]),
                ]),
                builds: new Set([
                    ...current.builds,
                    ...hooks.flatMap((hook) => [...hook.builds]),
                ]),
            };
        }

        /**
         * Reports an `it.deprecated(<major>)` test without a marker of that major directly above it or above a
         * `describe()` around it, unless the file header marks that major.
         */
        function checkMarker(call, test) {
            const [flag] = test.flags;
            const version = flag ? majorVersionOf(flag) : null;

            if (version === null || fileMarkers.includes(version)) {
                return;
            }

            const versions = [
                call,
                ...sourceCode.getAncestors(call).filter(isDescribeCall),
            ].flatMap((holder) => leadingMarkerVersions(sourceCode, statementOf(holder)));

            if (versions.length === 0) {
                context.report({ node: call.callee, messageId: 'markerMissing', data: { flag, version } });
            } else if (!versions.includes(version)) {
                const data = { flag, version, found: versions.join(', ') };

                context.report({ node: call.callee, messageId: 'markerVersion', data });
            }
        }

        /**
         * Reports the first use of each deprecated member that a test or its hooks make, when the test outlives its
         * removal.
         */
        function reportTouches(current) {
            current.touches.forEach(({ node, name, found }) => {
                const { version } = found.member.guard;

                if (!outlives(current.test, version)) {
                    return;
                }

                const activeFlag = activatingFlag(current.test, version);
                const data = { what: memberLabel(found, name), version, flag: helperFlag(version), activeFlag };

                reportOnce('touch', { node, messageId: activeFlag ? 'majorTouches' : 'plainTouches', data });
            });
        }

        /**
         * Reports the first read of a public deprecated member in an `it.deprecated(<major>)` test or its
         * `beforeEach()` that the test does not assert. A spec that allows deprecations of its own code with
         * `allowDeprecation()` needs no assertion.
         */
        function reportUnasserted(current) {
            const read = current.loggedTouches.find(({ how, found }) => how === 'read' && !found.member.private);
            const isMajorTest = current.test.kind === 'deprecated' && majorVersionOf(current.test.flags[0] ?? '');

            if (isMajorTest && read && !current.asserts && !allowsDeprecations) {
                const data = { what: memberLabel(read.found, read.name) };

                reportOnce('unasserted', { node: read.node, messageId: 'unasserted', data });
            }
        }

        /**
         * The components a test or its hooks build, directly or through the named functions of the file they call.
         */
        function mountedBy(current) {
            return [
                ...current.builds,
                ...[...current.callees].flatMap((callee) => mountersByName.get(callee) ?? []),
            ];
        }

        /**
         * Reports a test that mounts a deprecated component of the spec when the test outlives the component.
         */
        function reportMounts(current) {
            const mounted = mountedBy(current).find(
                (name) => deprecatedComponents.has(name) && outlives(current.test, deprecatedComponents.get(name)),
            );

            if (mounted) {
                const version = deprecatedComponents.get(mounted);
                const data = { component: mounted, version, flag: helperFlag(version) };

                context.report({ node: current.call.callee, messageId: 'deprecatedSubjectPlain', data });
            }
        }

        /**
         * The record of the test or setup hook whose function holds `node`, `null` outside of every one.
         */
        function recordAround(node) {
            const current = open.at(-1);

            return current && holds(current.body, node) ? current : null;
        }

        /**
         * Notes what a call inside a test or a hook calls, builds or asserts.
         */
        function noteCall(current, call) {
            const callee = staticName(call.callee);

            if (COMPONENT_BUILDERS.has(callee) && stringValue(call.arguments[0])) {
                current.builds.add(stringValue(call.arguments[0]));
            }

            current.callees.add(callee);
            current.asserts = current.asserts || assertsDeprecation(call);
        }

        /**
         * Notes a deprecated member that a node inside a test or a hook touches, once per member.
         */
        function noteTouch(current, node) {
            const touch = touchOf(members, node);

            if (touch && !current.touches.some(({ name }) => name === touch.name)) {
                current.touches.push({ ...touch, node });
            }
        }

        /**
         * Reports a major flag check inside a test body.
         */
        function checkFlagCheck(call) {
            const flag = featureCheckOf(call)?.flag;

            if (flag && majorVersionOf(flag)) {
                context.report({ node: call, messageId: 'flagCheck', data: { flag: helperFlag(majorVersionOf(flag)) } });
            }
        }

        /**
         * Reports a local `feature` or `$feature` object whose `isActive` decides a major flag.
         */
        function checkLocalFeatureMock(property) {
            const key = property.key?.name ?? stringValue(property.key);
            const isActive =
                FEATURE_KEYS.has(key) && property.value.type === 'ObjectExpression'
                    ? property.value.properties.find((entry) => (entry.key?.name ?? stringValue(entry.key)) === 'isActive')
                    : null;

            if (isActive && decidesMajor(sourceCode, isActive.value)) {
                context.report({ node: isActive, messageId: 'localFeatureMock' });
            }
        }

        /**
         * Reports an assignment of the active flags or of `Feature.isActive` that decides a major flag.
         */
        function checkFlagAssignment(assignment) {
            const target = staticName(assignment.left) ?? '';
            const [object, property] = [
                target.split('.').slice(0, -1).join('.'),
                target.split('.').at(-1),
            ];
            const isFlagList = GLOBAL_OBJECTS.has(object) && property === 'activeFeatureFlags';
            const isCheck = /(?:^|\.)Feature$/.test(object) && property === 'isActive';

            if ((isFlagList || isCheck) && decidesMajor(sourceCode, assignment.right)) {
                context.report({ node: assignment.left, messageId: 'manualFlag', data: { what: `\`${target}\`` } });
            }
        }

        /**
         * Reports `jest.spyOn(Feature, 'isActive')` with a mocked result, and `Feature.init()`, that decide a major flag.
         */
        function checkFeatureCall(call) {
            const callee = staticName(call.callee) ?? '';
            const [object, method] = call.arguments;
            const isSpy =
                callee.endsWith('spyOn') &&
                Boolean(object) &&
                /(?:^|\.)Feature$/.test(staticName(object) ?? '') &&
                stringValue(method) === 'isActive';

            if (isSpy && mocksResult(chainOf(call)) && decidesMajor(sourceCode, chainOf(call))) {
                context.report({ node: call, messageId: 'manualFlag', data: { what: '`spyOn(Feature, "isActive")`' } });
            } else if (/(?:^|\.)Feature\.init$/.test(callee) && object && decidesMajor(sourceCode, object)) {
                context.report({ node: call, messageId: 'manualFlag', data: { what: `\`${callee}()\`` } });
            }
        }

        /**
         * Notes the components each named function of the file builds, so a test that calls it mounts them.
         */
        function noteMounter(fn) {
            const name = fn.id?.name ?? (fn.parent.type === 'VariableDeclarator' ? fn.parent.id.name : null);
            const built = [];

            if (!name || deprecatedComponents.size === 0) {
                return;
            }

            forEachNode(sourceCode, fn.body, (node) => {
                const isBuilder = node.type === 'CallExpression' && COMPONENT_BUILDERS.has(staticName(node.callee));

                if (isBuilder && stringValue(node.arguments[0])) {
                    built.push(stringValue(node.arguments[0]));
                }
            });
            mountersByName.set(name, built);
        }

        /**
         * Opens the record of the test or the setup hook that `call` registers, and checks the marker of an
         * `it.deprecated()` test.
         */
        function openRecordOf(call) {
            const test = jestTestOf(call);
            const hookBody = test ? null : setupHookBodyOf(call);

            if (test?.kind === 'deprecated') {
                checkMarker(call, test);
            }

            if (test) {
                open.push({ ...recordOf(call, test.body), test });
            } else if (hookBody) {
                open.push({ ...recordOf(call, hookBody), scope: hookScopeOf(sourceCode, call), hook: call.callee.name });
            }
        }

        return {
            'FunctionDeclaration, VariableDeclarator > ArrowFunctionExpression, VariableDeclarator > FunctionExpression':
                noteMounter,
            CallExpression(call) {
                openRecordOf(call);

                const current = recordAround(call);

                if (current) {
                    noteCall(current, call);
                    noteTouch(current, call);
                }

                if (current?.test) {
                    checkFlagCheck(call);
                }

                allowsDeprecations = allowsDeprecations || staticName(call.callee) === 'allowDeprecation';
                checkFeatureCall(call);
            },
            'CallExpression:exit'(call) {
                const current = open.at(-1);

                if (current?.call !== call) {
                    return;
                }

                open.pop();
                (current.test ? finishedTests : finishedHooks).push(current);
            },
            MemberExpression(node) {
                const current = recordAround(node);

                if (current) {
                    noteTouch(current, node);
                }
            },
            Property: checkLocalFeatureMock,
            AssignmentExpression: checkFlagAssignment,
            // Waits for the whole file, which may call `allowDeprecation()`, or declare a hook or a mount helper, after
            // a test.
            'Program:exit'() {
                finishedTests.map(withSetupHooks).forEach((current) => {
                    reportTouches(current);
                    reportUnasserted(current);
                    reportMounts(current);
                });
            },
        };
    },
};

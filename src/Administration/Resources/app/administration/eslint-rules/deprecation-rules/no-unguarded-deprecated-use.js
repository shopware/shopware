/**
 * @sw-package framework
 *
 * Every use of a deprecated Administration API that reports at runtime must stop at its major and stay silent before
 * it. A use is a call or read of a guarded member of the component itself or of a component it extends, of an injected
 * or `Shopware.Service()` service and of the `Shopware` object, and in a template a rendered component, a passed prop
 * or an old usage that the deprecation plugin reports. The deprecation index tells which of them have a runtime guard.
 *
 * What only runtime knows stays Jest's job: `<component :is>`, `<router-view>`, `this[name]`, `$refs`, mixins,
 * decorated or replaced services, and which handler a deprecated emit or slot reaches.
 */

const { deprecationIndexFor, relativePath, findMember, componentGuardOf } = require('./utils/deprecation-index');
const {
    isRemovedBy,
    staticName,
    firstStringArgument,
    fileMarkerVersions,
    scriptRemovingMajors,
    isScriptSilenced,
} = require('./utils/script-scopes');
const {
    SILENCE_ELEMENT,
    propNameOf,
    templateRemovingMajors,
    conditionRemovingMajors,
    silencingMajor,
    passesTruthy,
    interpolatedIdentifiers,
} = require('./utils/template-scopes');
const { templateMarkersAbove } = require('./utils/template-markers');
const { isAtOrBefore } = require('./utils/flag-conditions');

/** The directives that tie an element to its siblings or repeat it, which a wrapper element around it would break. */
const STRUCTURAL_DIRECTIVES = new Set([
    'if',
    'else-if',
    'else',
    'for',
    'slot',
]);

/** The directives whose condition decides whether their own element renders. */
const CONDITION_DIRECTIVES = new Set([
    'if',
    'else-if',
]);

/**
 * The major flag of a version as scripts write it, like `V6_8_0_0` for `v6.8.0`.
 */
function scriptFlag(version) {
    return `V${version.slice(1).replace(/\./g, '_')}_0`;
}

/**
 * The major flag of a version as templates write it, like `v6.8.0.0` for `v6.8.0`.
 */
function templateFlag(version) {
    return `${version}.0`;
}

/**
 * Whether `node` is the callee of a call, so the member it names runs where it stands.
 */
function isCallee(node) {
    return node.parent?.type === 'CallExpression' && node.parent.callee === node;
}

/**
 * How a message names a member of a unit, like `sw-order-list.getDelivery()` for a method.
 */
function memberLabel(unitName, name, section) {
    return `\`${unitName}.${name}${section === 'methods' ? '()' : ''}\``;
}

/**
 * The majors that remove a use of a template. A use that runs in the `v-if` or `v-else-if` of its own element is
 * reached before that condition decides, so only the operands after a check of the major count. A wrapper or a mere
 * reference there also goes with the element, and with an operand the major skips.
 */
function templateUseRemovingMajors(use) {
    const inOwnCondition = use.attribute && CONDITION_DIRECTIVES.has(use.attribute.key.name.name);

    if (!inOwnCondition) {
        return templateRemovingMajors(use.element);
    }

    const operandMajors = conditionRemovingMajors(use.element, use.at.node);

    return use.runs && !use.wrapper ? operandMajors : [...operandMajors, ...templateRemovingMajors(use.element)];
}

/**
 * Whether a marker directly above the element of a use names its attribute or its member for the use's major or an
 * earlier one, which removes the attribute before the use's major does.
 */
function isNamedByMarker(sourceCode, use) {
    const { key } = use.attribute;
    const names = [
        sourceCode.getText(key),
        key.argument?.rawName,
        use.memberName,
    ].filter(Boolean);

    return templateMarkersAbove(sourceCode.text, use.element.range[0]).some(
        (marker) => isAtOrBefore(marker.version, use.version) && marker.names.some((name) => names.includes(name)),
    );
}

/**
 * The suggestion that wraps an element in `<sw-silence-deprecations>`, for an element no directive ties to its
 * siblings. Empty otherwise.
 */
function silenceSuggestions(sourceCode, element, version) {
    const isStructural = element.startTag.attributes.some(
        (attribute) => attribute.directive && STRUCTURAL_DIRECTIVES.has(attribute.key.name.name),
    );

    if (isStructural) {
        return [];
    }

    const flag = scriptFlag(version);
    const lineStart = sourceCode.text.lastIndexOf('\n', element.range[0] - 1) + 1;
    const indent = /^\s*/.exec(sourceCode.text.slice(lineStart, element.range[0]))[0];

    return [
        {
            messageId: 'wrapInSilence',
            data: { flag },
            fix: (fixer) => [
                fixer.insertTextBefore(element, `<${SILENCE_ELEMENT} flag="${flag}">\n${indent}`),
                fixer.insertTextAfter(element, `\n${indent}</${SILENCE_ELEMENT}>`),
            ],
        },
    ];
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description:
                'A use of a deprecated API stops at its major and is silenced before it, so it never reaches the ' +
                'deprecation baseline',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/coding-guidelines/administration/feature-flags-and-deprecations.md#using-deprecated-apis',
        },

        schema: [],

        hasSuggestions: true,

        messages: {
            unguarded:
                '{{what}} is deprecated for {{version}}, but this use still runs once its flag is active. ' +
                'Move it into a branch the major removes: {{shape}}.',
            unsilenced:
                '{{what}} reports its deprecation here before {{version}}, and nothing silences it. ' +
                'Silence it with {{shape}}.',
            unmarkedBinding:
                '{{what}} is bound outside a branch of {{version}}, so the major leaves this attribute behind. ' +
                'Name it in a marker directly above the element: `{{marker}}`.',
            wrapInSilence: 'Wrap the element in `<sw-silence-deprecations flag="{{flag}}">`.',
        },
    },

    create(context) {
        const { sourceCode } = context;
        const filename = context.physicalFilename ?? context.filename;
        const index = deprecationIndexFor(filename);

        if (index === null) {
            return {};
        }

        const file = relativePath(index.root, filename);
        const units = index.byFile[file] ?? [];
        const scriptOwners = units.filter((unit) => unit.kind === 'component' && unit.source === file);
        const templateOwners = units.filter((unit) => unit.kind === 'component' && unit.template === file);
        // The major deletes a deprecated unit as a whole, with its script and its template.
        const hostVersions = units.map((unit) => unit.deprecated).filter(Boolean);
        const fileVersions = fileMarkerVersions(sourceCode);

        /**
         * Reports a use of a script unless a major at or before its own removes it, and it runs silenced.
         */
        function checkScriptUse(use) {
            const majors = [
                ...scriptRemovingMajors(sourceCode, use.node),
                ...fileVersions,
                ...hostVersions,
            ];
            const flag = scriptFlag(use.version);
            const data = { what: use.what, version: use.version };

            if (!isRemovedBy(majors, use.version)) {
                const shape = `\`if (!Shopware.Feature.isActive('${flag}')) { … }\``;

                context.report({ node: use.node, messageId: 'unguarded', data: { ...data, shape } });
            } else if (use.runs && !isScriptSilenced(sourceCode, use.node, use.version)) {
                const shape = `\`Shopware.Feature.silence('${flag}', () => { … })\``;

                context.report({ node: use.node, messageId: 'unsilenced', data: { ...data, shape } });
            }
        }

        /**
         * The member `name` of the given components of this file or the ones they extend, in the given sections.
         */
        function ownMember(owners, name, sections = undefined) {
            return owners.map((owner) => findMember(index, owner.name, name, sections)).find(Boolean) ?? null;
        }

        /**
         * The local name of an injection that `object` reads: `this.<local>` in a script, `<local>` in a template.
         */
        function injectionLocalOf(object, inTemplate) {
            if (inTemplate) {
                return object.type === 'Identifier' ? object.name : null;
            }

            const isThisMember = object.type === 'MemberExpression' && object.object.type === 'ThisExpression';

            return isThisMember && !object.computed ? object.property.name : null;
        }

        /**
         * The service a script or a template reaches through `object`: an injection of the component, or
         * `Shopware.Service('<name>')`. `null` for anything else.
         */
        function serviceNameOf(object, owners, inTemplate) {
            const isServiceCall =
                object.type === 'CallExpression' && ['Shopware.Service', 'Service'].includes(staticName(object.callee));

            if (isServiceCall) {
                return firstStringArgument(object);
            }

            const local = injectionLocalOf(object, inTemplate);

            return local === null ? null : (owners.map((owner) => owner.inject[local]).find(Boolean) ?? null);
        }

        /**
         * The guarded member that a member expression reaches on a service or on the `Shopware` object, as
         * `{ member, section, label }`. `null` when it reaches none.
         */
        function apiMemberOf(node, owners, inTemplate) {
            const name = node.computed ? null : node.property.name;
            const service = name && serviceNameOf(node.object, owners, inTemplate);
            const unit = service ? index.services[service] : index.globals[name && staticName(node.object)];
            const section = [
                'methods',
                'properties',
            ].find((candidate) => unit?.members[candidate]?.[name]?.guard);

            return section
                ? { member: unit.members[section][name], section, label: memberLabel(unit.name, name, section) }
                : null;
        }

        /**
         * Checks `this.<member>` of the component of the file, when that member has a runtime guard.
         */
        function checkThisMember(node) {
            const name = !node.computed && node.property.type === 'Identifier' ? node.property.name : null;
            const member = name ? ownMember(scriptOwners, name) : null;

            if (member?.guard) {
                checkScriptUse({
                    node,
                    what: memberLabel(member.owner, name, member.section),
                    version: member.guard.version,
                    runs: member.section === 'computed' || isCallee(node),
                });
            }
        }

        /**
         * Checks a call of a guarded service method or a read of a guarded member of the `Shopware` object.
         */
        function checkApiMember(node) {
            const found = apiMemberOf(node, scriptOwners, false);

            if (found) {
                const runs = found.section === 'properties' || isCallee(node);

                checkScriptUse({ node, what: found.label, version: found.member.guard.version, runs });
            }
        }

        /**
         * Checks `this.$super('<member>')`, which calls the member of the component that the file extends.
         */
        function checkSuperCall(call) {
            const { callee } = call;
            const isSuper =
                callee.type === 'MemberExpression' &&
                callee.object.type === 'ThisExpression' &&
                callee.property.name === '$super';
            const name = isSuper ? firstStringArgument(call) : null;
            const member = name
                ? scriptOwners.map((owner) => owner.extends && findMember(index, owner.extends, name)).find(Boolean)
                : null;

            if (member?.guard) {
                const what = memberLabel(member.owner, name, member.section);

                checkScriptUse({ node: call, what, version: member.guard.version, runs: true });
            }
        }

        /**
         * Reports a use of a template that its own major does not remove. One that only binds or handles is fine
         * with a marker above its element that names it, so the major can remove the attribute.
         */
        function reportTemplateInMajor(use) {
            const data = { what: use.what, version: use.version };
            const bindsOnly = use.attribute && (use.wrapper || !use.runs);

            if (!bindsOnly) {
                const shape = `\`<template v-if="!feature.isActive('${templateFlag(use.version)}')">…</template>\``;

                context.report({ ...use.at, messageId: 'unguarded', data: { ...data, shape } });
            } else if (!isNamedByMarker(sourceCode, use)) {
                const attribute = sourceCode.getText(use.attribute.key);
                const marker = `{# @deprecated tag:${use.version} - Remove \`${attribute}\`. #}`;

                context.report({ node: use.attribute, messageId: 'unmarkedBinding', data: { ...data, marker } });
            }
        }

        /**
         * Reports a use of a template that runs only before its major, but that nothing silences.
         */
        function reportTemplateUnsilenced(use) {
            const flag = scriptFlag(use.version);
            const data = { what: use.what, version: use.version };

            if (use.silenceable) {
                const shape = `\`<${SILENCE_ELEMENT} flag="${flag}">\` around the element`;
                const suggest = silenceSuggestions(sourceCode, use.element, use.version);

                context.report({ ...use.at, messageId: 'unsilenced', data: { ...data, shape }, suggest });

                return;
            }

            const shape = `a private \`deprecated…\` wrapper that reads it in \`Shopware.Feature.silence('${flag}', () => …)\``;

            context.report({ ...use.at, messageId: 'unsilenced', data: { ...data, shape } });
        }

        /**
         * Reports a use of a template unless a major at or before its own removes it, and it runs silenced.
         * A handler or a bound method runs on an event, which no template can silence, so only its branch counts.
         */
        function checkTemplateUse(use) {
            const majors = [
                ...templateUseRemovingMajors(use),
                ...hostVersions,
            ];

            if (!use.preMajorOnly && !isRemovedBy(majors, use.version)) {
                reportTemplateInMajor(use);

                return;
            }

            const isSilenced = use.silenceable && silencingMajor(use.element) === use.version;

            if (use.runs && !use.wrapper && !isSilenced) {
                reportTemplateUnsilenced(use);
            }
        }

        /**
         * Checks an element that renders a component: the component itself, its old usage and the props it gets.
         */
        function checkComponentElement(element) {
            const name = element.rawName;
            const component = index.components[name];

            if (!component) {
                return;
            }

            const guard = componentGuardOf(index, name);
            const { oldUsage } = component;
            const base = { at: { node: element.startTag }, element, runs: true, silenceable: true };

            if (guard) {
                checkTemplateUse({ ...base, what: `The component \`<${name}>\``, version: guard.version });
            }

            if (oldUsage && !(oldUsage.optOutProp && passesTruthy(element, oldUsage.optOutProp))) {
                const what = `The old usage of \`<${name}>\``;

                checkTemplateUse({ ...base, what, version: oldUsage.version, preMajorOnly: oldUsage.preMajorOnly });
            }

            element.startTag.attributes.forEach((attribute) => {
                const prop = propNameOf(attribute);
                const member = prop ? findMember(index, name, prop, ['props']) : null;

                if (member?.guard) {
                    const what = `The prop \`${prop}\` of \`<${name}>\``;

                    checkTemplateUse({ ...base, at: { node: attribute }, what, version: member.guard.version });
                }
            });
        }

        /**
         * The use that an identifier of a template expression makes of a member of the component or of a service.
         * `null` when it names nothing guarded and no `deprecated…` wrapper. `handles` tells that it runs on an event.
         */
        function templateUseOf(identifier, handles) {
            const member = ownMember(templateOwners, identifier.name);
            const isWrapper = Boolean(member?.deprecated && member.private && !member.guard);

            if (member?.guard || isWrapper) {
                return {
                    what: memberLabel(member.owner, identifier.name, member.section),
                    version: member.guard?.version ?? member.deprecated,
                    runs: !handles && (member.section === 'computed' || isCallee(identifier)),
                    wrapper: isWrapper,
                    memberName: identifier.name,
                };
            }

            const { parent } = identifier;
            const isObject = parent?.type === 'MemberExpression' && parent.object === identifier;
            const found = isObject ? apiMemberOf(parent, templateOwners, true) : null;

            return found
                ? {
                      what: found.label,
                      version: found.member.guard.version,
                      runs: !handles && (found.section === 'properties' || isCallee(parent)),
                      wrapper: false,
                      memberName: null,
                  }
                : null;
        }

        /**
         * Checks the expression of a directive of an element, like `:rule-filter="ruleFilterDeprecated"`.
         */
        function checkDirective(element, attribute) {
            const handles = attribute.key.name.name === 'on';

            attribute.value.references
                .filter((reference) => !reference.variable)
                .forEach(({ id }) => {
                    const use = templateUseOf(id, handles);

                    if (use) {
                        checkTemplateUse({ ...use, at: { node: id }, element, attribute, silenceable: false });
                    }
                });
        }

        /**
         * Checks the interpolations of a text of a Twig template, like `{{ total }}`.
         */
        function checkInterpolations(text) {
            interpolatedIdentifiers(sourceCode, text).forEach(({ identifier, range }) => {
                const use = templateUseOf(identifier, false);
                const loc = { start: sourceCode.getLocFromIndex(range[0]), end: sourceCode.getLocFromIndex(range[1]) };

                // A wrapper in text has no attribute that a marker could name, and it reports nothing at runtime.
                if (use && !use.wrapper) {
                    checkTemplateUse({ ...use, at: { loc }, element: text.parent, attribute: null, silenceable: false });
                }
            });
        }

        /**
         * Checks an element of a template: the component it renders and the expressions of its directives.
         */
        function checkElement(element) {
            checkComponentElement(element);

            if (templateOwners.length === 0) {
                return;
            }

            element.startTag.attributes
                .filter((attribute) => attribute.directive && attribute.value?.type === 'VExpressionContainer')
                .forEach((attribute) => checkDirective(element, attribute));
        }

        const scriptVisitor = {
            MemberExpression(node) {
                if (node.object.type === 'ThisExpression') {
                    checkThisMember(node);
                } else {
                    checkApiMember(node);
                }
            },
            CallExpression: checkSuperCall,
        };

        if (!sourceCode.parserServices?.defineTemplateBodyVisitor) {
            return scriptVisitor;
        }

        return sourceCode.parserServices.defineTemplateBodyVisitor(
            {
                VElement: checkElement,
                VText(text) {
                    if (templateOwners.length > 0 && text.value.includes('{{')) {
                        checkInterpolations(text);
                    }
                },
            },
            scriptVisitor,
        );
    },
};

/**
 * @sw-package framework
 */

const { AST, parseForESLint } = require('vue-eslint-parser');
const {
    featureCheckOf,
    majorVersionOf,
    isAtOrBefore,
    conditionOf,
    majorTruth,
    directiveMajorTruth,
    removingMajors,
} = require('./flag-conditions');
const { expressionTruths } = require('../../../scripts/generate-public-api/read/flag-conditions');
const { createFlagContext } = require('../../../scripts/generate-public-api/model/flag-states');

/**
 * The nodes of a script or a template in source order, with their `parent` set as ESLint sets it.
 */
function nodesOf(code, filePath = 'test.js') {
    const { ast } = parseForESLint(code, { ecmaVersion: 'latest', sourceType: 'module', filePath });
    const nodes = [];

    [
        ast,
        ast.templateBody,
    ]
        .filter(Boolean)
        .forEach((root) => {
            AST.traverseNodes(root, {
                enterNode(node, parent) {
                    node.parent = parent ?? node.parent;
                    nodes.push(node);
                },
                leaveNode() {},
            });
        });

    return nodes;
}

/** The expression of a script that is a single expression statement. */
function expressionOf(code) {
    return nodesOf(code).find((node) => node.type === 'ExpressionStatement').expression;
}

/** The first feature check of a script. */
function firstCheckOf(code, filePath = 'test.js') {
    return nodesOf(code, filePath).find((node) => node.type === 'CallExpression' && featureCheckOf(node));
}

describe('featureCheckOf', () => {
    /** @characterization */
    it.each([
        ["Shopware.Feature.isActive('V6_8_0_0')", 'V6_8_0_0'],
        ["Feature.isActive('V6_8_0_0')", 'V6_8_0_0'],
        ["this.feature.isActive('v6.8.0.0')", 'v6.8.0.0'],
        ["this.$feature.isActive('v6.8.0.0')", 'v6.8.0.0'],
        ["feature.isActive('v6.8.0.0')", 'v6.8.0.0'],
        ["this.feature?.isActive('v6.8.0.0')", 'v6.8.0.0'],
        ["feature.isActive?.('v6.8.0.0')", 'v6.8.0.0'],
        ['feature.isActive(`v6.8.0.0`)', 'v6.8.0.0'],
        ["feature.isActive('DOCUMENT_GENERATION_REWORK')", 'DOCUMENT_GENERATION_REWORK'],
    ])('reads %s as a check of %s', (code, flag) => {
        expect(featureCheckOf(expressionOf(code))).toEqual(expect.objectContaining({ flag }));
    });

    /** @characterization */
    it.each([
        ['Shopware.Feature.isActive(flag)'],
        ['this.feature.isActive(`V${major}_0_0`)'],
        ['feature.isActive()'],
    ])('reads %s as a check without a literal flag', (code) => {
        expect(featureCheckOf(expressionOf(code))).toEqual(expect.objectContaining({ flag: null }));
    });

    /** @characterization */
    it.each([
        ["this.isActive('V6_8_0_0')"],
        ["featureService.isActive('V6_8_0_0')"],
        ["feature['isActive']('V6_8_0_0')"],
        ["Shopware.Feature.silence('V6_8_0_0', () => {})"],
    ])('does not read %s as a feature check', (code) => {
        expect(featureCheckOf(expressionOf(code))).toBeNull();
    });
});

describe('majorVersionOf', () => {
    /** @characterization */
    it.each([
        ['V6_8_0_0', 'v6.8.0'],
        ['v6.8.0.0', 'v6.8.0'],
        ['V6_10_0_0', 'v6.10.0'],
        ['V6_8_1_0', null],
        ['DOCUMENT_GENERATION_REWORK', null],
    ])('reads %s as %s', (flag, version) => {
        expect(majorVersionOf(flag)).toBe(version);
    });
});

describe('isAtOrBefore', () => {
    /** @characterization */
    it.each([
        ['v6.8.0', 'v6.8.0', true],
        ['v6.8.0', 'v6.9.0', true],
        ['v6.9.0', 'v6.8.0', false],
        ['v6.10.0', 'v6.9.0', false],
    ])('%s is at or before %s: %s', (a, b, expected) => {
        expect(isAtOrBefore(a, b)).toBe(expected);
    });
});

describe('conditionOf', () => {
    /** @characterization */
    it.each([
        ["if (!a && feature.isActive('v6.8.0.0')) {}", 'IfStatement'],
        ["const shown = x ?? feature.isActive('v6.8.0.0');", 'LogicalExpression'],
        ["const label = feature.isActive('v6.8.0.0') ? a : b;", 'ConditionalExpression'],
        ["if (this.feature?.isActive('v6.8.0.0')) {}", 'IfStatement'],
    ])('stops at what decides on %s', (code, parentType) => {
        const condition = conditionOf(firstCheckOf(code));

        expect(condition.parent.type).toBe(parentType);
    });

    /** @characterization */
    it('takes in every operand of a template condition', () => {
        const check = firstCheckOf(
            '<template><div v-if="!(hasTabs || feature.isActive(\'v6.8.0.0\'))"></div></template>',
            'test.html.twig',
        );

        expect(conditionOf(check).parent.type).toBe('VExpressionContainer');
    });
});

describe('majorTruth', () => {
    /** @characterization */
    it.each([
        ["feature.isActive('v6.8.0.0')", true],
        ["!feature.isActive('v6.8.0.0')", false],
        ["!!feature.isActive('v6.8.0.0')", true],
        ["feature.isActive('v6.8.0.0') || hasTabs", true],
        ["!feature.isActive('v6.8.0.0') && hasTabs", false],
        ["hasTabs && !feature.isActive('v6.8.0.0')", false],
        ["feature.isActive('v6.8.0.0') && hasTabs", null],
        ["!feature.isActive('v6.8.0.0') || hasTabs", null],
        ["feature.isActive('v6.8.0.0') && feature.isActive('DOCUMENT_GENERATION_REWORK')", null],
        ["!feature.isActive('v6.8.0.0') && feature.isActive('DOCUMENT_GENERATION_REWORK')", false],
        ["feature.isActive('v6.8.0.0') ? !feature.isActive('v6.8.0.0') : hasTabs", false],
        ["hasTabs ? feature.isActive('v6.8.0.0') : true", null],
    ])('decides %s as %s once the major is active', (text, value) => {
        expect(majorTruth(expressionOf(text))).toEqual({ version: 'v6.8.0', value });
    });

    /** @characterization */
    it('counts a check of another major as unknown', () => {
        const condition = expressionOf("feature.isActive('v6.8.0.0') && feature.isActive('v6.9.0.0')");

        expect(majorTruth(condition, 'v6.9.0')).toEqual({ version: 'v6.9.0', value: null });
    });

    /** @characterization */
    it.each([
        ["feature.isActive('DOCUMENT_GENERATION_REWORK')"],
        ['feature.isActive(flag)'],
        ["isEnabled(feature.isActive('v6.8.0.0'))"],
    ])('has no truth for %s, which checks no major as an operand', (text) => {
        expect(majorTruth(expressionOf(text))).toBeNull();
    });

    /** @characterization */
    it('has no truth for a major the condition does not check', () => {
        expect(majorTruth(expressionOf("feature.isActive('v6.8.0.0')"), 'v6.9.0')).toBeNull();
    });
});

describe('directiveMajorTruth', () => {
    /** @characterization */
    it('decides the condition of a directive', () => {
        const [element] = nodesOf(
            '<template><div v-if="!feature.isActive(\'v6.8.0.0\') && hasTabs"></div></template>',
            'test.html.twig',
        ).filter((node) => node.type === 'VElement' && node.name === 'div');

        expect(directiveMajorTruth(element.startTag.attributes[0])).toEqual({ version: 'v6.8.0', value: false });
    });

    /** @characterization */
    it('has no truth for a directive without an expression', () => {
        const [element] = nodesOf('<template><div v-else></div></template>', 'test.html.twig').filter(
            (node) => node.type === 'VElement' && node.name === 'div',
        );

        expect(directiveMajorTruth(element.startTag.attributes[0])).toBeNull();
    });
});

describe('removingMajors', () => {
    /** The call `this.old()` of a script. */
    function oldCallOf(code) {
        return nodesOf(code).find((node) => node.type === 'CallExpression' && node.callee.property?.name === 'old');
    }

    /** @characterization */
    it.each([
        ["if (!Shopware.Feature.isActive('V6_8_0_0')) { this.old(); }", ['v6.8.0']],
        ["if (Shopware.Feature.isActive('V6_8_0_0')) { this.load(); } else { this.old(); }", ['v6.8.0']],
        ["function load() { if (Shopware.Feature.isActive('V6_8_0_0')) { return; } this.old(); }", ['v6.8.0']],
        ["const value = Shopware.Feature.isActive('V6_8_0_0') ? this.load() : this.old();", ['v6.8.0']],
        ["const value = !Shopware.Feature.isActive('V6_8_0_0') && this.old();", ['v6.8.0']],
        ["const value = Shopware.Feature.isActive('V6_8_0_0') || this.old();", ['v6.8.0']],
        ["if (!Shopware.Feature.isActive('V6_8_0_0')) { items.forEach(() => { this.old(); }); }", ['v6.8.0']],
        [
            "if (!Shopware.Feature.isActive('V6_9_0_0')) { if (!Shopware.Feature.isActive('V6_8_0_0')) { this.old(); } }",
            [
                'v6.8.0',
                'v6.9.0',
            ],
        ],
    ])('finds the majors that remove the call in %s', (code, majors) => {
        expect(removingMajors(oldCallOf(code))).toEqual(majors);
    });

    /** @characterization */
    it.each([
        ["if (Shopware.Feature.isActive('V6_8_0_0')) { this.old(); }"],
        ["if (!Shopware.Feature.isActive('V6_8_0_0') || hasTabs) { this.old(); }"],
        ["function load() { if (Shopware.Feature.isActive('V6_8_0_0') && hasTabs) { return; } this.old(); }"],
        ["function load() { if (!Shopware.Feature.isActive('V6_8_0_0')) { return; } this.old(); }"],
        ["const value = Shopware.Feature.isActive('V6_8_0_0') && this.old();"],
        ["if (!Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) { this.old(); }"],
    ])('finds no major that removes the call in %s', (code) => {
        expect(removingMajors(oldCallOf(code))).toEqual([]);
    });
});

/**
 * Lint and the public API snapshot have to read a flag condition the same way: a branch that lint lets the major
 * delete is one the snapshot shows as gone in the major.
 */
describe('agreement with the public API generator', () => {
    const flags = createFlagContext({ majorFlags: ['v6.8.0.0'] });

    /** @characterization */
    it.each([
        ["Shopware.Feature.isActive('V6_8_0_0')"],
        ["!this.feature.isActive('v6.8.0.0')"],
        ["!!feature.isActive('v6.8.0.0')"],
        ["(feature.isActive('v6.8.0.0'))"],
        ["this.feature?.isActive('v6.8.0.0')"],
        ["feature.isActive('v6.8.0.0') && hasTabs"],
        ["hasTabs && feature.isActive('v6.8.0.0')"],
        ["feature.isActive('v6.8.0.0') || hasTabs"],
        ["hasTabs || feature.isActive('v6.8.0.0')"],
        ["!feature.isActive('v6.8.0.0') && hasTabs"],
        ["hasTabs && !feature.isActive('v6.8.0.0')"],
        ["!feature.isActive('v6.8.0.0') || hasTabs"],
        ["!(feature.isActive('v6.8.0.0') || hasTabs)"],
        ["feature.isActive('v6.8.0.0') ? newTabs : oldTabs"],
        ["!feature.isActive('v6.8.0.0') ? oldTabs : newTabs"],
        ["feature.isActive('v6.8.0.0') && feature.isActive('DOCUMENT_GENERATION_REWORK')"],
        ["!feature.isActive('v6.8.0.0') && feature.isActive('DOCUMENT_GENERATION_REWORK')"],
        ["feature.isActive('DOCUMENT_GENERATION_REWORK')"],
        ['feature.isActive(flag)'],
        ['hasTabs'],
    ])('decides %s like the generator', (text) => {
        expect(majorTruth(expressionOf(text))?.value ?? null).toBe(expressionTruths(text, flags).major);
    });
});

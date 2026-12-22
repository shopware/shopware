/**
 * @sw-package framework
 */

const vueParser = require('vue-eslint-parser');
const { vIfChainOf } = require('./template-scopes');

/**
 * The names of the elements in the `v-if` chain of each top-level element of a Twig template, by element name.
 */
function chainsOf(markup) {
    const { templateBody } = vueParser.parseForESLint(`<template>\n${markup}\n</template>`, {
        filePath: 'sw-example.html.twig',
        ecmaVersion: 2022,
        sourceType: 'module',
    }).ast;
    const elements = templateBody.children.filter((node) => node.type === 'VElement');

    return Object.fromEntries(
        elements.map((element) => [
            element.rawName,
            vIfChainOf(element).map((link) => link.rawName),
        ]),
    );
}

describe('template-scopes', () => {
    /** @characterization */
    it('reads a v-if chain across whitespace, Twig comments and Twig blocks, up to the next v-if', () => {
        expect(
            chainsOf(
                '<sw-a v-if="a" />\n{# x #}\n<sw-b v-else-if="b" />\n{% block sw_c %}<sw-c v-else />{% endblock %}\n<sw-d v-if="d" />',
            ),
        ).toEqual({
            'sw-a': ['sw-a', 'sw-b', 'sw-c'],
            'sw-b': ['sw-a', 'sw-b', 'sw-c'],
            'sw-c': ['sw-a', 'sw-b', 'sw-c'],
            'sw-d': ['sw-d'],
        });
    });

    /** @characterization */
    it('keeps an element outside of a chain and a link after text on their own', () => {
        expect(chainsOf('<sw-a />\n<sw-b v-if="b" />\ntext\n<sw-c v-else />')).toEqual({
            'sw-a': ['sw-a'],
            'sw-b': ['sw-b'],
            'sw-c': ['sw-c'],
        });
    });
});

/**
 * @sw-package framework
 *
 * The frame of a hand-written upgrade codemod rule: its `meta`, and its template visitors next to the script visitors.
 * Codemods that only write comments are built with the comment rule factory instead.
 */

/**
 * The `meta` of a codemod rule that fixes code and has no options.
 */
function codemodMeta(description) {
    return {
        type: 'problem',
        fixable: 'code',
        docs: { description },
        schema: [],
    };
}

/**
 * The template visitors of `.vue` and `.html.twig` files together with the script visitors. Files without a template
 * parser (`.js`, `.ts`) only get the script visitors.
 */
function templateAndScriptVisitors(context, templateVisitors, scriptVisitors = {}) {
    const parserServices = context.sourceCode.parserServices;

    if (!parserServices?.defineTemplateBodyVisitor) {
        return scriptVisitors;
    }

    return parserServices.defineTemplateBodyVisitor(templateVisitors, scriptVisitors);
}

module.exports = {
    codemodMeta,
    templateAndScriptVisitors,
};

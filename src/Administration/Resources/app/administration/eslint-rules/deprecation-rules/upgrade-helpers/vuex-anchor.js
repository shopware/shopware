/**
 * @sw-package framework
 *
 * Finds a node of the project index again in the file the rule lints. Offsets do not survive: ESLint lints a file
 * again after each round of fixes, and every comment the codemods insert moves the code below it. An anchor names a
 * node by its type, its text and how many nodes of that type with the same text come before it. The comments of
 * the `vuex-migration` codemod itself are left out of the text, so an anchor also survives a rerun that rewrites
 * them.
 */

const { templateText, templateStoreUses, walkWithParents } = require('./vuex-access');

const OWN_COMMENT = /^[^\n]*TODO Codemod\(6\.8, vuex-migration\)[^\n]*(?:\n|$)/gm;

/** The text without the comment lines of the `vuex-migration` codemod. */
function withoutOwnComments(text) {
    return text.replace(OWN_COMMENT, '');
}

/** The template text without the comment lines of the codemod, blanked so offsets stay those of the file. */
function templateTextOf(text) {
    return templateText(text).replace(OWN_COMMENT, (line) => line.replace(/[^\n]/g, ' '));
}

/**
 * Creates and resolves the anchors of one file: `anchorOf(node)`, and `nodeOf(anchor)` and `offsetOf(anchor)`, which
 * are `null` when the file no longer holds the node. `{ template: true, occurrence }` names the nth `$store` of the template, and
 * `{ start: true }` the start of the file.
 */
function anchorsOf(ast, text) {
    let nodesByType = null;
    const nodesOf = (type) => {
        if (!nodesByType) {
            nodesByType = new Map();
            walkWithParents(ast, (node) => {
                if (!nodesByType.has(node.type)) {
                    nodesByType.set(node.type, []);
                }

                nodesByType.get(node.type).push(node);
            });
        }

        return nodesByType.get(type) ?? [];
    };
    const textOf = (node) => withoutOwnComments(text.slice(node.range[0], node.range[1]));
    const sameText = (type, wanted) => {
        const prefix = wanted.slice(0, 20);

        return nodesOf(type).filter((node) => text.startsWith(prefix, node.range[0]) && textOf(node) === wanted);
    };

    return {
        anchorOf(node) {
            const wanted = textOf(node);

            return { type: node.type, text: wanted, occurrence: sameText(node.type, wanted).indexOf(node) };
        },
        nodeOf(anchor) {
            return anchor.type ? (sameText(anchor.type, anchor.text)[anchor.occurrence] ?? null) : null;
        },
        offsetOf(anchor) {
            if (anchor.start) {
                return 0;
            }

            if (anchor.template) {
                return templateStoreUses(templateTextOf(text))[anchor.occurrence]?.index ?? null;
            }

            return this.nodeOf(anchor)?.range[0] ?? null;
        },
    };
}

module.exports = {
    anchorsOf,
    templateTextOf,
};

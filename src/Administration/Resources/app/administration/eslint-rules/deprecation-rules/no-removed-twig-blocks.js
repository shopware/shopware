/**
 * @sw-package framework
 *
 * Upgrade codemod `twig-block-removals`: writes a codemod comment above every override of a Twig block that 6.8 removes,
 * naming the block to override instead. Only `.html.twig` files have blocks; the data is in
 * `no-removed-twig-blocks.data.js`.
 */

const { createTodoReporter } = require('./upgrade-helpers/todo-comment');
const { codemodMeta } = require('./upgrade-helpers/codemod-rule');
const { indexByName, forEachBlockOverride, removalMessage } = require('./upgrade-helpers/twig-block-overrides');
const { groups, shared } = require('./no-removed-twig-blocks.data');

const ID = 'twig-block-removals';

function why(group) {
    if (group.reason === 'tabs') {
        return ' with the legacy sw-tabs branch';
    }

    return group.reason === 'component' ? ` with the ${group.component} component` : '';
}

const ENTRIES = indexByName(
    groups.flatMap((group) =>
        Object.entries(group.blocks).map(([name, replacement]) => ({
            name,
            component: group.component,
            components: [group.component, ...group.inherited],
            shared: Object.hasOwn(shared, name),
            message: removalMessage({
                name,
                component: group.component,
                shared: Object.hasOwn(shared, name),
                why: why(group),
                replacement,
            }),
        })),
    ),
);

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: codemodMeta('Mark overrides of Twig blocks that Shopware 6.8 removes'),
    create(context) {
        const todo = createTodoReporter(context, ID);

        return {
            Program() {
                forEachBlockOverride(context, ENTRIES, (block, entry) => todo(block, entry.message, 'template'));
            },
        };
    },
};

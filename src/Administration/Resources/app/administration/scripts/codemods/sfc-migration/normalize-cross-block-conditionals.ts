/**
 * @sw-package framework
 */

/**
 * Reconnects `v-if` chains that the `{% block %}` → `<sw-block>` conversion tore apart. The reconnection lives
 * in the runtime module `src/core/factory/reconnect-cross-block-conditionals.ts`; this codemod only adds the
 * check the runtime cannot afford (it needs Babel): a guard re-evaluates the preceding conditions, so a
 * condition with side effects refuses the conversion.
 */

import { parseExpression } from '@babel/parser';
import { traverseFast } from '@babel/types';
import type * as t from '@babel/types';
import {
    normalizeCrossBlockConditionals as normalizeWithOptions,
    type NormalizeResult,
} from '../../../src/core/factory/reconnect-cross-block-conditionals';

const SIDE_EFFECTING_EXPRESSIONS = new Set([
    'CallExpression',
    'OptionalCallExpression',
    'AssignmentExpression',
    'UpdateExpression',
    'NewExpression',
    'AwaitExpression',
    'YieldExpression',
    'TaggedTemplateExpression',
    'SequenceExpression',
]);

/** True when a condition can be evaluated twice: no call, assignment, allocation or async step, and it parses. */
function isSideEffectFreeCondition(expression: string): boolean {
    let parsed: t.Expression;

    try {
        parsed = parseExpression(expression, { plugins: ['typescript'] }) as t.Expression;
    } catch {
        return false;
    }

    let safe = true;

    traverseFast(parsed, (node) => {
        if (SIDE_EFFECTING_EXPRESSIONS.has(node.type)) {
            safe = false;
        }
    });

    return safe;
}

/** The markup with guard branches inserted, or a blocker for a chain that cannot be reconnected. */
function normalizeCrossBlockConditionals(body: string): NormalizeResult {
    return normalizeWithOptions(body, { isSafeCondition: isSideEffectFreeCondition });
}

export { normalizeCrossBlockConditionals, type NormalizeResult };

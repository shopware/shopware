/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('../sweep-major-deprecations');

const options = [{ version: 'v6.8.0' }];
const marker = '// @deprecated tag:v6.8.0 - The old loading goes.';

/**
 * A method of a component around `body`, which the sweep sees at the indentation of a real component.
 */
function method(body) {
    return `export default {
    methods: {
        load() {
${body}
        },
    },
};
`;
}

new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
}).run('sweep-major-deprecations (script branches)', rule, {
    valid: [
        {
            name: 'a branch of another major',
            options,
            code: "if (!Shopware.Feature.isActive('V6_9_0_0')) { loadOld(); }",
        },
        {
            name: 'a named flag',
            options,
            code: "if (!Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) { loadOld(); }",
        },
        {
            name: 'a flag that is no string literal',
            options,
            code: 'if (!Shopware.Feature.isActive(flag)) { loadOld(); }',
        },
    ],

    invalid: [
        {
            name: 'an old branch first: the else stays, one level up',
            options,
            code: method(`            ${marker}
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                this.loadOld();
            } else {
                this.load();
                this.done();
            }`),
            output: method(`            this.load();
            this.done();`),
            errors: [
                {
                    messageId: 'branch',
                    data: { version: 'v6.8.0', flag: 'V6_8_0_0' },
                },
            ],
        },
        {
            name: 'a new branch first: its block stays',
            options,
            code: method(`            ${marker}
            if (this.feature.isActive('v6.8.0.0')) {
                this.load();
            } else {
                this.loadOld();
            }`),
            output: method('            this.load();'),
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'an old branch without an else goes with its marker',
            options,
            code: method(`            this.start();

            ${marker}
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                this.loadOld();
            }

            this.done();`),
            output: method(`            this.start();

            this.done();`),
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'an early exit: the dead code after it goes, and the trailing return with it',
            options,
            code: method(`            this.start();

            ${marker}
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                this.load();
                return;
            }

            this.loadOld();
            this.doneOld();`),
            output: method(`            this.start();

            this.load();`),
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a bare early exit goes with the dead code after it',
            options,
            code: method(`            this.start();

            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return;
            }

            this.loadOld();`),
            output: method(`            this.start();`),
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'an early exit with a value keeps its return',
            options,
            code: `function label() {
    ${marker}
    if (Shopware.Feature.isActive('V6_8_0_0')) {
        return 'new';
    }

    return 'old';
}`,
            output: `function label() {
    return 'new';
}`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'an early exit keeps a function declared after it, which is hoisted',
            options,
            code: `function load() {
    ${marker}
    if (Shopware.Feature.isActive('V6_8_0_0')) {
        return helper();
    }

    loadOld();

    function helper() {}
}`,
            output: `function load() {
    return helper();

    function helper() {}
}`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'an else-if chain behind the old branch stays as the new if',
            options,
            code: `function load() {
    ${marker}
    if (!Shopware.Feature.isActive('V6_8_0_0')) {
        loadOld();
    } else if (isOpen) {
        load();
    } else {
        close();
    }
}`,
            output: `function load() {
    if (isOpen) {
        load();
    } else {
        close();
    }
}`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a kept block keeps its braces when a declaration in it would clash',
            options,
            code: `function load(items) {
    ${marker}
    if (Shopware.Feature.isActive('V6_8_0_0')) {
        const items = [];
        use(items);
    }

    use(items);
}`,
            output: `function load(items) {
    {
        const items = [];
        use(items);
    }

    use(items);
}`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a multi-line template literal keeps its text',
            options,
            code: `function load() {
    ${marker}
    if (Shopware.Feature.isActive('V6_8_0_0')) {
        log(\`first
second\`);
    }
}`,
            output: `function load() {
    log(\`first
second\`);
}`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a branch as the body of a loop without braces',
            options,
            code: "for (const item of items) if (Shopware.Feature.isActive('V6_8_0_0')) load(item); else loadOld(item);",
            output: 'for (const item of items) load(item);',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a decided or: the branch stays without its condition',
            options,
            code: `${marker}\nif (Shopware.Feature.isActive('V6_8_0_0') || !usesOwnGetConfig) {\n    load();\n}\n`,
            output: 'load();\n',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a decided and with the flag after the other operand',
            options,
            code: `${marker}\nif (hasTabs && !this.feature.isActive('v6.8.0.0')) {\n    loadOld();\n}\nload();\n`,
            output: 'load();\n',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a decided and with a check of another flag before the major flag',
            options,
            code: `${marker}\nif (Shopware.Feature.isActive('OTHER') && !Shopware.Feature.isActive('V6_8_0_0')) {\n    loadOld();\n}\nload();\n`,
            output: 'load();\n',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a ternary, with its marker',
            options,
            code: `${marker}\nconst label = this.feature.isActive('v6.8.0.0') ? 'new' : 'old';\n`,
            output: "const label = 'new';\n",
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a ternary of an export, with its marker above the export',
            options,
            code: `${marker}\nexport const label = this.feature.isActive('v6.8.0.0') ? 'new' : 'old';\n`,
            output: "export const label = 'new';\n",
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a ternary whose kept side needs its parentheses',
            options,
            code: "const pair = !Shopware.Feature.isActive('V6_8_0_0') ? old : (first, second);",
            output: 'const pair = (first, second);',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a ternary in an arrow body, marked in place',
            options,
            code: "const label = () => /* @deprecated tag:v6.8.0 - x */ Feature.isActive('V6_8_0_0') ? { a: 1 } : old;",
            output: 'const label = () => ({ a: 1 });',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a ternary in a member keeps the doc comment of the member',
            options,
            code: "const x = {\n    /** @deprecated tag:v6.8.0 - x */\n    label: Feature.isActive('V6_8_0_0') ? 'new' : 'old',\n};",
            output: "const x = {\n    /** @deprecated tag:v6.8.0 - x */\n    label: 'new',\n};",
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a decided short-circuit statement goes',
            options,
            code: `load();\n${marker}\n!Shopware.Feature.isActive('V6_8_0_0') && this.loadOld();\ndone();\n`,
            output: 'load();\ndone();\n',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a decided short-circuit statement as the body of an if without braces leaves an empty block',
            options,
            code: "if (ready) !Shopware.Feature.isActive('V6_8_0_0') && loadOld();\nload();\n",
            output: 'if (ready) {}\nload();\n',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a kept branch loses its own marker only, not the file header or another comment',
            options,
            code: `/**
 * @sw-package framework
 * @deprecated tag:v6.8.0 - The whole file goes.
 */

${marker}
// Loads what the page shows.
if (Shopware.Feature.isActive('V6_8_0_0')) {
    load();
}
`,
            output: `/**
 * @sw-package framework
 * @deprecated tag:v6.8.0 - The whole file goes.
 */

// Loads what the page shows.
load();
`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a marker after the code of the line above goes without joining the lines',
            options,
            code: `start(); ${marker}\nconst label = Feature.isActive('V6_8_0_0') ? 'new' : 'old';\n`,
            output: "start();\nconst label = 'new';\n",
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a branch inside a kept branch comes in the next pass',
            options,
            code: `function load() {
    ${marker}
    if (Shopware.Feature.isActive('V6_8_0_0')) {
        ${marker}
        if (!Shopware.Feature.isActive('V6_8_0_0')) {
            loadOld();
        }
        load();
    }
}`,
            output: `function load() {
    ${marker}
    if (!Shopware.Feature.isActive('V6_8_0_0')) {
        loadOld();
    }
    load();
}`,
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a branch inside a removed branch goes with it, without a report of its own',
            options,
            code: `${marker}\nif (!Shopware.Feature.isActive('V6_8_0_0')) {\n    if (hasTabs && Shopware.Feature.isActive('V6_8_0_0')) {}\n    loadOld();\n}\n`,
            output: '',
            errors: [{ messageId: 'branch' }],
        },
        {
            name: 'a condition the flag leaves open stays',
            options,
            code: `${marker}\nif (this.feature.isActive('v6.8.0.0') && this.variant === 'tabs') { load(); }`,
            output: null,
            errors: [
                {
                    message:
                        "The sweep leaves this branch: `this.feature.isActive('v6.8.0.0') && this.variant === 'tabs'` " +
                        'stays open with v6.8.0.0 on. Rewrite it by hand.',
                },
            ],
        },
        {
            name: 'a condition that calls code before the flag check stays',
            options,
            code: `${marker}\nif (this.load() && !Shopware.Feature.isActive('V6_8_0_0')) {\n    loadOld();\n}\n`,
            output: null,
            errors: [{ messageId: 'sideEffectBeforeCheck' }],
        },
        {
            name: 'a flag read as a value stays',
            options,
            code: "const followsShipmentsOnly = Shopware.Feature.isActive('v6.8.0.0');",
            output: null,
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            name: 'a flag on a later link of an else-if chain stays',
            options,
            code: "if (isOpen) { load(); } else if (Shopware.Feature.isActive('V6_8_0_0')) { loadNew(); }",
            output: null,
            errors: [{ messageId: 'elseIfLink' }],
        },
    ],
});

new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
}).run('sweep-major-deprecations (TypeScript branches)', rule, {
    valid: [],
    invalid: [
        {
            name: 'a check behind a non-null assertion',
            options,
            code: `${marker}\nif (!this.feature!.isActive('v6.8.0.0')) {\n    this.loadOld();\n}\nthis.load();\n`,
            output: 'this.load();\n',
            errors: [{ messageId: 'branch' }],
        },
    ],
});

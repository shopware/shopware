/**
 * @sw-package framework
 */

const { componentCalls } = require('./registering-calls');

describe('registering-calls', () => {
    /**
     * A run of comments after the arguments of a call made reading the script take exponential time, which stalled
     * the lint of every file near it.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('reads a call followed by a long run of comments', () => {
        const lineComments = Array.from({ length: 40 }, (_, line) => `// see https://example.com/${line}`).join('\n');
        const source = [
            `Shopware.Component.register('acme-card', ${'// '.repeat(40)}() => {});`,
            `Shopware.Component.override('sw-order-list', ${lineComments}\n{ template });`,
        ].join('\n');

        const start = Date.now();
        const calls = componentCalls(source);

        expect(Date.now() - start).toBeLessThan(1000);
        expect(calls.map(({ method, target }) => `${method}:${target}`)).toEqual([
            'register:acme-card',
            'override:sw-order-list',
        ]);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('reads the arguments of a lazy call across comments and line breaks of any kind', () => {
        const source = [
            "Shopware.Component.override('sw-order-list', /* a */ /* b */ () => import('./page/list'));",
            "Shopware.Component.extend('acme-select', // a",
            "    'sw-select-rule-create', /* b */ // c",
            "    () => import('./component/acme-select'));",
        ].join('\r\n');

        expect(componentCalls(source).map(({ method, target, specifier }) => ({ method, target, specifier }))).toEqual([
            { method: 'override', target: 'sw-order-list', specifier: './page/list' },
            { method: 'extend', target: 'sw-select-rule-create', specifier: './component/acme-select' },
        ]);
    });
});

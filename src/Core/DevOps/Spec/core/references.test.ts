import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { findJsReferences, findPhpReferences, type FoundReference } from './references.ts';

function ids(found: FoundReference[]): string[] {
    return found.map((reference) => reference.exampleId);
}

describe('PHPUnit references', () => {
    it('counts group attributes on a test method or a test class', () => {
        const content = [
            '<?php',
            "#[Group('spec:DEMO-001')]",
            'final class DemoTest extends TestCase',
            '{',
            "    #[Group('spec:DEMO-002')]",
            "    #[DataProvider('cases')]",
            '    /** Docblocks between attributes are fine */',
            "    #[Group('spec:DEMO-003')]",
            '    public static function testIt(): void {}',
            '}',
        ].join('\n');

        assert.deepEqual(ids(findPhpReferences(content)), ['DEMO-001', 'DEMO-002', 'DEMO-003']);
    });

    it('ignores comments and attributes that are not on a method or class', () => {
        const content = [
            '<?php',
            'class DemoTest',
            '{',
            "    // #[Group('spec:DEMO-001')]",
            "    # #[Group('spec:DEMO-002')]",
            "    /* #[Group('spec:DEMO-003')] */",
            '    /**',
            "     * #[Group('spec:DEMO-004')]",
            '     */',
            '    public function testIt(): void',
            '    {',
            "        $url = 'https://example.com'; // a comment start inside a string does not hide the rest",
            '    }',
            '',
            "    #[Group('spec:DEMO-005')]",
            '}',
        ].join('\n');

        assert.deepEqual(ids(findPhpReferences(content)), []);
    });

    it('reports the offset of the attribute', () => {
        const content =
            "<?php\nclass DemoTest\n{\n    #[Group('spec:DEMO-001')]\n    public function testIt(): void {}\n}\n";

        assert.deepEqual(findPhpReferences(content), [{ exampleId: 'DEMO-001', offset: content.indexOf('#[Group') }]);
    });
});

describe('Jest and Playwright references', () => {
    it('counts tags in test titles and tag options', () => {
        const content = [
            "describe('demo @spec:DEMO-001', () => {",
            "    it('does it @spec:DEMO-002', () => {});",
            "    test('does it', { tag: ['@slow', '@spec:DEMO-003'] }, async () => {});",
            '    it.each([',
            "        ['a', 1],",
            "    ])('does it with %s @spec:DEMO-004', (name) => {});",
            '    test.each`',
            '        a    | b',
            '        ${1} | ${2}',
            "    `('does it with $a @spec:DEMO-005', ({ a }) => {});",
            '    it(`does it in a template @spec:DEMO-006`, () => {});',
            "    test.describe('Playwright @spec:DEMO-007', () => {});",
            '});',
        ].join('\n');

        assert.deepEqual(ids(findJsReferences(content)), [
            'DEMO-001',
            'DEMO-002',
            'DEMO-003',
            'DEMO-004',
            'DEMO-005',
            'DEMO-006',
            'DEMO-007',
        ]);
    });

    it('ignores comments, test bodies, other calls and skipped tests', () => {
        const content = [
            '// @spec:DEMO-001',
            '/* @spec:DEMO-002 */',
            "it('does it', () => {",
            "    expect(title).toBe('@spec:DEMO-003');",
            '});',
            "helper('@spec:DEMO-004');",
            "it.skip('does it @spec:DEMO-005', () => {});",
            "xit('does it @spec:DEMO-006', () => {});",
            "test.fixme('does it @spec:DEMO-007', async () => {});",
            "it.todo('does it @spec:DEMO-008');",
            "describe.skip('demo', () => {",
            "    it('does it @spec:DEMO-009', () => {});",
            '});',
        ].join('\n');

        assert.deepEqual(ids(findJsReferences(content)), []);
    });

    it('keeps reading after quotes and braces inside strings and templates', () => {
        const content = [
            "const quote = \"it's '{' and (\";",
            'const template = `${quote} } ) ]`;',
            "it('still finds it @spec:DEMO-001', () => {});",
        ].join('\n');

        assert.deepEqual(ids(findJsReferences(content)), ['DEMO-001']);
    });
});

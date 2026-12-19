import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import type { Report } from '../../core/model.ts';
import { linkTarget } from './links.ts';

const report = { specs: [], domains: [], references: {}, errors: [], warnings: [] } as unknown as Report;
const template = 'vscode://file/home/me/shopware/{path}:{line}';
const target = (href: string): string | null => linkTarget(href, 'specs/shop/demo-area/demo.md', report, template);

describe('linkTarget', () => {
    it('keeps web and mail links and anchors', () => {
        assert.equal(target('https://example.com/a'), 'https://example.com/a');
        assert.equal(target('http://example.com'), 'http://example.com');
        assert.equal(target('mailto:team@example.com'), 'mailto:team@example.com');
        assert.equal(target('#rule-R1'), '#rule-R1');
    });

    it('drops links with other schemes', () => {
        assert.equal(target('javascript:alert(1)'), null);
        assert.equal(target(' JavaScript:alert(1)'), null);
        assert.equal(target('data:text/html,<script>alert(1)</script>'), null);
        assert.equal(target('vscode://file/etc/passwd'), null);
    });

    it('points relative links at the configured source, whatever its scheme', () => {
        assert.equal(target('../../../src/Demo.php'), 'vscode://file/home/me/shopware/src/Demo.php');
    });
});

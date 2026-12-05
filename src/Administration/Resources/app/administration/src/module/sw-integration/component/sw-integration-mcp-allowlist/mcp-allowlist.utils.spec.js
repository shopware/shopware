/**
 * @sw-package fundamentals@framework
 */
import { buildGroups, humanizeLabel, humanizeCommonPrefix, isResourceUriAvailable } from './mcp-allowlist.utils';

describe('mcp-allowlist.utils', () => {
    describe('buildGroups', () => {
        it('groups items by key returned from getGroupKey', () => {
            const items = [
                { name: 'swag-orders', prefix: 'swag' },
                { name: 'swag-products', prefix: 'swag' },
                { name: 'acme-reports', prefix: 'acme' },
            ];

            const result = buildGroups(items, (item) => item.prefix);

            expect(result).toEqual({
                swag: [
                    { name: 'swag-orders', prefix: 'swag' },
                    { name: 'swag-products', prefix: 'swag' },
                ],
                acme: [{ name: 'acme-reports', prefix: 'acme' }],
            });
        });

        it('uses "other" as fallback key when getGroupKey returns null', () => {
            const items = [{ name: 'unknown' }];

            const result = buildGroups(items, () => null);

            expect(result).toEqual({ other: [{ name: 'unknown' }] });
        });

        it('returns empty object for empty items array', () => {
            expect(buildGroups([], () => 'x')).toEqual({});
        });
    });

    describe('humanizeLabel', () => {
        it('capitalizes each hyphen-separated word', () => {
            expect(humanizeLabel('shopware-entity-search')).toBe('Shopware Entity Search');
        });

        it('capitalizes each underscore-separated word', () => {
            expect(humanizeLabel('my_tool_name')).toBe('My Tool Name');
        });

        it('handles a single word', () => {
            expect(humanizeLabel('shopware')).toBe('Shopware');
        });
    });

    describe('humanizeCommonPrefix', () => {
        it('returns empty string for empty names array', () => {
            expect(humanizeCommonPrefix([])).toBe('');
        });

        it('returns full humanized name for a single entry', () => {
            expect(humanizeCommonPrefix(['shopware-entity-search'])).toBe('Shopware Entity Search');
        });

        it('returns longest common prefix for multiple names sharing a prefix', () => {
            const names = ['shopware-entity-search', 'shopware-entity-read', 'shopware-entity-aggregate'];

            expect(humanizeCommonPrefix(names)).toBe('Shopware Entity');
        });

        it('returns only the shared single segment when names diverge after first segment', () => {
            const names = ['swag-orders', 'swag-products'];

            expect(humanizeCommonPrefix(names)).toBe('Swag');
        });

        it('returns empty string when names share no common prefix', () => {
            const names = ['shopware-search', 'acme-orders'];

            expect(humanizeCommonPrefix(names)).toBe('');
        });
    });

    describe('isResourceUriAvailable', () => {
        const template = 'shopware://openapi/admin/entity/{entity}';

        it('accepts an advertised URI', () => {
            expect(isResourceUriAvailable('shopware://currencies', ['shopware://currencies'])).toBe(true);
        });

        it('accepts the advertised template itself', () => {
            expect(isResourceUriAvailable(template, [template])).toBe(true);
        });

        it('accepts a concrete URI of an advertised template', () => {
            expect(isResourceUriAvailable('shopware://openapi/admin/entity/product', [template])).toBe(true);
        });

        it('rejects a nested path, an empty segment and another scope', () => {
            expect(isResourceUriAvailable('shopware://openapi/admin/entity/a/b', [template])).toBe(false);
            expect(isResourceUriAvailable('shopware://openapi/admin/entity/', [template])).toBe(false);
            expect(isResourceUriAvailable('shopware://openapi/store/entity/product', [template])).toBe(false);
        });

        it('matches literal parts literally', () => {
            expect(
                isResourceUriAvailable('shopware://openapiXadmin/entity/product', [
                    'shopware://openapi.admin/entity/{entity}',
                ]),
            ).toBe(false);
        });

        it('rejects unknown entries', () => {
            expect(isResourceUriAvailable('shopware://old', ['shopware://currencies', template])).toBe(false);
        });
    });
});

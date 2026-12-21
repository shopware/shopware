import { validToken } from './content-element-label.util.spec/server-tokens';
import { replaceInlineMappingTokens } from './inline-mapping.util';
import { findKnownMappingTokens, type KnownMappingToken } from './known-mapping-token.util';

const NAME_TOKEN = '{{map:product.name}}';
const NUMBER_TOKEN = '{{map:product.productNumber}}';

function known(match: string, path: string): KnownMappingToken {
    return { path, scope: 'root', match, canonicalToken: match, insideMarkup: false, malformed: false };
}

const PRODUCT_TOKENS = [known(NUMBER_TOKEN, 'product.productNumber'), known(NAME_TOKEN, 'product.name')];

/** The text as a label shows it, with every span replaced by its path. */
function withPaths(text: string, knownTokens = PRODUCT_TOKENS): string {
    return replaceInlineMappingTokens(text, findKnownMappingTokens(text, knownTokens), ({ path }) => `[${path}]`);
}

/**
 * The tree must not show a raw token while the server answer is pending.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: the label is only a preview hint
 * that names exact token strings the server supplied, so it keeps those names after a failed request,
 * because such failures are mostly transient and the next edit or mount asks again.
 */
describe('module/sw-experience-studio/util/known-mapping-token.util', () => {
    /** @behavior */
    it('reports a known token like the server does', () => {
        const text = `<p>Buy ${NAME_TOKEN}</p>`;

        expect(findKnownMappingTokens(text, PRODUCT_TOKENS)).toEqual([validToken(text, NAME_TOKEN, 'product.name')]);
    });

    /** @behavior */
    it.each([
        [
            'after multibyte text',
            `Grüße 🎉 € ${NAME_TOKEN} ü ${NUMBER_TOKEN}`,
            'Grüße 🎉 € [product.name] ü [product.productNumber]',
        ],
        ['repeated', `${NAME_TOKEN} and ${NAME_TOKEN}`, '[product.name] and [product.name]'],
        ['adjacent', `${NAME_TOKEN}${NAME_TOKEN}${NUMBER_TOKEN}`, '[product.name][product.name][product.productNumber]'],
    ])('finds tokens %s', (_label, text, expected) => {
        expect(withPaths(text)).toBe(expected);
    });

    /** @behavior */
    it('finds a token once when it is known twice', () => {
        expect(findKnownMappingTokens(NAME_TOKEN, [...PRODUCT_TOKENS, ...PRODUCT_TOKENS])).toHaveLength(1);
    });

    /** @behavior */
    it.each([
        ['starts', '{{map:product.name}}!', '[long]'],
        ['sits inside', '({{map:product.name}})', '[long]'],
    ])('prefers the longer token when a shorter one %s it', (_label, longMatch, expected) => {
        expect(withPaths(longMatch, [known(NAME_TOKEN, 'short'), known(longMatch, 'long')])).toBe(expected);
    });

    /** @behavior */
    it.each([
        ['an unknown token', '{{map:category.name}}'],
        ['another spelling of a known token', '{{ map:product.name }}'],
        ['an unfinished token', '{{map:product.name}'],
    ])('leaves %s to the server', (_label, text) => {
        expect(findKnownMappingTokens(text, PRODUCT_TOKENS)).toEqual([]);
    });
});

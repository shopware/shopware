import type * as ParseModule from './inline-mapping-parse.util';

const CACHED_TEXTS = 200;

/**
 * The structure tree asks the server for token spans, once per text.
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468897
 */
describe('module/sw-experience-studio/util/inline-mapping-parse.util', () => {
    const tokens = [{ path: 'product.name' }];
    let parseInlineMappingTokens: jest.Mock;
    let getService: jest.SpyInstance;
    let hasInlineMappingParse: typeof ParseModule.hasInlineMappingParse;
    let parseInlineMappingTokensOnce: typeof ParseModule.parseInlineMappingTokensOnce;

    beforeEach(async () => {
        parseInlineMappingTokens = jest.fn((_text: string, revision: number) => Promise.resolve({ revision, tokens }));
        getService = jest.spyOn(Shopware, 'Service').mockReturnValue({ parseInlineMappingTokens } as never);

        // The cache lives as long as the module.
        jest.resetModules();
        ({ hasInlineMappingParse, parseInlineMappingTokensOnce } = await import('./inline-mapping-parse.util'));
    });

    afterEach(() => {
        getService.mockRestore();
    });

    /** @behavior */
    it('sends equal texts once, in flight and after the answer', async () => {
        expect(hasInlineMappingParse('text')).toBe(false);

        const inFlight = [parseInlineMappingTokensOnce('text'), parseInlineMappingTokensOnce('text')];
        expect(hasInlineMappingParse('text')).toBe(true);

        await expect(Promise.all(inFlight)).resolves.toEqual([tokens, tokens]);
        await expect(parseInlineMappingTokensOnce('text')).resolves.toBe(tokens);
        expect(parseInlineMappingTokens).toHaveBeenCalledTimes(1);
    });

    /** @behavior */
    it('sends different texts with revisions of their own', async () => {
        await Promise.all([parseInlineMappingTokensOnce('first'), parseInlineMappingTokensOnce('second')]);

        expect(parseInlineMappingTokens.mock.calls).toEqual([
            ['first', 1],
            ['second', 2],
        ]);
    });

    /** @behavior */
    it.each([
        ['a failed request', () => parseInlineMappingTokens.mockRejectedValueOnce(new Error('failed'))],
        ['an answer for another revision', () => parseInlineMappingTokens.mockResolvedValueOnce({ revision: 0, tokens })],
        [
            'a missing service',
            () =>
                getService.mockImplementationOnce(() => {
                    throw new Error('missing');
                }),
        ],
    ])('rejects on %s and asks again on the next call', async (_label, failOnce) => {
        failOnce();

        await expect(parseInlineMappingTokensOnce('text')).rejects.toThrow();
        expect(hasInlineMappingParse('text')).toBe(false);
        await expect(parseInlineMappingTokensOnce('text')).resolves.toBe(tokens);
    });

    /** @behavior */
    it('forgets only the oldest text beyond the bound', async () => {
        const texts = Array.from({ length: CACHED_TEXTS + 1 }, (_entry, index) => `text ${index}`);
        await Promise.all(texts.map((text) => parseInlineMappingTokensOnce(text)));

        expect(texts.filter((text) => !hasInlineMappingParse(text))).toEqual(['text 0']);
    });

    /** @behavior */
    it('keeps a newer request when the evicted one for the same text fails late', async () => {
        let failEvicted: (error: Error) => void = () => {};
        parseInlineMappingTokens.mockReturnValueOnce(
            new Promise((_resolve, reject) => {
                failEvicted = reject;
            }),
        );
        const evicted = parseInlineMappingTokensOnce('text');
        await Promise.all(
            Array.from({ length: CACHED_TEXTS }, (_entry, index) => parseInlineMappingTokensOnce(`text ${index}`)),
        );
        expect(hasInlineMappingParse('text')).toBe(false);
        await parseInlineMappingTokensOnce('text');

        failEvicted(new Error('failed'));

        await expect(evicted).rejects.toThrow('failed');
        expect(hasInlineMappingParse('text')).toBe(true);
    });
});

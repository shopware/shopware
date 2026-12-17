import type { ContentSystemInlineMappingToken } from 'src/core/service/api/content-system-mapping-candidate.api.service';

/**
 * A token string the server supplied, with its verdict but without a place in a text.
 *
 * @private
 */
export type KnownMappingToken = Omit<ContentSystemInlineMappingToken, 'offset'>;

/**
 * Finds token strings the server supplied earlier in a text it has not parsed yet, as spans in the form of its answer.
 * This is an exact string search without knowledge of the token syntax or of markup, so the spans are provisional:
 * every occurrence of a string gets the verdict of its known token.
 *
 * @private
 * @sw-package discovery
 */
export function findKnownMappingTokens(text: string, knownTokens: KnownMappingToken[]): ContentSystemInlineMappingToken[] {
    let end = 0;

    return (
        knownTokens
            .flatMap((token) => indexesOf(text, token.match).map((start) => ({ token, start })))
            // Of two tokens at one place the longer one counts, because the shorter one is only a part of it.
            .sort((a, b) => a.start - b.start || b.token.match.length - a.token.match.length)
            .filter(({ token, start }) => {
                if (start < end) {
                    return false;
                }

                end = start + token.match.length;

                return true;
            })
            .map(({ token, start }) => ({
                ...token,
                // The server counts UTF-8 bytes.
                offset: new Blob([text.slice(0, start)]).size,
            }))
    );
}

function indexesOf(text: string, search: string): number[] {
    const indexes: number[] = [];

    for (let index = text.indexOf(search); index !== -1; index = text.indexOf(search, index + search.length)) {
        indexes.push(index);
    }

    return indexes;
}

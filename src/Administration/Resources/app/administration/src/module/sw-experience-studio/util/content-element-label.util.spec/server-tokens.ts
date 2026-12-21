/**
 * @sw-package discovery
 */
import type { ContentSystemInlineMappingToken } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import parserResponses from '../../component/sw-experience-studio-inline-text-field/fixtures/parser-responses.json';

/**
 * The answer of the PHP parser for a text; `InlineMappingTokenParserTest` keeps the fixture in step with it.
 *
 * @private
 */
export function serverTokens(text: string): ContentSystemInlineMappingToken[] {
    const response = parserResponses.find((entry) => entry.text === text);

    if (!response) {
        throw new Error(`No parser response fixture for "${text}".`);
    }

    // JSON infers the scope as a string; the PHP test pins it to the server values.
    return response.tokens as ContentSystemInlineMappingToken[];
}

/**
 * A valid token outside markup, for texts that are too long or too many for the fixture.
 *
 * @private
 */
export function validToken(
    text: string,
    match: string,
    path: string,
    scope: ContentSystemInlineMappingToken['scope'] = 'root',
): ContentSystemInlineMappingToken {
    return {
        path,
        scope,
        match,
        canonicalToken: match,
        offset: Buffer.byteLength(text.slice(0, text.indexOf(match))),
        insideMarkup: false,
        malformed: false,
    };
}

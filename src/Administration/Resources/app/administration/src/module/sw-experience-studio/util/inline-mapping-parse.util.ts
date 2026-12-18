import type { ContentSystemInlineMappingToken } from 'src/core/service/api/content-system-mapping-candidate.api.service';

const MAX_CACHED_TEXTS = 200;

/** The server's answer depends on the text alone, so an entry never goes stale. */
const parsesByText = new Map<string, Promise<ContentSystemInlineMappingToken[]>>();

let lastRevision = 0;

/**
 * Whether the text is parsed already or its parse is in flight, so asking for its tokens sends no request.
 *
 * @private
 * @sw-package discovery
 */
export function hasInlineMappingParse(text: string): boolean {
    return parsesByText.has(text);
}

/**
 * The token spans the server finds in the text. Equal texts share one request for the Administration session,
 * within a bounded number of texts. A failed parse rejects and is forgotten, so the next call asks again.
 *
 * @private
 * @sw-package discovery
 */
export function parseInlineMappingTokensOnce(text: string): Promise<ContentSystemInlineMappingToken[]> {
    const knownParse = parsesByText.get(text);

    if (knownParse) {
        return knownParse;
    }

    const parse = requestTokens(text).catch((error: unknown) => {
        // After an eviction the entry can belong to a newer request for the same text.
        if (parsesByText.get(text) === parse) {
            parsesByText.delete(text);
        }

        throw error;
    });

    parsesByText.set(text, parse);
    evictOldestText();

    return parse;
}

async function requestTokens(text: string): Promise<ContentSystemInlineMappingToken[]> {
    lastRevision += 1;
    const revision = lastRevision;
    const response = await Shopware.Service('contentSystemMappingCandidateService').parseInlineMappingTokens(text, revision);

    if (response.revision !== revision) {
        throw new Error('The inline mapping parse response belongs to another revision.');
    }

    return response.tokens;
}

function evictOldestText(): void {
    if (parsesByText.size <= MAX_CACHED_TEXTS) {
        return;
    }

    const [oldestText] = parsesByText.keys();
    parsesByText.delete(oldestText);
}

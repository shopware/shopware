import { computed, shallowRef, watch, type ComputedRef } from 'vue';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemInlineMappingToken,
    ContentSystemMappingCandidate,
} from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { getInlineMappingPreviewText } from '../../util/content-element-label.util';
import { hasInlineMappingParse, parseInlineMappingTokensOnce } from '../../util/inline-mapping-parse.util';
import { findKnownMappingTokens, type KnownMappingToken } from '../../util/known-mapping-token.util';
import type { MappingScope } from '../../util/element-mapping.util';
import type { ExperienceStudioElementTypeStore } from '../../store/experience-studio-element-type.store';
import type { ExperienceStudioMappingCandidateStore } from '../../store/experience-studio-mapping-candidate.store';

/** Typing in a mapped text sends one request per pause of this length, like the inline text field. */
const PREVIEW_PARSE_DEBOUNCE_MS = 800;

/**
 * The inline mapping tokens the server finds in the preview text of an element, `undefined` while the text holds none.
 * Until the server has answered for the current text, and after a failed request, they are provisional:
 * the token strings of the root and item catalogues and the valid and malformed ones of the last answer for this element and language.
 *
 * @private
 * @sw-package discovery
 */
export function usePreviewTextMappingTokens(
    props: Readonly<{
        element: ContentElementNode;
        languageIdChain: string[];
        mappingCandidates: ContentSystemMappingCandidate[];
        itemSource: string | null;
    }>,
): ComputedRef<ContentSystemInlineMappingToken[] | undefined> {
    const parsedPreview = shallowRef<{ text: string; tokens: ContentSystemInlineMappingToken[] } | null>(null);

    const mappedPreviewText = computed((): string | null => {
        const elementTypeStore = Shopware.Store.get(
            'experienceStudioElementType' as never,
        ) as ExperienceStudioElementTypeStore;
        const elementType = elementTypeStore.getByName(props.element.component);

        try {
            return getInlineMappingPreviewText(props.element, elementType, props.languageIdChain);
        } catch {
            // A malformed language map: the label reads the same value and throws in its render, where Vue handles it.
            // Thrown from a watched computed, even behind a getter, it would stop the parent from updating later nodes.
            return null;
        }
    });

    const loadTokens = async (text: string): Promise<void> => {
        let tokens: ContentSystemInlineMappingToken[];

        try {
            tokens = await parseInlineMappingTokensOnce(text);
        } catch {
            // The label keeps the provisional tokens.
            return;
        }

        if (text === mappedPreviewText.value) {
            parsedPreview.value = { text, tokens };
        }
    };

    watch(
        [
            mappedPreviewText,
            () => props.element.id,
            // Joined, because the page hands over a new array with equal entries whenever it recomputes the chain.
            () => props.languageIdChain.join(),
        ],
        (
            [
                text,
                elementId,
                languageIds,
            ],
            [
                previousText,
                previousElementId,
                previousLanguageIds,
            ],
            onCleanup,
        ) => {
            const isSameSource = elementId === previousElementId && languageIds === previousLanguageIds;

            if (!isSameSource) {
                // The last answer belongs to the text of one element in one language chain.
                parsedPreview.value = null;
            }

            if (text === null) {
                return;
            }

            const isTyping = Boolean(previousText) && isSameSource;

            if (!isTyping || hasInlineMappingParse(text)) {
                void loadTokens(text);

                return;
            }

            const timeout = window.setTimeout(() => void loadTokens(text), PREVIEW_PARSE_DEBOUNCE_MS);
            onCleanup(() => window.clearTimeout(timeout));
        },
        { immediate: true },
    );

    return computed(() => {
        const text = mappedPreviewText.value;

        if (text === null) {
            return undefined;
        }

        if (parsedPreview.value?.text === text) {
            return parsedPreview.value.tokens;
        }

        return findKnownMappingTokens(text, collectKnownTokens(props, parsedPreview.value?.tokens ?? []));
    });
}

/**
 * One verdict per token string, the last answer over the root catalogue and the item catalogue of `itemSource`.
 * A token inside markup is not remembered, because the same string can be a mapping elsewhere in the text.
 */
function collectKnownTokens(
    { mappingCandidates, itemSource }: { mappingCandidates: ContentSystemMappingCandidate[]; itemSource: string | null },
    lastTokens: ContentSystemInlineMappingToken[],
): KnownMappingToken[] {
    const mappingCandidateStore = Shopware.Store.get(
        'experienceStudioMappingCandidate' as never,
    ) as ExperienceStudioMappingCandidateStore;
    const itemMappingCandidates = mappingCandidateStore.getBySource(itemSource);
    const offeredRootTokens = mappingCandidates.flatMap(({ path, canonicalToken }) =>
        canonicalToken ? [offeredToken(path, 'root', canonicalToken)] : [],
    );
    const offeredItemTokens = itemMappingCandidates.flatMap(({ path, canonicalItemToken }) =>
        canonicalItemToken ? [offeredToken(path, 'item', canonicalItemToken)] : [],
    );
    const rememberedTokens = lastTokens.filter((token) => token.malformed || !token.insideMarkup);
    const tokensByMatch = new Map<string, KnownMappingToken>(
        [...offeredRootTokens, ...offeredItemTokens, ...rememberedTokens].map((token) => [token.match, token]),
    );

    return [...tokensByMatch.values()];
}

function offeredToken(path: string, scope: MappingScope, canonicalToken: string): KnownMappingToken {
    return { path, scope, match: canonicalToken, canonicalToken, insideMarkup: false, malformed: false };
}

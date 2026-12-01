<template>
    <main class="page">
        <form
            class="page__compare"
            @submit.prevent="submit"
        >
            <mt-text-field
                v-model="text"
                class="page__field"
                label="Comparison"
                placeholder="Pull request, or base...head"
                :error="fieldError"
            />
            <mt-button
                type="submit"
                variant="primary"
                size="large"
                :is-loading="state.kind === 'loading'"
            >
                Compare
            </mt-button>
            <mt-text
                v-if="state.kind === 'start'"
                class="page__wide"
                size="xs"
                color="color-text-secondary-default"
            >
                Lists what changes for plugins between two states of the Administration. For example
                <mt-link
                    as="button"
                    @click.prevent="text = '20959'"
                >
                    20959
                </mt-link>,
                a pull request link, or
                <mt-link
                    as="button"
                    @click.prevent="text = 'v6.7.0.0...trunk'"
                >
                    v6.7.0.0...trunk
                </mt-link>.
                A pull request is compared with the commit it branched off its base branch, judged by the major flags
                of its head.
            </mt-text>
            <template v-if="state.kind === 'notice' && state.rateLimited">
                <mt-password-field
                    v-model="token"
                    class="page__field page__token"
                    label="GitHub token"
                    placeholder="GitHub token"
                />
                <mt-text
                    class="page__wide"
                    size="xs"
                    color="color-text-secondary-default"
                >
                    A token lifts the limit. It stays in this tab and is only sent to api.github.com.
                </mt-text>
            </template>
        </form>

        <mt-progress-bar
            v-if="state.kind === 'loading'"
            class="page__progress"
            :label="state.message"
            :model-value="state.loaded"
            :max-value="Math.max(state.total, 1)"
        />

        <div
            v-if="notice"
            class="page__notice"
            :class="{ 'is--failed': notice.failed }"
            role="status"
        >
            <p>
                {{ notice.text }}
                <mt-link
                    v-if="notice.link"
                    as="a"
                    :href="notice.link.href"
                >
                    {{ notice.link.text }}
                </mt-link>
            </p>
            <mt-button
                v-if="notice.compareHere"
                class="page__compare-here"
                variant="secondary"
                size="small"
                @click="compareHere"
            >
                Compare here
            </mt-button>
        </div>

        <template v-if="state.kind === 'report'">
            <p
                v-if="state.note"
                class="page__note"
            >
                {{ state.note.text }}
                <mt-link
                    v-if="state.note.link"
                    as="a"
                    :href="state.note.link.href"
                >
                    {{ state.note.link.text }}
                </mt-link>
            </p>
            <report-split
                :findings="listed"
                :base="state.comparison.base"
                :head="state.comparison.head"
                :origin="state.origin"
                :private-count="state.comparison.findings.length - listed.length"
            />
        </template>
    </main>
</template>

<script setup lang="ts">/* eslint-disable sw-core-rules/valid-shopware-setup -- a part of the compare page, not a component of the Administration */

/**
 * @sw-package framework
 *
 * The compare page: one field for a pull request or two revisions, and the report of the comparison. The address
 * holds what the field compares, so a link opens the same report.
 */
import {
    MtButton,
    MtLink,
    MtPasswordField,
    MtProgressBar,
    MtText,
    MtTextField,
} from '@shopware-ag/meteor-component-library';
import { computed, onMounted, ref } from 'vue';
import { addressOf, requestFromText, requestOf, requestText } from '../compare-request';
import type { CompareRequest } from '../compare-request';
import { createComparisonSession } from '../compare-session';
import type { SessionEnvironment } from '../compare-session';
import ReportSplit from './report-split.vue';

const props = defineProps<{
    environment: SessionEnvironment & {
        location: Pick<Location, 'search'>;
        history: Pick<History, 'replaceState'>;
    };
}>();

const { state, compare } = createComparisonSession(props.environment);

const text = ref('');
const token = ref('');
const invalid = ref(false);
let lastRequest: CompareRequest | null = null;

const notice = computed(() => (state.value.kind === 'notice' ? state.value.notice : null));

const fieldError = computed(() =>
    invalid.value ? { code: 1, detail: 'Enter a pull request number or link, or two revisions as base...head.' } : null,
);

/** Changes to private elements are never public API, so the report leaves them out and only counts them. */
const listed = computed(() =>
    state.value.kind === 'report' ? state.value.comparison.findings.filter(({ group }) => group !== 'Private') : [],
);

function start(request: CompareRequest, live = false): void {
    lastRequest = request;
    compare(request, { live, token: token.value.trim() || undefined });
}

function submit(): void {
    const request = requestFromText(text.value);

    invalid.value = request === null;

    if (request === null) {
        return;
    }

    try {
        props.environment.history.replaceState(null, '', addressOf(request));
    } catch {
        // A page that is opened as a file may not change its address.
    }

    start(request);
}

function compareHere(): void {
    if (lastRequest !== null) {
        start(lastRequest, true);
    }
}

onMounted(() => {
    const request = requestOf(new URLSearchParams(props.environment.location.search));

    if (request !== null) {
        text.value = requestText(request);
        start(request);
    }
});
</script>

<style>
.page {
    max-width: 1280px;
    margin: 0 auto;
    padding: 32px 16px;
    display: flex;
    flex-direction: column;
    gap: 16px;
}

/* The field column ends where the button starts, in every state, so nothing jumps between them. */
.page__compare {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 120px;
    align-items: start;
    gap: 16px;
}

/* The button fills its column, so the field ends on a whole pixel. */
.page__compare > .mt-button {
    width: 100%;
}

/* Meteor reserves room below a field, which would push the report away from the comparison. */
.page .mt-field {
    margin-bottom: 0;
}

/* The placeholder says what goes in, so the label is only for screen readers. */
.page__field .mt-field__label {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
}

.page__wide {
    grid-column: 1 / -1;
}

.page__token {
    grid-column: 1;
}

.page__progress {
    width: 100%;
}

/* A notice stands where the report would, in the same box, and a failure has the bar of a break. */
.page__notice {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 16px;
    padding: 16px;
    font-size: var(--font-size-xs);
    line-height: var(--font-line-height-xs);
    background: var(--color-background-primary-default);
    border: 1px solid var(--color-border-primary-default);
    border-radius: var(--border-radius-xs);
}

.page__notice.is--failed {
    border-left: 3px solid var(--color-border-critical-default);
}

.page__note {
    padding: 8px 16px;
    font-size: var(--font-size-xs);
    line-height: var(--font-line-height-xs);
    background: var(--color-background-attention-default);
    border: 1px solid var(--color-border-attention-default);
    border-radius: var(--border-radius-xs);
}
</style>

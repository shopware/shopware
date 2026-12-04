<script setup lang="ts">
import { MtBadge, MtEmptyState, MtProgressBar, MtStatusDot } from '@shopware-ag/meteor-component-library';
import { computed, getCurrentInstance, h, nextTick, onBeforeUnmount, ref, render, watch } from 'vue';
import type { Report } from '../../core/model.ts';
import { isBinding, rulesWithoutExample } from '../../core/model.ts';
import StatTile from '../components/StatTile.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { domainHref, linkTarget, specHref } from '../lib/links.ts';
import { enhanceSpecBody, renderMarkdown } from '../lib/markdown.ts';
import { coverage, displayName } from '../lib/report.ts';

const props = defineProps<{
    report: Report;
    id: string;
    target: string | null;
    sourceUrlTemplate: string;
    revision: number;
}>();

const spec = computed(() => props.report.specs.find((candidate) => candidate.id === props.id));
const domain = computed(() => props.report.domains.find((candidate) => candidate.name === spec.value?.domain));
const html = computed(() => (spec.value ? renderMarkdown(spec.value.body) : ''));
const binding = computed(() => (spec.value ? isBinding(spec.value.status) : false));
const counts = computed(() => (spec.value ? coverage(props.report, spec.value) : { verified: 0, total: 0 }));
const missingRules = computed(() => (spec.value ? rulesWithoutExample(spec.value) : []));
const namedRules = computed(() => new Set(spec.value?.examples.flatMap((example) => example.ruleIds) ?? []));

const body = ref<HTMLElement | null>(null);
const appContext = getCurrentInstance()?.appContext ?? null;
let mounted: HTMLElement[] = [];

function unmountBadges(): void {
    for (const element of mounted) {
        render(null, element);
    }
    mounted = [];
}

/** Connects the rendered Markdown with the model and puts Meteor badges into it */
async function enhance(): Promise<void> {
    await nextTick();
    if (body.value === null || spec.value === undefined) {
        return;
    }

    // Start from the plain Markdown, so enhancing twice never adds links or badges twice.
    unmountBadges();
    body.value.innerHTML = html.value;
    for (const slot of enhanceSpecBody(body.value, spec.value, props.report, props.sourceUrlTemplate)) {
        const vnode = h(MtBadge, { variant: slot.variant, size: 's' }, () => slot.label);
        vnode.appContext = appContext;
        render(vnode, slot.element);
        mounted.push(slot.element);
    }
}

function scrollToTarget(): void {
    if (props.target === null) {
        window.scrollTo(0, 0);

        return;
    }

    const element = document.getElementById(props.target);
    if (element !== null) {
        element.scrollIntoView({ block: 'start' });
        element.classList.remove('flash');
        void element.offsetWidth;
        element.classList.add('flash');
    }
}

// A live update keeps the reader where it is; navigation scrolls to the target.
watch(
    () =>
        [
            props.id,
            html.value,
            props.revision,
            body.value,
        ] as const,
    async (_, previous) => {
        const scroll = window.scrollY;
        await enhance();
        if (previous !== undefined && previous[0] === props.id) {
            window.scrollTo(0, scroll);
        } else {
            scrollToTarget();
        }
    },
    { immediate: true },
);

watch(
    () => props.target,
    () => nextTick(scrollToTarget),
);

onBeforeUnmount(unmountBadges);

function exampleNumber(exampleId: string): string {
    return exampleId.slice(props.id.length + 1);
}
</script>

<template>
    <div v-if="spec === undefined" class="page">
        <mt-empty-state headline="Unknown spec" :description="`No spec has the ID ${id}.`" icon="regular-file-search" />
    </div>
    <div v-else class="spec-layout">
        <article class="page spec">
            <nav class="crumbs">
                <a href="#/">Specs</a> /
                <a :href="domainHref(spec.domain)">{{ domain?.title ?? displayName(spec.domain) }}</a> /
                {{ displayName(spec.area) }}
            </nav>
            <header class="spec-header">
                <h1>{{ spec.title }}</h1>
                <div class="spec-meta">
                    <code>{{ spec.id }}</code>
                    <status-badge :status="spec.status" />
                    <span class="muted small">{{ spec.path }}</span>
                </div>
                <div class="stats stats--compact">
                    <stat-tile
                        :value="`${counts.verified}/${counts.total}`"
                        label="examples verified"
                        :tone="binding && counts.verified < counts.total ? 'attention' : 'default'"
                    >
                        <mt-progress-bar
                            class="stat-progress"
                            :model-value="counts.verified"
                            :max-value="Math.max(counts.total, 1)"
                            label=""
                            aria-hidden="true"
                        />
                    </stat-tile>
                    <stat-tile
                        :value="`${spec.rules.length - missingRules.length}/${spec.rules.length}`"
                        label="rules with example"
                        :tone="binding && missingRules.length > 0 ? 'attention' : 'default'"
                    />
                    <stat-tile :value="spec.openQuestions.length" label="open questions" />
                </div>
                <details v-if="spec.links.length > 0" class="links">
                    <summary>Links ({{ spec.links.length }})</summary>
                    <ul>
                        <li v-for="link in spec.links" :key="link">
                            <a :href="linkTarget(link, spec.path, report, sourceUrlTemplate) ?? undefined">{{
                                link.replace(/^(\.\.\/)+/, '')
                            }}</a>
                        </li>
                    </ul>
                </details>
            </header>
            <div ref="body" class="markdown spec-body" v-html="html" />
        </article>

        <aside class="toc">
            <template v-if="spec.rules.length > 0">
                <h4>Rules</h4>
                <ul>
                    <li v-for="rule in spec.rules" :key="rule.id">
                        <a :href="specHref(spec.id, `rule-${rule.id}`)" :title="rule.text">
                            <mt-status-dot
                                :variant="namedRules.has(rule.id) ? 'positive' : binding ? 'attention' : 'neutral'"
                                :label="namedRules.has(rule.id) ? 'Has an example' : 'No example'"
                                size="s"
                            />
                            <strong>{{ rule.id }}</strong>
                            <span class="muted">{{ rule.text }}</span>
                        </a>
                    </li>
                </ul>
            </template>
            <template v-if="spec.examples.length > 0">
                <h4>Examples</h4>
                <ul>
                    <li v-for="example in spec.examples" :key="example.id">
                        <a :href="specHref(spec.id, example.id)" :title="example.title">
                            <mt-status-dot
                                :variant="report.references[example.id] ? 'positive' : binding ? 'attention' : 'neutral'"
                                :label="report.references[example.id] ? 'Verified by a test' : 'No test'"
                                size="s"
                            />
                            <strong>{{ exampleNumber(example.id) }}</strong>
                            <span class="muted">{{ example.title }}</span>
                        </a>
                    </li>
                </ul>
            </template>
        </aside>
    </div>
</template>

<style scoped>
.stat-progress {
    margin-top: var(--scale-size-6);
}
</style>

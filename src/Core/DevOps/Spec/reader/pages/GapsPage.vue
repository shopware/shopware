<script setup lang="ts">
import { MtBanner, MtCard } from '@shopware-ag/meteor-component-library';
import { computed } from 'vue';
import type { Report } from '../../core/model.ts';
import { COVERAGE_WARNINGS, isBinding, rulesWithoutExample, uncoveredExamples } from '../../core/model.ts';
import { specHref } from '../lib/links.ts';

const props = defineProps<{ report: Report }>();

interface Gap {
    key: string;
    href: string;
    label: string;
    text: string;
}

const binding = computed(() => props.report.specs.filter((spec) => isBinding(spec.status)));

const rulesMissing = computed<Gap[]>(() =>
    binding.value.flatMap((spec) =>
        rulesWithoutExample(spec).map((ruleId) => ({
            key: `${spec.id}-${ruleId}`,
            href: specHref(spec.id, `rule-${ruleId}`),
            label: `${spec.id} ${ruleId}`,
            text: spec.rules.find((rule) => rule.id === ruleId)?.text ?? '',
        })),
    ),
);

const examplesMissing = computed<Gap[]>(() =>
    binding.value.flatMap((spec) =>
        uncoveredExamples(props.report, spec).map((exampleId) => ({
            key: exampleId,
            href: specHref(spec.id, exampleId),
            label: exampleId,
            text: spec.examples.find((example) => example.id === exampleId)?.title ?? '',
        })),
    ),
);

const questions = computed<Gap[]>(() =>
    props.report.specs.flatMap((spec) =>
        spec.openQuestions.map((question) => ({
            key: `${spec.id}-${question.id}`,
            href: specHref(spec.id, `question-${question.id}`),
            label: `${spec.id} ${question.id}`,
            text: question.text,
        })),
    ),
);

const exploring = computed<Gap[]>(() =>
    props.report.specs
        .filter((spec) => spec.status === 'exploring')
        .map((spec) => ({ key: spec.id, href: specHref(spec.id), label: spec.title, text: spec.id })),
);

/** Coverage warnings are listed in their own sections above. */
const otherWarnings = computed(() => props.report.warnings.filter((warning) => !COVERAGE_WARNINGS.has(warning.kind)));

const sections = computed(() => [
    { title: 'Rules without example', subtitle: 'Agreed and implemented specs', gaps: rulesMissing.value },
    { title: 'Examples without test', subtitle: 'Agreed and implemented specs', gaps: examplesMissing.value },
    { title: 'Open questions', subtitle: '', gaps: questions.value },
    { title: 'Specs in discovery', subtitle: '', gaps: exploring.value },
]);
</script>

<template>
    <div class="page">
        <h1>Gaps</h1>
        <p class="lead">What still needs a decision, an example or a test.</p>

        <mt-banner v-if="report.errors.length > 0" variant="critical" title="Problems in the spec files">
            <ul class="gap-list">
                <li v-for="message in report.errors" :key="message">
                    {{ message }}
                </li>
            </ul>
        </mt-banner>

        <mt-banner v-if="otherWarnings.length > 0" variant="attention" title="Warnings">
            <ul class="gap-list">
                <li v-for="warning in otherWarnings" :key="warning.message">
                    {{ warning.message }}
                </li>
            </ul>
        </mt-banner>

        <mt-card
            v-for="section in sections"
            :key="section.title"
            :title="`${section.title} (${section.gaps.length})`"
            :subtitle="section.subtitle"
        >
            <p v-if="section.gaps.length === 0" class="muted">None.</p>
            <ul v-else class="gap-list">
                <li v-for="gap in section.gaps" :key="gap.key">
                    <a :href="gap.href">{{ gap.label }}</a>
                    <span class="muted gap-text">{{ gap.text }}</span>
                </li>
            </ul>
        </mt-card>
    </div>
</template>

<style scoped>
.gap-list {
    margin: 0;
    padding-left: var(--scale-size-20);
}

.gap-list li + li {
    margin-top: var(--scale-size-6);
}

.gap-text {
    margin-left: var(--scale-size-6);
}
</style>

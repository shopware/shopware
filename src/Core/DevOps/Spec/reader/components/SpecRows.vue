<script setup lang="ts">
import { MtBadge } from '@shopware-ag/meteor-component-library';
import type { Report, Spec } from '../../core/model.ts';
import { specHref } from '../lib/links.ts';
import { coverage, coverageVariant } from '../lib/report.ts';
import StatusBadge from './StatusBadge.vue';

const props = defineProps<{ specs: Spec[]; report: Report }>();

function ratio(spec: Spec): { label: string; variant: ReturnType<typeof coverageVariant> } {
    const { verified, total } = coverage(props.report, spec);

    return { label: `${verified}/${total} verified`, variant: coverageVariant(spec, verified, total) };
}
</script>

<template>
    <p v-if="specs.length === 0" class="muted small">No specs yet</p>
    <ul v-else class="spec-rows">
        <li v-for="spec in specs" :key="spec.id">
            <a :href="specHref(spec.id)">
                <status-badge :status="spec.status" />
                <span class="spec-rows__title">{{ spec.title }}</span>
                <code>{{ spec.id }}</code>
                <mt-badge :variant="ratio(spec).variant" size="s">
                    {{ ratio(spec).label }}
                </mt-badge>
            </a>
        </li>
    </ul>
</template>

<style scoped>
.spec-rows {
    margin: 0;
    padding: 0;
    list-style: none;
}

.spec-rows a {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--scale-size-8) var(--scale-size-12);
    padding: var(--scale-size-8) var(--scale-size-10);
    border-radius: var(--border-radius-m);
    color: var(--color-text-primary-default);
    text-decoration: none;
}

.spec-rows a:hover {
    background: var(--color-elevation-surface-hover);
}

.spec-rows__title {
    flex: 1 1 10rem;
    font-weight: var(--font-weight-600);
}
</style>

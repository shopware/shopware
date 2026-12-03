<script setup lang="ts">
import { MtCard, MtEmptyState, MtProgressBar } from '@shopware-ag/meteor-component-library';
import { computed } from 'vue';
import type { Report, SpecStatus } from '../../core/model.ts';
import { isBinding, rulesWithoutExample } from '../../core/model.ts';
import SpecRows from '../components/SpecRows.vue';
import StatTile from '../components/StatTile.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { domainHref } from '../lib/links.ts';
import { coverage, displayName, specsIn } from '../lib/report.ts';

const props = defineProps<{ report: Report }>();

const totals = computed(() =>
    props.report.specs.reduce(
        (sum, spec) => {
            const { verified, total } = coverage(props.report, spec);

            return { verified: sum.verified + verified, total: sum.total + total };
        },
        { verified: 0, total: 0 },
    ),
);

const rulesMissing = computed(
    () => props.report.specs.filter((spec) => isBinding(spec.status)).flatMap(rulesWithoutExample).length,
);

const openQuestions = computed(() => props.report.specs.reduce((sum, spec) => sum + spec.openQuestions.length, 0));

const statusCounts = computed(() => {
    const counts = new Map<SpecStatus, number>();
    for (const spec of props.report.specs) {
        counts.set(spec.status, (counts.get(spec.status) ?? 0) + 1);
    }

    return [...counts];
});
</script>

<template>
    <div class="page">
        <h1>Specs</h1>
        <p class="lead">
            What merchants, shoppers and integrators can do, the rules behind it, and the examples that prove it.
        </p>

        <div class="stats">
            <stat-tile :value="report.specs.length" label="specs">
                <div class="stat-statuses">
                    <span v-for="[status, count] in statusCounts" :key="status">
                        <status-badge :status="status" /> {{ count }}
                    </span>
                </div>
            </stat-tile>
            <stat-tile :value="`${totals.verified}/${totals.total}`" label="examples verified">
                <mt-progress-bar
                    class="stat-progress"
                    :model-value="totals.verified"
                    :max-value="Math.max(totals.total, 1)"
                    label=""
                    aria-hidden="true"
                />
            </stat-tile>
            <stat-tile
                :value="rulesMissing"
                label="rules without example"
                :tone="rulesMissing > 0 ? 'attention' : 'default'"
            />
            <stat-tile :value="openQuestions" label="open questions" />
            <stat-tile
                :value="report.errors.length"
                label="errors"
                :tone="report.errors.length > 0 ? 'critical' : 'default'"
            />
        </div>

        <mt-empty-state
            v-if="report.domains.length === 0"
            headline="No domain yet"
            description="Register a domain with specs/<domain>/README.md to add specs."
            icon="regular-books"
        />

        <mt-card v-for="domain in report.domains" :key="domain.name" :title="domain.title">
            <template #headerRight>
                <a :href="domainHref(domain.name)">Open domain</a>
            </template>
            <section v-for="(description, area) in domain.areas" :key="area" class="area">
                <h3>{{ displayName(String(area)) }}</h3>
                <p class="muted small">{{ description }}</p>
                <spec-rows :specs="specsIn(report, domain.name, String(area))" :report="report" />
            </section>
        </mt-card>
    </div>
</template>

<style scoped>
.stat-statuses {
    display: flex;
    flex-wrap: wrap;
    gap: var(--scale-size-8);
    margin-top: var(--scale-size-6);
    font-size: var(--font-size-xs);
}

.stat-progress {
    margin-top: var(--scale-size-6);
}

.area + .area {
    margin-top: var(--scale-size-16);
}

.area h3 {
    margin: 0;
    font-size: var(--font-size-m);
}

.area > p {
    margin: 0 0 var(--scale-size-6);
}
</style>

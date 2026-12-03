<script setup lang="ts">
import { MtCard, MtEmptyState } from '@shopware-ag/meteor-component-library';
import { computed, nextTick, ref, watch } from 'vue';
import type { Report } from '../../core/model.ts';
import SpecRows from '../components/SpecRows.vue';
import { renderMarkdown, rewriteLinks } from '../lib/markdown.ts';
import { displayName, specsIn } from '../lib/report.ts';

const props = defineProps<{ report: Report; name: string; sourceUrlTemplate: string }>();

const domain = computed(() => props.report.domains.find((candidate) => candidate.name === props.name));
const body = ref<HTMLElement | null>(null);

// The areas are listed with their specs below, so the README's own areas table is left out.
const html = computed(() =>
    domain.value ? renderMarkdown(domain.value.body.replace(/^## Areas[\s\S]*?(?=^## |(?![\s\S]))/m, '')) : '',
);

watch(
    [html, body],
    async () => {
        await nextTick();
        if (body.value !== null && domain.value !== undefined) {
            rewriteLinks(body.value, domain.value.path, props.report, props.sourceUrlTemplate);
        }
    },
    { immediate: true },
);
</script>

<template>
    <div v-if="domain === undefined" class="page">
        <mt-empty-state headline="Unknown domain" :description="`No domain “${name}” is registered.`" icon="regular-books" />
    </div>
    <div v-else class="page">
        <nav class="crumbs"><a href="#/">Specs</a> / {{ domain.title }}</nav>
        <div ref="body" class="markdown" v-html="html" />
        <mt-card
            v-for="(description, area) in domain.areas"
            :key="area"
            :title="displayName(String(area))"
            :subtitle="description"
        >
            <spec-rows :specs="specsIn(report, domain.name, String(area))" :report="report" />
        </mt-card>
    </div>
</template>

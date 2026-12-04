<template>
    <template
        v-for="(piece, index) in pieces"
        :key="index"
    >
        <code-name
            v-if="piece.code"
            class="code-text"
            :text="piece.text"
        />
        <template v-else>{{ piece.text }}</template>
    </template>
</template>

<script setup lang="ts">/* eslint-disable sw-core-rules/valid-shopware-setup -- a part of the compare page, not a component of the Administration */

/**
 * @sw-package framework
 *
 * A text of a finding with the names of the code in it set as code, so they stand out from the words around them.
 */
import { computed } from 'vue';
import CodeName from './code-name.vue';
import { codePieces } from './findings';

const props = defineProps<{ text: string; names: readonly string[] }>();

const pieces = computed(() => codePieces(props.text, props.names));
</script>

<style>
.code-text {
    padding: 0.1em 0.35em;
    border-radius: var(--border-radius-xs);
    background: var(--color-background-tertiary-default);
    font-size: 0.875em;
    /* A name that wraps keeps its padding on every line. */
    -webkit-box-decoration-break: clone;
    box-decoration-break: clone;
}
</style>

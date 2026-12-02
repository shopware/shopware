<template>
    <span class="fix-text">
        <template
            v-for="(piece, index) in pieces"
            :key="index"
        >
            <span
                v-if="piece.code"
                class="fix-text__marker"
            >
                <code>{{ piece.text }}</code>
                <mt-button
                    class="fix-text__copy"
                    size="x-small"
                    variant="secondary"
                    square
                    ghost
                    :aria-label="copied ? 'Copied' : 'Copy the marker'"
                    @click="copy"
                >
                    <mt-icon
                        :name="copied ? 'regular-checkmark-xs' : 'regular-copy-s'"
                        size="12px"
                    />
                </mt-button>
            </span>
            <code-text
                v-else
                :text="piece.text"
                :names="names"
            />
        </template>
    </span>
</template>

<script setup lang="ts">/* eslint-disable sw-core-rules/valid-shopware-setup -- a part of the compare page, not a component of the Administration */
 
/**
 * @sw-package framework
 *
 * The text of a fix with its marker set as code, with a button that copies the whole comment of the marker, and
 * the names of the code in it set as code too.
 */
import { MtButton, MtIcon } from '@shopware-ag/meteor-component-library';
import { computed, ref } from 'vue';
import CodeText from './code-text.vue';
import { fixTextOf } from './findings';

const props = withDefaults(
    defineProps<{ fix: string; marker?: string; names?: readonly string[] }>(),
    {
        marker: undefined,
        names: () => [],
    },
);

const pieces = computed(() => fixTextOf(props.fix, props.marker));
const copied = ref(false);

/** The text may name only the tag of the marker, and the source needs the whole comment. */
function copy(): void {
    void navigator.clipboard?.writeText(props.marker ?? '').catch(() => {
        // A page opened as a file may not get the clipboard; the marker stays selectable in the text.
    });
    copied.value = true;
    setTimeout(() => {
        copied.value = false;
    }, 1500);
}
</script>

<style>
/* The marker and its button are a part of their sentence, and the marker wraps between its words. */
.fix-text__marker code {
    padding: 1px 4px;
    border-radius: var(--border-radius-xs);
    background: var(--color-background-tertiary-default);
    overflow-wrap: break-word;
    /* A marker that wraps keeps its padding on every line. */
    -webkit-box-decoration-break: clone;
    box-decoration-break: clone;
}

/* The button is taller than the text, and the negative margins keep it from making its line taller. */
.fix-text__copy {
    vertical-align: middle;
    margin: -4px 0 -4px 2px;
    border-color: transparent;
}
</style>

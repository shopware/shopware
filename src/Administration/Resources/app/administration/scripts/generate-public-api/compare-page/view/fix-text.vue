<template>
    <span
        class="fix-text"
        :class="{ 'is--copyable': copyable }"
    >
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
                    v-if="copyable"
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
    defineProps<{ fix: string; marker?: string; copyable?: boolean; names?: readonly string[] }>(),
    {
        marker: undefined,
        copyable: true,
        names: () => [],
    },
);

/** A full stop after a marker would wrap to a line of its own, and the marker ends the sentence well enough. */
const pieces = computed(() =>
    fixTextOf(props.fix, props.marker).filter(({ text }, index, all) => !(text.trim() === '.' && all[index - 1]?.code)),
);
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
/* With the code of the fix below it, a marker is a part of its sentence and wraps with it. */
.fix-text__marker {
    display: inline;
    max-width: 100%;
}

/* Without code below it, the marker stands below its sentence with its button and breaks between its words. */
.fix-text.is--copyable .fix-text__marker {
    display: block;
    margin-top: 4px;
}

.fix-text.is--copyable .fix-text__marker code {
    overflow-wrap: break-word;
}

.fix-text__marker code {
    padding: 1px 4px;
    border-radius: var(--border-radius-xs);
    background: var(--color-background-tertiary-default);
    overflow-wrap: anywhere;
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

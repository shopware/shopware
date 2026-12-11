<script setup lang="ts">
withDefaults(defineProps<{ value: string | number; label: string; tone?: 'default' | 'attention' | 'critical' }>(), {
    tone: 'default',
});
</script>

<template>
    <div :class="['stat-tile', `stat-tile--${tone}`]">
        <div class="stat-tile__value">{{ value }}</div>
        <div class="stat-tile__label">{{ label }}</div>
        <slot />
    </div>
</template>

<style scoped>
.stat-tile {
    padding: var(--scale-size-12) var(--scale-size-16);
    border: 1px solid var(--color-border-secondary-default);
    border-radius: var(--border-radius-card);
    background: var(--color-elevation-surface-raised);
}

.stat-tile__value {
    color: var(--color-text-primary-default);
    font-size: var(--font-size-2xl);
    font-weight: var(--font-weight-700);
    line-height: var(--font-line-height-2xl);
}

.stat-tile--attention .stat-tile__value {
    color: var(--color-text-attention-default);
}

.stat-tile--critical .stat-tile__value {
    color: var(--color-text-critical-default);
}

.stat-tile__label {
    color: var(--color-text-secondary-default);
    font-size: var(--font-size-xs);
}
</style>

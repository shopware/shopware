<script setup lang="ts">
import { MtBadge } from '@shopware-ag/meteor-component-library';
import type { SpecStatus } from '../../core/model.ts';
import { STATUS_VARIANTS } from '../lib/report.ts';

defineProps<{ status: SpecStatus }>();
</script>

<template>
    <mt-badge :variant="STATUS_VARIANTS[status]" size="s" status-indicator>
        {{ status }}
    </mt-badge>
</template>

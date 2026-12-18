<script setup lang="ts">
/** The link component of the Meteor navigation: the reader routes with the URL hash, so `to` is the href. */
defineProps<{ to: string }>();
</script>

<template>
    <a :href="to"><slot /></a>
</template>

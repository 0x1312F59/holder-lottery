<script setup lang="ts">
// A pixel coin marking a prize tier.
defineProps<{ label?: string | number; colour?: string }>();
</script>

<template>
    <span class="badge" :class="`badge-${colour ?? 'gold'}`" aria-hidden="true">{{ label }}</span>
</template>

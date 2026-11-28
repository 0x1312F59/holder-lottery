<script setup lang="ts">
import type { RoundStatus } from '../lib/api';

defineProps<{ status: RoundStatus }>();

const LABELS: Record<RoundStatus, string> = {
    upcoming: 'Opens soon',
    open: 'Taking tickets',
    ended: 'Drawing',
    closed: 'Drawing',
    drawn: 'Drawn',
    empty: 'No tickets, carried over',
    voided: 'Not drawn, carried over',
};
</script>

<template>
    <span class="status" :class="`status-${status}`">{{ LABELS[status] }}</span>
</template>

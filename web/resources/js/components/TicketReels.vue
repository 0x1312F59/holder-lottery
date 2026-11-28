<script setup lang="ts">
import { computed } from 'vue';

import { ticketNo } from '../lib/format';

// A ticket number on slot-machine reels, one per digit. When spinning, each reel runs through
// two turns of 0-9 and stops on its digit, a little after the reel to its left.
const props = defineProps<{ ticket: number; colour: string; spinning?: boolean; startDelay?: number }>();

const TURNS = Array.from({ length: 20 }, (_, i) => String(i % 10));
const digits = computed(() => ticketNo(props.ticket).split(''));
</script>

<template>
    <span class="reels" :class="[`reels-${colour}`, { 'reels-spinning': spinning }]" role="img" :aria-label="`Ticket ${ticketNo(ticket)}`">
        <span v-for="(digit, i) in digits" :key="i" class="reel">
            <span
                class="reel-strip"
                :style="{
                    '--stop': spinning ? 20 : 0,
                    '--delay': `${(startDelay ?? 0) + i * 220}ms`,
                    '--spin': `${1200 + i * 180}ms`,
                }"
            >
                <template v-if="spinning"><span v-for="(n, j) in TURNS" :key="j">{{ n }}</span></template>
                <span>{{ digit }}</span>
            </span>
        </span>
    </span>
</template>

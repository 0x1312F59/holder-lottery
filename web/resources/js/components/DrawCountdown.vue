<script setup lang="ts">
import { computed } from 'vue';

import { countdown } from '../lib/format';
import { chainNow } from '../lib/live';

const props = defineProps<{ endsAt: number }>();
const left = computed(() => props.endsAt - chainNow.value);
const parts = computed(() => countdown(left.value));
</script>

<template>
    <div class="countdown" role="timer">
        <p class="countdown-label">Time left to claim</p>
        <p v-if="left <= 0" class="countdown-now">Drawing now</p>
        <div v-else class="countdown-parts">
            <div><b>{{ parts.days }}</b><span class="countdown-unit">day</span></div>
            <span class="countdown-sep" aria-hidden="true">:</span>
            <div><b>{{ parts.hours }}</b><span class="countdown-unit">hr</span></div>
            <span class="countdown-sep" aria-hidden="true">:</span>
            <div><b>{{ parts.minutes }}</b><span class="countdown-unit">min</span></div>
            <span class="countdown-sep" aria-hidden="true">:</span>
            <div><b>{{ parts.seconds }}</b><span class="countdown-unit">sec</span></div>
        </div>
    </div>
</template>

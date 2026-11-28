<script setup lang="ts">
import { when } from '../lib/format';
import { chainNow } from '../lib/live';
import { session, travel } from '../lib/session';

// The local chain's clock, which the demo can move forward.
</script>

<template>
    <div class="clock" aria-label="Demo clock">
        <p>
            Demo chain, clock at <b>{{ when(chainNow) }}</b>. Move it forward to see a draw.
        </p>
        <button class="button button-quiet" :disabled="session.busy !== null" @click="travel('day')">Skip a day</button>
        <button class="button button-quiet" :disabled="session.busy !== null" @click="travel('draw')">
            {{ session.busy === 'time' ? 'Moving the clock…' : 'Skip to the draw' }}
        </button>
    </div>
</template>

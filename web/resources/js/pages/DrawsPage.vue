<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import StatusTag from '../components/StatusTag.vue';
import { api, type Round } from '../lib/api';
import { day, displayName, drawNo, money } from '../lib/format';
import { live } from '../lib/live';

const rounds = ref<Round[] | null>(null);
const symbol = computed(() => live.state?.tokens.prize.symbol ?? '');
watch(() => live.version, async () => (rounds.value = await api.rounds()), { immediate: true });
</script>

<template>
    <section class="section section-first" aria-labelledby="draws-title">
        <div class="section-head">
            <h1 id="draws-title" class="page-title">Replays</h1>
            <p>Open a draw to replay it and check it against the chain.</p>
        </div>
        <table v-if="rounds" class="board">
            <thead>
                <tr>
                    <th scope="col">Draw</th>
                    <th scope="col" class="hide-small">Closed</th>
                    <th scope="col"></th>
                    <th scope="col" class="hide-small">Jackpot winner</th>
                    <th scope="col" class="num hide-small">Tickets</th>
                    <th scope="col" class="num">Prizes</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="round in rounds" :key="round.number">
                    <td class="rank"><RouterLink :to="`/draws/${drawNo(round.number)}`">{{ drawNo(round.number) }}</RouterLink></td>
                    <td class="hide-small">{{ day(round.ends_at) }}</td>
                    <td><StatusTag :status="round.status" /></td>
                    <td class="hide-small">{{ round.winners[0] ? displayName(round.winners[0]) : '' }}</td>
                    <td class="num hide-small">{{ round.tickets }}</td>
                    <td class="num">{{ money(round.pool.amount) }} <small class="muted">{{ symbol }}</small></td>
                </tr>
            </tbody>
        </table>
    </section>
</template>

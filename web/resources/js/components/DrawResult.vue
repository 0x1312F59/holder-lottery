<script setup lang="ts">
import type { Round } from '../lib/api';
import { displayName, drawNo, money, tier } from '../lib/format';
import TicketReels from './TicketReels.vue';

defineProps<{ round: Round; symbol: string; you?: string | null; spinning?: boolean }>();
</script>

<template>
    <ol v-if="round.winners.length" class="result">
        <li v-for="winner in round.winners" :key="winner.tier" class="result-row">
            <span class="result-tier" :class="`result-tier-${winner.tier}`">{{ tier(winner.tier).name }}</span>
            <TicketReels :ticket="winner.ticket" :colour="tier(winner.tier).colour" :spinning="spinning" :start-delay="winner.tier * 900" />
            <span class="result-winner" :class="{ 'result-you': winner.address === you }">
                {{ winner.address === you ? 'You won' : displayName(winner) }}
                <span class="result-winner-note">{{ winner.collected ? 'Collected' : 'Not collected yet' }}</span>
            </span>
            <span class="result-prize">{{ money(winner.prize.amount) }} {{ symbol }}</span>
        </li>
    </ol>
    <p v-else-if="round.status === 'empty'" class="carried">
        Nobody claimed tickets for draw {{ drawNo(round.number) }}, so its
        {{ money(round.carried_out?.amount ?? round.pool.amount) }} {{ symbol }} moved to draw {{ drawNo(round.carried_out?.to_round ?? round.number + 1) }}.
    </p>
    <p v-else-if="round.status === 'voided'" class="carried">
        Draw {{ drawNo(round.number) }} was not drawn in time, so its
        {{ money(round.carried_out?.amount ?? round.pool.amount) }} {{ symbol }} moved to draw {{ drawNo(round.carried_out?.to_round ?? round.number + 1) }}.
    </p>
    <p v-else class="carried muted">The reels have not spun yet.</p>
</template>

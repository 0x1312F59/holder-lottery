<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import DrawCountdown from '../components/DrawCountdown.vue';
import DrawResult from '../components/DrawResult.vue';
import PlayerPanel from '../components/PlayerPanel.vue';
import PrizeBadge from '../components/PrizeBadge.vue';
import { drawNo, money, tier, when } from '../lib/format';
import { live } from '../lib/live';
import { session } from '../lib/session';

const state = computed(() => live.state!);
const round = computed(() => state.value.current);
const latest = computed(() => state.value.latest_draw);
const symbol = computed(() => state.value.tokens.prize.symbol);

// The reels spin for a draw this browser has not seen yet; afterwards they just show the result.
const SEEN = 'holder-lottery.seen-draw';
const SPIN_MS = 5000;
const spinning = ref(false);
const spinKey = ref(0);

function spin() {
    spinning.value = true;
    spinKey.value++;
    setTimeout(() => (spinning.value = false), SPIN_MS);
}

watch(
    () => latest.value?.number,
    (number) => {
        if (number === undefined || number <= Number(localStorage.getItem(SEEN) ?? -1)) return;
        localStorage.setItem(SEEN, String(number));
        spin();
    },
    { immediate: true },
);
</script>

<template>
    <section class="week" aria-labelledby="week-title">
        <div class="screen">
            <h1 id="week-title" class="week-title">Draw {{ drawNo(round.number) }}, {{ when(round.ends_at) }}</h1>
            <p class="week-pool-label">Prize pool</p>
            <p class="week-pool">{{ money(round.pool.amount) }}<small>{{ symbol }}</small></p>
            <p v-if="round.carried_in.base_units !== '0'" class="week-carried">
                Includes {{ money(round.carried_in.amount) }} {{ symbol }} carried over from a draw nobody won.
            </p>
            <ul class="prize-split">
                <li v-for="prize in round.prizes" :key="prize.tier">
                    <PrizeBadge :label="prize.tier + 1" :colour="tier(prize.tier).colour" />
                    <div>
                        <span class="prize-split-amount">{{ money(prize.amount) }}</span>
                        <span class="prize-split-name">{{ tier(prize.tier).name }}, {{ prize.bps / 100 }}%</span>
                    </div>
                </li>
            </ul>
            <DrawCountdown :ends-at="round.ends_at" />
            <p class="week-tally">
                {{ round.tickets }} tickets from {{ round.entrants }} {{ round.entrants === 1 ? 'player' : 'players' }} so far.
            </p>
        </div>

        <PlayerPanel v-if="live.player" :state="state" :player="live.player" />
        <p v-else class="empty">Choose a player to see your tickets.</p>
    </section>

    <section v-if="latest" class="section" aria-labelledby="last-draw">
        <div class="section-head">
            <h2 id="last-draw">Draw {{ drawNo(latest.number) }} results</h2>
            <p>
                {{ latest.tickets }} tickets, drawn {{ when(latest.drawn_at ?? latest.ends_at) }}.
                <RouterLink :to="`/draws/${drawNo(latest.number)}`">Watch the replay</RouterLink>
                <button class="button button-quiet inline-button" :disabled="spinning" @click="spin">Spin again</button>
            </p>
        </div>
        <DrawResult :key="spinKey" :round="latest" :symbol="symbol" :you="session.address" :spinning="spinning" />
    </section>

    <section class="section" aria-labelledby="how">
        <div class="section-head">
            <h2 id="how">How to play</h2>
        </div>
        <ol class="steps">
            <li>
                <h3>Hold</h3>
                <p>
                    When a draw opens, every {{ state.rules.hold_per_ticket }} {{ state.tokens.hold.symbol }} in your wallet
                    becomes a ticket, up to {{ state.rules.max_tickets }}. Tokens bought or moved after that count from the next draw.
                </p>
            </li>
            <li>
                <h3>Claim</h3>
                <p>Claim your tickets any time before the draw. Tickets nobody claims stay out of the draw.</p>
            </li>
            <li>
                <h3>Spin</h3>
                <p>
                    Each prize gets its own winning ticket, picked from a secret set in advance and a block mined after
                    tickets close. Every replay shows how to check it.
                </p>
            </li>
        </ol>
    </section>
</template>

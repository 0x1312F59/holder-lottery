<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import DrawResult from '../components/DrawResult.vue';
import PrizeBadge from '../components/PrizeBadge.vue';
import StatusTag from '../components/StatusTag.vue';
import { api, ApiError, type RoundDetail } from '../lib/api';
import { displayName, money, ticketNo, ticketRange, tier, when } from '../lib/format';
import { live } from '../lib/live';
import { session } from '../lib/session';
import { verifyDraw } from '../lib/verify';

const props = defineProps<{ draw: number }>();
const round = ref<RoundDetail | null>(null);
const missing = ref(false);
// A replay spins the reels once when the page opens.
const spinning = ref(true);
setTimeout(() => (spinning.value = false), 5000);
const symbol = computed(() => live.state?.tokens.prize.symbol ?? '');

watch(
    () => [props.draw, live.version],
    async () => {
        try {
            round.value = await api.round(props.draw - 1);
            missing.value = false;
        } catch (error) {
            if (error instanceof ApiError && error.status === 404) missing.value = true;
        }
    },
    { immediate: true },
);

const check = computed(() => (round.value ? verifyDraw(round.value) : null));
const total = computed(() => round.value?.proof?.total_tickets ?? round.value?.tickets ?? 0);
const share = (count: number) => `${(count / Math.max(1, total.value)) * 100}%`;
</script>

<template>
    <p v-if="missing" class="empty">There is no draw {{ draw }} yet. <RouterLink to="/draws">See all replays</RouterLink></p>
    <template v-else-if="round">
        <section class="section section-first" aria-labelledby="draw-title">
            <div class="section-head">
                <h1 id="draw-title" class="page-title">Draw {{ draw }}</h1>
                <p>
                    <StatusTag :status="round.status" />
                    {{ money(round.pool.amount) }} {{ symbol }}, {{ round.tickets }} tickets from {{ round.entrants }} holders,
                    closed {{ when(round.ends_at) }}
                </p>
            </div>
            <DrawResult :round="round" :symbol="symbol" :you="session.address" :spinning="spinning" />
        </section>

        <section v-if="round.entries.length" class="section" aria-labelledby="map-title">
            <div class="section-head">
                <h2 id="map-title">Where the winning tickets fell</h2>
                <p>Each block is one holder's tickets, in the order they claimed them.</p>
            </div>
            <div class="ticket-map" role="img" :aria-label="`${round.entrants} holders, ${round.tickets} tickets`">
                <div
                    v-for="(entry, i) in round.entries"
                    :key="entry.tx_hash"
                    class="ticket-map-entry"
                                        :style="{ width: share(entry.count), '--mix': i % 2 ? '45%' : '0%' }"
                    :title="`${displayName(entry)}: ${ticketRange(entry.first_ticket, entry.count)}`"
                ></div>
                <span
                    v-for="winner in round.winners"
                    :key="winner.tier"
                    class="ticket-map-pin"
                    :style="{ left: share(winner.ticket + 0.5) }"
                >
                    <PrizeBadge :label="winner.tier + 1" :colour="tier(winner.tier).colour" />
                </span>
            </div>
            <div class="ticket-map-legend"><span>{{ ticketNo(0) }}</span><span>{{ ticketNo(Math.max(0, total - 1)) }}</span></div>
        </section>

        <section v-if="round.proof" class="section" aria-labelledby="proof-title">
            <div class="section-head">
                <h2 id="proof-title">Check this draw yourself</h2>
                <p>Your browser just redid the contract's arithmetic from public data.</p>
            </div>
            <ol v-if="check && round.proof.secret" class="checks">
                <li>
                    <div>
                        <h3>The secret was fixed before anyone claimed a ticket</h3>
                        <p>
                            The operator committed to a chain of hashes when the lottery was deployed. The secret revealed
                            for this draw must hash to the previous link, so it could not be picked after seeing the tickets.
                        </p>
                        <code class="hash">keccak256({{ round.proof.secret }})</code>
                        <code class="hash">= {{ round.proof.commitment }}</code>
                    </div>
                    <span class="verdict" :class="check.secretMatches ? 'verdict-ok' : 'verdict-bad'">{{ check.secretMatches ? 'Matches' : 'Does not match' }}</span>
                </li>
                <li>
                    <div>
                        <h3>The seed mixes in a block nobody could predict</h3>
                        <p>
                            When tickets closed, the contract named the next block, number {{ round.proof.target_block }}. Its hash did not
                            exist yet. The seed combines the secret, that hash and the draw number.
                        </p>
                        <code class="hash">block hash {{ round.proof.target_hash }}</code>
                        <code class="hash">seed {{ check.seed }}</code>
                    </div>
                    <span class="verdict" :class="check.seedMatches ? 'verdict-ok' : 'verdict-bad'">{{ check.seedMatches ? 'Matches' : 'Does not match' }}</span>
                </li>
                <li>
                    <div>
                        <h3>Each prize's ticket follows from the seed</h3>
                        <p>Ticket = hash of the seed and the prize number, modulo the {{ round.proof.total_tickets }} tickets claimed.</p>
                        <code v-for="w in check.winners" :key="w.tier" class="hash">
                            {{ tier(w.tier).name }}: ticket {{ ticketNo(w.ticket) }}, held by {{ w.holder ? displayName({ address: w.holder, name: round.entries.find((e) => e.address === w.holder)?.name ?? null }) : 'nobody' }}
                        </code>
                    </div>
                    <span class="verdict" :class="check.winners.every((w) => w.matches) ? 'verdict-ok' : 'verdict-bad'">
                        {{ check.winners.every((w) => w.matches) ? 'Matches' : 'Does not match' }}
                    </span>
                </li>
            </ol>
            <p v-else class="muted">
                Tickets are closed. The winning tickets come from block {{ round.proof.target_block }}, which the keeper draws from
                as soon as it is mined.
            </p>
        </section>

        <section v-if="round.entries.length" class="section" aria-labelledby="entries-title">
            <div class="section-head">
                <h2 id="entries-title">Tickets</h2>
            </div>
            <ul class="entries">
                <li v-for="entry in round.entries" :key="entry.tx_hash">
                    {{ entry.address === session.address ? 'You' : displayName(entry) }}
                    <span class="entries-range">{{ ticketRange(entry.first_ticket, entry.count) }}</span>
                </li>
            </ul>
        </section>
        <RouterLink to="/draws" class="back">All replays</RouterLink>
    </template>
</template>

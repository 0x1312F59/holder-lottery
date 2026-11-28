<script setup lang="ts">
import { computed, ref } from 'vue';

import type { LotteryState, Player } from '../lib/api';
import { amount, displayName, drawNo, money, ticketRange, when } from '../lib/format';
import { buyHold, claimTickets, collectPrizes, session } from '../lib/session';

// The visitor's side of the machine: their tickets for this draw and what they can do next.
const props = defineProps<{ state: LotteryState; player: Player }>();

const round = computed(() => props.state.current);
const open = computed(() => round.value.status === 'open');
const claimed = computed(() => props.player.current.claimed);
const eligible = computed(() => props.player.current.eligible);
const prize = computed(() => props.state.tokens.prize.symbol);
const hold = computed(() => props.state.tokens.hold.symbol);
const capped = computed(() => eligible.value === props.state.rules.max_tickets);
const buyAmount = ref('1000');
</script>

<template>
    <article class="player frame-box" aria-labelledby="player-title">
        <header>
            <div class="player-head">
                <h2 id="player-title">Player 1</h2>
                <span class="player-draw">Draw {{ drawNo(round.number) }}</span>
            </div>
            <p class="player-holder">{{ displayName(player) }}, holding {{ amount(player.hold_balance) }} {{ hold }}</p>
        </header>

        <div class="player-body">
            <template v-if="claimed">
                <p class="credits"><b>{{ claimed.count }}</b><span>{{ claimed.count === 1 ? 'ticket' : 'tickets' }} in play</span></p>
                <p class="player-range">No. {{ ticketRange(claimed.first_ticket, claimed.count) }}</p>
                <p class="player-note">You're in. The reels spin on {{ when(round.ends_at) }}.</p>
            </template>
            <template v-else-if="eligible > 0 && open">
                <p class="credits"><b>{{ eligible }}</b><span>{{ eligible === 1 ? 'ticket' : 'tickets' }} to claim</span></p>
                <p class="player-note">
                    One ticket for every {{ state.rules.hold_per_ticket }} {{ hold }} you held when this draw opened{{
                        capped ? `, up to the limit of ${state.rules.max_tickets}` : ''
                    }}. Claim them to play.
                </p>
            </template>
            <template v-else-if="!open">
                <p class="credits"><b>0</b><span>tickets</span></p>
                <p class="player-note">Claims for this draw are closed. The next draw opens in a moment.</p>
            </template>
            <template v-else>
                <p class="credits"><b>0</b><span>tickets this draw</span></p>
                <p class="player-note">
                    Tickets come from what you held when this draw opened, and that was less than
                    {{ state.rules.hold_per_ticket }} {{ hold }}.
                    <template v-if="player.next_round_tickets > 0">Keep your {{ amount(player.hold_balance) }} {{ hold }} and you'll have {{ player.next_round_tickets }} next draw.</template>
                </p>
            </template>
        </div>

        <dl class="player-facts">
            <dt>Holdings counted</dt>
            <dd>{{ when(round.snapshot_at) }}</dd>
            <dt>Next draw</dt>
            <dd>{{ player.next_round_tickets }} tickets, if you keep holding</dd>
        </dl>

        <div class="player-actions">
            <button v-if="!claimed && eligible > 0 && open" class="button button-big" :disabled="session.busy !== null" @click="claimTickets">
                {{ session.busy === 'claim' ? 'Claiming…' : `Claim ${eligible} ${eligible === 1 ? 'ticket' : 'tickets'}` }}
            </button>
            <span v-else-if="claimed" class="entered">Entered</span>
            <button
                v-if="state.demo && !session.wallet"
                class="button button-quiet"
                :disabled="session.busy !== null"
                @click="buyHold(buyAmount)"
            >
                {{ session.busy === 'buy' ? 'Buying…' : `Buy ${amount(buyAmount)} ${hold}` }}
            </button>
        </div>

        <div v-if="player.unclaimed.length" class="winnings">
            <p>
                You won in draw {{ player.unclaimed.map((u) => drawNo(u.round)).join(', ') }}
                <strong>{{ money(player.unclaimed_total.amount) }} {{ prize }}</strong>
            </p>
            <button class="button" :disabled="session.busy !== null" @click="collectPrizes">
                {{ session.busy === 'collect' ? 'Collecting…' : 'Collect prize' }}
            </button>
        </div>

        <p v-if="session.message" class="flash" role="status">{{ session.message }}</p>
        <p v-if="session.error" class="flash flash-error" role="alert">{{ session.error }}</p>
    </article>
</template>

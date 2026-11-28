<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import PrizeBadge from '../components/PrizeBadge.vue';
import { api, type Leaderboard } from '../lib/api';
import { day, displayName, drawNo, money, shortAddress, ticketNo, tier } from '../lib/format';
import { live } from '../lib/live';
import { session } from '../lib/session';

const board = ref<Leaderboard | null>(null);
const symbol = computed(() => live.state?.tokens.prize.symbol ?? '');
watch(() => live.version, async () => (board.value = await api.leaderboard()), { immediate: true });

/** A row of small coins, one per win: gold for a jackpot. */
const ordinal = (n: number) => `${n}${['th', 'st', 'nd', 'rd'][n % 100 > 10 && n % 100 < 14 ? 0 : n % 10] ?? 'th'}`;

const tally = (row: Leaderboard['hall_of_fame'][number]) =>
    Array.from({ length: row.wins }, (_, i) => (i < row.jackpots ? 'gold' : 'cyan'));
</script>

<template>
    <section class="section section-first" aria-labelledby="winners-title">
        <div class="section-head">
            <h1 id="winners-title" class="page-title">High scores</h1>
            <p v-if="live.state">
                {{ money(live.state.totals.prizes_awarded.amount) }} {{ symbol }} won over {{ live.state.totals.rounds_drawn }} draws.
            </p>
        </div>

        <div v-if="board" class="two-columns">
            <div>
                <table v-if="board.hall_of_fame.length" class="board scores">
                    <thead>
                        <tr>
                            <th scope="col"><span class="sr-only">Rank</span></th>
                            <th scope="col">Player</th>
                            <th scope="col" class="hide-small">Wins</th>
                            <th scope="col" class="num hide-small">Biggest</th>
                            <th scope="col" class="num">Score</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, i) in board.hall_of_fame" :key="row.address" :class="{ 'is-you': row.address === session.address }">
                            <td class="rank">{{ ordinal(i + 1) }}</td>
                            <td class="player-cell">
                                {{ row.address === session.address ? 'You' : displayName(row) }}
                                <span class="player-cell-note">{{ shortAddress(row.address) }}, {{ row.tickets_played }} tickets in {{ row.rounds_played }} draws</span>
                            </td>
                            <td class="hide-small">
                                <span class="tally" :aria-label="`${row.wins} wins, ${row.jackpots} jackpots`">
                                    <PrizeBadge v-for="(colour, j) in tally(row)" :key="j" :colour="colour" />
                                </span>
                            </td>
                            <td class="num hide-small">{{ money(row.biggest_prize.amount) }}</td>
                            <td class="num">{{ money(row.total_won.amount) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="empty">No draws yet. The first winners appear here after the first draw.</p>
            </div>

            <aside aria-labelledby="recent-title">
                <h2 id="recent-title" class="aside-title">Latest wins</h2>
                <ol class="recent">
                    <li v-for="win in board.recent" :key="`${win.round}-${win.tier}`">
                        <PrizeBadge :label="win.tier + 1" :colour="tier(win.tier).colour" />
                        <div class="recent-who">
                            {{ win.address === session.address ? 'You' : displayName(win) }}
                            <span class="recent-meta">
                                <RouterLink :to="`/draws/${drawNo(win.round)}`">Draw {{ drawNo(win.round) }}</RouterLink>,
                                ticket {{ ticketNo(win.ticket) }}, {{ day(win.drawn_at) }}
                            </span>
                        </div>
                        <strong>{{ money(win.prize.amount) }}</strong>
                    </li>
                </ol>
            </aside>
        </div>
    </section>
</template>

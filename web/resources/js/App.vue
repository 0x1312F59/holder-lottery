<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';

import DemoClock from './components/DemoClock.vue';
import PrizeBadge from './components/PrizeBadge.vue';
import { amount, displayName, drawNo, money } from './lib/format';
import { live } from './lib/live';
import { choose, session, useWallet } from './lib/session';
import { hasWallet } from './lib/wallet';

const route = useRoute();

const selected = computed({
    get: () => (session.wallet ? 'wallet' : (session.address ?? '')),
    set: (value: string) => (value === 'wallet' ? void useWallet() : choose(value)),
});

const credits = computed(() => {
    const player = live.player;
    if (!player) return 0;
    return player.current.claimed?.count ?? player.current.eligible;
});
</script>

<template>
    <div class="frame">
        <header class="marquee">
            <RouterLink to="/" class="wordmark" aria-label="Holder Lottery, this week's draw">
                <PrizeBadge label="H" colour="magenta" />
                Holder Lottery
            </RouterLink>
            <nav class="mainnav" aria-label="Sections">
                <RouterLink to="/" exact-active-class="router-link-active" active-class="">Play</RouterLink>
                <RouterLink to="/winners">High scores</RouterLink>
                <RouterLink to="/draws" :class="{ 'router-link-active': route.path.startsWith('/draws') }">Replays</RouterLink>
            </nav>
            <label v-if="session.players.length || hasWallet()" class="playing-as">
                Player
                <select v-model="selected">
                    <option v-for="player in session.players" :key="player.address" :value="player.address">{{ player.name }}</option>
                    <option v-if="hasWallet()" value="wallet">{{ session.wallet ? 'Your wallet' : 'Connect a wallet' }}</option>
                </select>
            </label>
        </header>

        <ul v-if="live.state" class="hud" aria-label="Scoreboard">
            <li>
                <span class="hud-label">1UP</span>
                <span class="hud-value">{{ live.player ? displayName(live.player) : '-' }}</span>
            </li>
            <li>
                <span class="hud-label">{{ live.state.tokens.hold.symbol }}</span>
                <span class="hud-value">{{ live.player ? amount(live.player.hold_balance) : '-' }}</span>
            </li>
            <li>
                <span class="hud-label">Credits</span>
                <span class="hud-value hud-coin">{{ credits }}</span>
            </li>
            <li>
                <span class="hud-label">Draw</span>
                <span class="hud-value">{{ drawNo(live.state.current.number) }}</span>
            </li>
            <li v-if="live.state.high_score">
                <span class="hud-label">Hi-score</span>
                <span class="hud-value hud-coin">{{ displayName(live.state.high_score) }} {{ money(live.state.high_score.total_won.amount) }}</span>
            </li>
        </ul>

        <DemoClock v-if="live.state?.demo" />

        <p v-if="live.error && !live.state" class="empty">The lottery could not be reached: {{ live.error }}</p>
        <RouterView v-else-if="live.state" />
    </div>
</template>

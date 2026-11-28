// The lottery state, refreshed every two seconds, and a clock that follows the chain's.

import { computed, reactive, ref } from 'vue';

import { api, type LotteryState, type Player } from './api';

export const live = reactive({
    state: null as LotteryState | null,
    player: null as Player | null,
    error: null as string | null,
    /** Bumped whenever the data changes, so pages can refetch their own views. */
    version: 0,
});

let address: string | null = null;
let fetchedAt = 0;
const tick = ref(Date.now());
setInterval(() => (tick.value = Date.now()), 1000);

/**
 * The chain's time now. The demo chain runs ahead of the wall clock after replaying its first
 * weeks, so time is always read from the latest block and moved forward locally.
 */
export const chainNow = computed(() => (live.state ? live.state.chain.time + Math.floor((tick.value - fetchedAt) / 1000) : 0));

export function watchPlayer(next: string | null): void {
    address = next;
    live.player = null;
    void refresh();
}

let signature = '';

export async function refresh(): Promise<void> {
    try {
        const [state, player] = await Promise.all([api.lottery(), address ? api.player(address) : Promise.resolve(null)]);
        fetchedAt = Date.now();
        live.state = state;
        if (!address || player?.address === address.toLowerCase()) live.player = player;
        live.error = null;
        const next = JSON.stringify([state.current, state.latest_draw, state.totals, player]);
        if (next !== signature) {
            signature = next;
            live.version++;
        }
    } catch (error) {
        live.error = error instanceof Error ? error.message : String(error);
    }
}

export function startPolling(): void {
    void refresh();
    setInterval(refresh, 2000);
}

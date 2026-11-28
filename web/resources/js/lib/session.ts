// Who the visitor plays as: a demo player (transactions signed by the local app) or their own
// browser wallet (transactions signed in the wallet).

import { reactive } from 'vue';

import { api, type DemoPlayer } from './api';
import { money } from './format';
import { live, refresh, watchPlayer } from './live';
import { connectWallet, sendClaimPrizes, sendClaimTickets } from './wallet';

const STORAGE = 'holder-lottery.player';

export const session = reactive({
    players: [] as DemoPlayer[],
    address: null as string | null,
    wallet: false,
    busy: null as null | 'claim' | 'collect' | 'buy' | 'time',
    message: null as string | null,
    error: null as string | null,
});

export async function startSession(): Promise<void> {
    try {
        session.players = await api.demoPlayers();
    } catch {
        session.players = []; // not a demo deployment: play with a wallet
    }
    const saved = localStorage.getItem(STORAGE);
    const known = session.players.find((p) => p.address === saved);
    if (known) choose(known.address);
    else if (session.players.length) choose(session.players.find((p) => p.visitor)?.address ?? session.players[0]!.address);
}

export function choose(address: string, wallet = false): void {
    session.address = address.toLowerCase();
    session.wallet = wallet;
    session.message = null;
    session.error = null;
    if (!wallet) localStorage.setItem(STORAGE, session.address);
    watchPlayer(session.address);
}

export async function useWallet(): Promise<void> {
    const state = live.state;
    if (!state) return;
    try {
        choose(await connectWallet(state), true);
    } catch (error) {
        session.error = error instanceof Error ? error.message.split('\n')[0]! : String(error);
    }
}

/** Runs an action, then waits until the indexed data shows its effect. */
async function act(kind: NonNullable<typeof session.busy>, run: () => Promise<unknown>, done: () => boolean, message: string) {
    session.busy = kind;
    session.error = null;
    session.message = null;
    try {
        await run();
        for (let i = 0; i < 30 && !done(); i++) {
            await new Promise((resolve) => setTimeout(resolve, 700));
            await refresh();
        }
        session.message = message;
    } catch (error) {
        session.error = error instanceof Error ? error.message.split('\n')[0]! : String(error);
    } finally {
        session.busy = null;
    }
}

export function claimTickets(): Promise<void> {
    const address = session.address!;
    const count = live.player?.current.eligible ?? 0;
    return act(
        'claim',
        () => (session.wallet ? sendClaimTickets(live.state!, address) : api.demoClaim(address)),
        () => live.player?.current.claimed != null,
        `${count} tickets are in this week's draw.`,
    );
}

export function collectPrizes(): Promise<void> {
    const address = session.address!;
    const rounds = (live.player?.unclaimed ?? []).map((u) => u.round);
    const total = live.player?.unclaimed_total.amount ?? '0';
    return act(
        'collect',
        () => (session.wallet ? sendClaimPrizes(live.state!, address, rounds) : api.demoCollect(address, rounds)),
        () => (live.player?.unclaimed.length ?? 0) === 0,
        `${money(total)} ${live.state?.tokens.prize.symbol ?? ''} sent to your wallet.`,
    );
}

export function buyHold(amount: string): Promise<void> {
    const address = session.address!;
    const before = live.player?.hold_balance;
    return act(
        'buy',
        () => api.demoBuy(address, amount),
        () => live.player?.hold_balance !== before,
        `Bought ${money(amount)} HOLD. It earns tickets from the next draw.`,
    );
}

export function travel(to: 'draw' | 'day'): Promise<void> {
    const before = live.state?.chain.time ?? 0;
    const round = live.state?.current.number;
    return act(
        'time',
        () => api.demoTime(to),
        () => (to === 'day' ? (live.state?.chain.time ?? 0) > before + 3600 : live.state?.latest_draw?.number === round),
        to === 'day' ? 'A day went by.' : 'The draw is in.',
    );
}

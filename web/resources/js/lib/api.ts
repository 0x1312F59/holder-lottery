// Typed access to the lottery API.

export interface Prize {
    base_units: string;
    amount: string;
}

export interface PlayerRef {
    address: string;
    name: string | null;
}

export type RoundStatus = 'upcoming' | 'open' | 'ended' | 'closed' | 'drawn' | 'empty' | 'voided';

export interface Winner extends PlayerRef {
    tier: number;
    ticket: number;
    prize: Prize;
    collected: boolean;
}

export interface Round {
    number: number;
    status: RoundStatus;
    starts_at: number;
    ends_at: number;
    snapshot_at: number;
    pool: Prize;
    carried_in: Prize;
    carried_out: (Prize & { to_round: number }) | null;
    tickets: number;
    entrants: number;
    prizes: (Prize & { tier: number; bps: number })[];
    winners: Winner[];
    drawn_at: number | null;
}

export interface Proof {
    total_tickets: number;
    target_block: number;
    closed_tx: string;
    secret?: `0x${string}`;
    commitment?: `0x${string}`;
    target_hash?: `0x${string}`;
    seed?: `0x${string}`;
    drawn_tx?: string;
    checks?: { secret_matches_commitment: boolean; seed_recomputed: boolean; winners_recomputed: boolean };
}

export interface RoundDetail extends Round {
    entries: (PlayerRef & { first_ticket: number; count: number; tx_hash: string })[];
    proof: Proof | null;
}

export interface LotteryState {
    chain: { id: number; block: number; time: number; rpc_url: string; indexed_block: number };
    contracts: { lottery: `0x${string}`; hold_token: `0x${string}`; prize_token: `0x${string}` };
    tokens: { hold: { symbol: string; decimals: number }; prize: { symbol: string; decimals: number } };
    rules: { start: number; round_length: number; hold_per_ticket: string; max_tickets: number; tier_bps: number[] };
    current: Round;
    latest_draw: Round | null;
    totals: { rounds_drawn: number; prizes_awarded: Prize; winners: number; tickets_claimed: number };
    high_score: (PlayerRef & { total_won: Prize }) | null;
    demo: boolean;
}

export interface Player extends PlayerRef {
    hold_balance: string;
    current: { round: number; eligible: number; claimed: { first_ticket: number; count: number } | null };
    next_round_tickets: number;
    unclaimed: (Prize & { round: number })[];
    unclaimed_total: Prize;
    history: { round: number; status: RoundStatus; first_ticket: number; count: number; wins: (Prize & { tier: number; ticket: number })[] }[];
}

export interface Leaderboard {
    hall_of_fame: (PlayerRef & {
        wins: number;
        jackpots: number;
        total_won: Prize;
        biggest_prize: Prize;
        last_win_round: number;
        rounds_played: number;
        tickets_played: number;
    })[];
    recent: (PlayerRef & { round: number; tier: number; ticket: number; prize: Prize; drawn_at: number })[];
}

export interface DemoPlayer {
    name: string;
    address: string;
    visitor: boolean;
}

export class ApiError extends Error {
    constructor(message: string, public status: number) {
        super(message);
    }
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
    const response = await fetch(`/api${path}`, {
        method,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new ApiError(json.message ?? `Request failed (${response.status})`, response.status);
    return (json as { data: T }).data;
}

export const api = {
    lottery: () => request<LotteryState>('GET', '/lottery'),
    rounds: () => request<Round[]>('GET', '/rounds'),
    round: (n: number) => request<RoundDetail>('GET', `/rounds/${n}`),
    leaderboard: () => request<Leaderboard>('GET', '/leaderboard'),
    player: (address: string) => request<Player>('GET', `/players/${address}`),

    demoPlayers: () => request<DemoPlayer[]>('GET', '/demo/players'),
    demoClaim: (address: string) => request<{ tx_hash: string }>('POST', `/demo/players/${address}/claim-tickets`),
    demoCollect: (address: string, rounds: number[]) => request<{ tx_hash: string }>('POST', `/demo/players/${address}/collect`, { rounds }),
    demoBuy: (address: string, amount: string) => request<{ tx_hash: string }>('POST', `/demo/players/${address}/buy`, { amount }),
    demoTime: (to: 'draw' | 'day') => request<{ time: number }>('POST', '/demo/time', { to }),
};

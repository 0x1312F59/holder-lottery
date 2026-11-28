// Recomputes a draw in the browser from public data, the same way the contract computed it.

import { encodeAbiParameters, keccak256 } from 'viem';

import type { RoundDetail } from './api';

export interface DrawCheck {
    secretMatches: boolean;
    seed: `0x${string}`;
    seedMatches: boolean;
    winners: { tier: number; ticket: number; holder: string | null; matches: boolean }[];
}

export function verifyDraw(round: RoundDetail): DrawCheck | null {
    const proof = round.proof;
    if (!proof?.secret || !proof.commitment || !proof.target_hash || !proof.seed) return null;

    const secretMatches = keccak256(proof.secret) === proof.commitment.toLowerCase();
    const seed = keccak256(
        encodeAbiParameters([{ type: 'bytes32' }, { type: 'bytes32' }, { type: 'uint256' }], [proof.secret, proof.target_hash, BigInt(round.number)]),
    );
    const winners = round.winners.map((winner) => {
        const hash = keccak256(encodeAbiParameters([{ type: 'bytes32' }, { type: 'uint256' }], [seed, BigInt(winner.tier)]));
        const ticket = Number(BigInt(hash) % BigInt(proof.total_tickets));
        const entry = round.entries.find((e) => ticket >= e.first_ticket && ticket < e.first_ticket + e.count);
        const holder = entry?.address ?? null;
        return { tier: winner.tier, ticket, holder, matches: ticket === winner.ticket && holder === winner.address };
    });

    return { secretMatches, seed, seedMatches: seed === proof.seed, winners };
}

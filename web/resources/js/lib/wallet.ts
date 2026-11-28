// Browser-wallet transactions, for visitors who bring their own wallet to the local chain.

import { createWalletClient, custom, defineChain, type EIP1193Provider } from 'viem';

import type { LotteryState } from './api';

const LOTTERY_ABI = [
    { type: 'function', name: 'claimTickets', inputs: [], outputs: [{ type: 'uint256' }], stateMutability: 'nonpayable' },
    { type: 'function', name: 'claimPrizes', inputs: [{ name: 'rounds', type: 'uint256[]' }], outputs: [{ type: 'uint256' }], stateMutability: 'nonpayable' },
] as const;

declare global {
    interface Window {
        ethereum?: EIP1193Provider;
    }
}

export const hasWallet = () => typeof window !== 'undefined' && window.ethereum !== undefined;

function client(state: LotteryState) {
    if (!window.ethereum) throw new Error('No browser wallet found. Install one, or play as a demo player.');
    const chain = defineChain({
        id: state.chain.id,
        name: 'Holder Lottery local chain',
        nativeCurrency: { name: 'Ether', symbol: 'ETH', decimals: 18 },
        rpcUrls: { default: { http: [state.chain.rpc_url] } },
    });
    return { wallet: createWalletClient({ chain, transport: custom(window.ethereum) }), chain };
}

export async function connectWallet(state: LotteryState): Promise<string> {
    const { wallet, chain } = client(state);
    const [address] = await wallet.requestAddresses();
    if (!address) throw new Error('The wallet shared no account.');
    try {
        await wallet.switchChain({ id: chain.id });
    } catch {
        await wallet.addChain({ chain });
    }
    return address;
}

export async function sendClaimTickets(state: LotteryState, account: string): Promise<void> {
    const { wallet } = client(state);
    await wallet.writeContract({ address: state.contracts.lottery, abi: LOTTERY_ABI, functionName: 'claimTickets', account: account as `0x${string}` });
}

export async function sendClaimPrizes(state: LotteryState, account: string, rounds: number[]): Promise<void> {
    const { wallet } = client(state);
    await wallet.writeContract({
        address: state.contracts.lottery,
        abi: LOTTERY_ABI,
        functionName: 'claimPrizes',
        args: [rounds.map(BigInt)],
        account: account as `0x${string}`,
    });
}

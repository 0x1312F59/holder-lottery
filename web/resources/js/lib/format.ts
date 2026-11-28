// Display helpers. Ticket numbers are 0-based on chain and shown with at least four digits.

export const TIERS = [
    { name: 'Jackpot', colour: 'gold' },
    { name: 'Second prize', colour: 'cyan' },
    { name: 'Third prize', colour: 'magenta' },
    { name: 'Fourth prize', colour: 'orange' },
    { name: 'Fifth prize', colour: 'green' },
] as const;

export const tier = (n: number) => TIERS[n] ?? TIERS[TIERS.length - 1]!;

export const ticketNo = (n: number) => String(n).padStart(4, '0');

export function ticketRange(first: number, count: number): string {
    return count === 1 ? ticketNo(first) : `${ticketNo(first)}–${ticketNo(first + count - 1)}`;
}

export function money(amount: string): string {
    const [whole = '0', fraction = '00'] = amount.split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return fraction === '00' ? grouped : `${grouped}.${fraction}`;
}

/** Token amounts with thousands separators: "2500" -> "2,500". */
export const amount = (value: string) => money(value);

export function shortAddress(address: string): string {
    return `${address.slice(0, 6)}…${address.slice(-4)}`;
}

export const displayName = (player: { name: string | null; address: string }) => player.name ?? shortAddress(player.address);

const dateFormat = new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const dayFormat = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric' });

export const when = (unix: number) => dateFormat.format(new Date(unix * 1000));
export const day = (unix: number) => dayFormat.format(new Date(unix * 1000));

/** Seconds left, as the parts of a countdown. */
export function countdown(seconds: number): { days: string; hours: string; minutes: string; seconds: string } {
    const s = Math.max(0, Math.floor(seconds));
    const pad = (n: number) => String(n).padStart(2, '0');
    return {
        days: String(Math.floor(s / 86400)),
        hours: pad(Math.floor((s % 86400) / 3600)),
        minutes: pad(Math.floor((s % 3600) / 60)),
        seconds: pad(s % 60),
    };
}

/** Rounds are numbered from 0 on chain and shown as draws from 1. */
export const drawNo = (round: number) => round + 1;

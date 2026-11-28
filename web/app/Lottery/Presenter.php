<?php

namespace App\Lottery;

/** JSON shapes for the API. Amounts go out both as base units and as decimal strings. */
final class Presenter
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly LotteryContract $lottery,
    ) {}

    public static function prize(string $baseUnits): array
    {
        return ['base_units' => $baseUnits, 'amount' => Amount::format($baseUnits, config('lottery.prize_token.decimals'))];
    }

    public static function hold(string $baseUnits): string
    {
        $decimals = config('lottery.hold_token.decimals');
        $formatted = Amount::format($baseUnits, $decimals);

        return str_ends_with($formatted, '.00') ? substr($formatted, 0, -3) : $formatted;
    }

    public static function player(string $address): array
    {
        return ['address' => $address, 'name' => Players::nameOf($address)];
    }

    public function round(int $number): array
    {
        $status = $this->ledger->status($number);
        $pool = $this->ledger->pool($number);
        $tiers = $this->lottery->params()['tier_bps'];
        $winners = $this->ledger->winners($number);

        return [
            'number' => $number,
            'status' => $status,
            'starts_at' => $this->lottery->roundStart($number),
            'ends_at' => $this->lottery->roundEnd($number),
            'snapshot_at' => $this->lottery->roundStart($number) - 1,
            'pool' => self::prize($pool),
            'carried_in' => self::prize($this->ledger->carriedIn($number)),
            'carried_out' => ($carry = $this->ledger->carriedOut($number))
                ? ['to_round' => $carry['to_round'], ...self::prize($carry['amount'])]
                : null,
            'tickets' => $this->ledger->tickets($number),
            'entrants' => $this->ledger->claims($number)->count(),
            'prizes' => array_map(
                fn (string $prize, int $tier) => ['tier' => $tier, 'bps' => $tiers[$tier], ...self::prize($prize)],
                DrawMath::prizes($pool, $tiers), array_keys($tiers),
            ),
            'winners' => $winners->map(fn ($winner) => [
                'tier' => (int) $winner->tier,
                ...self::player($winner->holder),
                'ticket' => (int) $winner->ticket,
                'prize' => self::prize(Amount::normalize($winner->prize)),
                'collected' => $this->ledger->collected($number, $winner->holder),
            ])->all(),
            'drawn_at' => ($draw = $this->ledger->draw($number)) ? (int) $draw->block_time : null,
        ];
    }

    /** The round with every claim and the data to verify its draw. */
    public function roundDetail(int $number): array
    {
        return [
            ...$this->round($number),
            'entries' => $this->ledger->claims($number)->map(fn ($claim) => [
                ...self::player($claim->holder),
                'first_ticket' => (int) $claim->first_ticket,
                'count' => (int) $claim->count,
                'tx_hash' => $claim->tx_hash,
            ])->all(),
            'proof' => $this->proof($number),
        ];
    }

    /**
     * Everything needed to check a draw by hand, with the server's own checks. The web app
     * repeats the checks in the browser.
     */
    public function proof(int $number): ?array
    {
        $close = $this->ledger->close($number);
        $draw = $this->ledger->draw($number);
        if ($close === null || (int) $close->total_tickets === 0) {
            return null;
        }
        $proof = [
            'total_tickets' => (int) $close->total_tickets,
            'target_block' => (int) $close->target_block,
            'closed_tx' => $close->tx_hash,
        ];
        if ($draw === null) {
            return $proof;
        }
        $commitment = $this->ledger->commitmentBefore($number);
        $seed = DrawMath::seed($draw->secret, $draw->target_hash, $number);
        $winnersMatch = $this->ledger->winners($number)->every(
            fn ($winner) => DrawMath::winningTicket($seed, (int) $winner->tier, (int) $close->total_tickets) === (int) $winner->ticket
                && $this->holderOf($number, (int) $winner->ticket) === $winner->holder,
        );

        return [
            ...$proof,
            'secret' => $draw->secret,
            'commitment' => $commitment,
            'target_hash' => $draw->target_hash,
            'seed' => $draw->seed,
            'drawn_tx' => $draw->tx_hash,
            'checks' => [
                'secret_matches_commitment' => HashChain::links($draw->secret, $commitment),
                'seed_recomputed' => $seed === $draw->seed,
                'winners_recomputed' => $winnersMatch,
            ],
        ];
    }

    private function holderOf(int $round, int $ticket): ?string
    {
        $claim = $this->ledger->claims($round)->first(
            fn ($claim) => $ticket >= (int) $claim->first_ticket && $ticket < (int) $claim->first_ticket + (int) $claim->count,
        );

        return $claim?->holder;
    }
}

<?php

namespace App\Lottery;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the indexer recorded, assembled into rounds, players and draw proofs. Round
 * status is derived from which events exist, never stored, so it cannot drift from the chain.
 */
final class Ledger
{
    /** @var array<string, Collection<int, object>> */
    private array $tables = [];

    public function __construct(
        private readonly LotteryContract $lottery,
        private readonly int $now,
    ) {
        foreach (EventDecoder::TABLES as $table) {
            $this->tables[$table] = DB::table($table)->orderBy('block_number')->orderBy('log_index')->get();
        }
    }

    public function now(): int
    {
        return $this->now;
    }

    public function currentRound(): int
    {
        return max(0, $this->lottery->roundAt($this->now));
    }

    /**
     * open: taking tickets; upcoming: not started; ended: waiting to be closed; closed: waiting
     * for the draw; drawn; empty: nobody played, pool carried over; voided: not drawn in time.
     */
    public function status(int $round): string
    {
        return match (true) {
            $this->first('round_draws', $round) !== null => 'drawn',
            $this->first('round_voids', $round) !== null => 'voided',
            ($close = $this->first('round_closes', $round)) !== null => (int) $close->total_tickets === 0 ? 'empty' : 'closed',
            $this->now >= $this->lottery->roundEnd($round) => 'ended',
            $this->now < $this->lottery->roundStart($round) => 'upcoming',
            default => 'open',
        };
    }

    /** Prize tokens in the round's pool: its funding plus whatever carried over into it. */
    public function pool(int $round): string
    {
        return Amount::add($this->funded($round), $this->carriedIn($round));
    }

    public function funded(int $round): string
    {
        return Amount::sum($this->where('round_fundings', $round)->pluck('amount'));
    }

    public function carriedIn(int $round): string
    {
        return Amount::sum($this->tables['carry_overs']->where('to_round', $round)->pluck('amount'));
    }

    /** @return array{to_round: int, amount: string}|null */
    public function carriedOut(int $round): ?array
    {
        $carry = $this->tables['carry_overs']->firstWhere('from_round', $round);

        return $carry ? ['to_round' => (int) $carry->to_round, 'amount' => Amount::normalize($carry->amount)] : null;
    }

    /** @return Collection<int, object> claims in ticket order */
    public function claims(int $round): Collection
    {
        return $this->where('ticket_claims', $round)->sortBy('first_ticket')->values();
    }

    public function tickets(int $round): int
    {
        return (int) $this->where('ticket_claims', $round)->sum('count');
    }

    /** @return Collection<int, object> */
    public function winners(int $round): Collection
    {
        return $this->where('winners', $round)->sortBy('tier')->values();
    }

    public function collected(int $round, string $holder): bool
    {
        return $this->tables['prize_claims']->contains(fn ($claim) => (int) $claim->round === $round && $claim->holder === $holder);
    }

    public function draw(int $round): ?object
    {
        return $this->first('round_draws', $round);
    }

    public function close(int $round): ?object
    {
        return $this->first('round_closes', $round);
    }

    /**
     * The commitment the draw of `$round` had to match: the secret revealed by the draw before
     * it, a rotation in between, or the commitment the lottery was deployed with.
     */
    public function commitmentBefore(int $round): string
    {
        $draw = $this->draw($round);
        $position = fn (object $row) => [(int) $row->block_number, (int) $row->log_index];
        $before = fn (object $row) => $position($row) < $position($draw);
        $previousDraw = $this->tables['round_draws']->filter($before)->last();
        $rotation = $this->tables['commitment_rotations']->filter($before)->last();

        if ($rotation && (! $previousDraw || $position($rotation) > $position($previousDraw))) {
            return $rotation->commitment;
        }

        return $previousDraw ? $previousDraw->secret : config('lottery.initial_commitment');
    }

    /** Rounds from the first to the current one, newest first. @return list<int> */
    public function rounds(): array
    {
        return $this->now < $this->lottery->roundStart(0) ? [0] : range($this->currentRound(), 0);
    }

    /** @return Collection<int, object> every winner row, newest first */
    public function allWinners(): Collection
    {
        return $this->tables['winners']->reverse()->values();
    }

    /** @return Collection<int, object> */
    public function allClaims(): Collection
    {
        return $this->tables['ticket_claims'];
    }

    /** @return Collection<int, object> */
    public function allPrizeClaims(): Collection
    {
        return $this->tables['prize_claims'];
    }

    private function where(string $table, int $round): Collection
    {
        return $this->tables[$table]->where('round', $round);
    }

    private function first(string $table, int $round): ?object
    {
        return $this->tables[$table]->firstWhere('round', $round);
    }
}

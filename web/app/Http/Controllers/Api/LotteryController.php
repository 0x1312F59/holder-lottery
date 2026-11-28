<?php

namespace App\Http\Controllers\Api;

use App\Chain\ChainClient;
use App\Chain\Hex;
use App\Http\Controllers\Controller;
use App\Lottery\Amount;
use App\Lottery\Ledger;
use App\Lottery\LotteryContract;
use App\Lottery\LotteryIndexer;
use App\Lottery\Presenter;
use Illuminate\Http\JsonResponse;

/** The public, read-only API behind the web app. */
class LotteryController extends Controller
{
    public function __construct(
        private readonly ChainClient $chain,
        private readonly LotteryContract $lottery,
    ) {}

    /** The lottery's rules, the round in progress, the latest draw and running totals. */
    public function state(LotteryIndexer $indexer): JsonResponse
    {
        [$ledger, $presenter, $block] = $this->open();
        $params = $this->lottery->params();
        $latest = $ledger->allWinners()->first();
        $winners = $ledger->allWinners();
        $highScore = $winners->groupBy('holder')
            ->map(fn ($wins, string $holder) => [...Presenter::player($holder), 'total_won' => Amount::sum($wins->pluck('prize'))])
            ->sort(fn ($a, $b) => Amount::compare($b['total_won'], $a['total_won']))
            ->first();

        return response()->json(['data' => [
            'chain' => [
                'id' => config('lottery.chain_id'),
                'block' => $block['number'],
                'time' => $block['timestamp'],
                'rpc_url' => config('lottery.public_rpc_url'),
                'indexed_block' => $indexer->lastScannedBlock(),
            ],
            'contracts' => [
                'lottery' => config('lottery.address'),
                'hold_token' => config('lottery.hold_token.address'),
                'prize_token' => config('lottery.prize_token.address'),
            ],
            'tokens' => [
                'hold' => ['symbol' => config('lottery.hold_token.symbol'), 'decimals' => config('lottery.hold_token.decimals')],
                'prize' => ['symbol' => config('lottery.prize_token.symbol'), 'decimals' => config('lottery.prize_token.decimals')],
            ],
            'rules' => [
                'start' => $params['start'],
                'round_length' => $params['round_length'],
                'hold_per_ticket' => Presenter::hold($params['ticket_unit']),
                'max_tickets' => $params['max_tickets'],
                'tier_bps' => $params['tier_bps'],
            ],
            'current' => $presenter->round($ledger->currentRound()),
            'latest_draw' => $latest ? $presenter->round((int) $latest->round) : null,
            'totals' => [
                'rounds_drawn' => $winners->pluck('round')->unique()->count(),
                'prizes_awarded' => Presenter::prize(Amount::sum($winners->pluck('prize'))),
                'winners' => $winners->pluck('holder')->unique()->count(),
                'tickets_claimed' => (int) $ledger->allClaims()->sum('count'),
            ],
            // The player who has won the most so far.
            'high_score' => $highScore ? [...$highScore, 'total_won' => Presenter::prize($highScore['total_won'])] : null,
            'demo' => (bool) config('lottery.demo'),
        ]]);
    }

    public function rounds(): JsonResponse
    {
        [$ledger, $presenter] = $this->open();

        return response()->json(['data' => array_map(fn (int $round) => $presenter->round($round), $ledger->rounds())]);
    }

    public function round(int $number): JsonResponse
    {
        [$ledger, $presenter] = $this->open();
        abort_if($number > $ledger->currentRound() + 1, 404, 'No such round yet.');

        return response()->json(['data' => $presenter->roundDetail($number)]);
    }

    /** Winners ranked by total prize money, and the most recent wins. */
    public function leaderboard(): JsonResponse
    {
        [$ledger] = $this->open();
        $claims = $ledger->allClaims()->groupBy('holder');
        $winners = $ledger->allWinners();

        $hall = $winners->groupBy('holder')->map(function ($wins, string $holder) use ($claims) {
            $prizes = $wins->map(fn ($win) => Amount::normalize($win->prize));
            $biggest = $prizes->reduce(fn (string $max, string $prize) => Amount::compare($prize, $max) > 0 ? $prize : $max, '0');

            return [
                ...Presenter::player($holder),
                'wins' => $wins->count(),
                'jackpots' => $wins->where('tier', 0)->count(),
                'total_won' => Presenter::prize(Amount::sum($prizes)),
                'biggest_prize' => Presenter::prize($biggest),
                'last_win_round' => (int) $wins->max('round'),
                'rounds_played' => $claims->get($holder)?->count() ?? 0,
                'tickets_played' => (int) ($claims->get($holder)?->sum('count') ?? 0),
            ];
        })->sort(fn ($a, $b) => Amount::compare($b['total_won']['base_units'], $a['total_won']['base_units'])
            ?: $b['wins'] <=> $a['wins'])->values();

        return response()->json(['data' => [
            'hall_of_fame' => $hall->take(20)->all(),
            'recent' => $winners->take(15)->map(fn ($win) => [
                'round' => (int) $win->round,
                'tier' => (int) $win->tier,
                ...Presenter::player($win->holder),
                'ticket' => (int) $win->ticket,
                'prize' => Presenter::prize(Amount::normalize($win->prize)),
                'drawn_at' => (int) $win->block_time,
            ])->all(),
        ]]);
    }

    /** One holder: balance, tickets this round and next, prizes waiting, and past rounds. */
    public function player(string $address): JsonResponse
    {
        abort_unless(Hex::isAddress($address), 404, 'Not an address.');
        $address = strtolower($address);
        [$ledger] = $this->open();
        $params = $this->lottery->params();
        $round = $ledger->currentRound();
        $started = $ledger->now() >= $params['start'];
        $balance = $this->lottery->holdBalance($address);
        $claim = $ledger->claims($round)->firstWhere('holder', $address);
        $nextTickets = min((int) bcdiv($balance, $params['ticket_unit'], 0), $params['max_tickets']);

        $won = $ledger->allWinners()->where('holder', $address)->groupBy('round');
        $unclaimed = $won->reject(fn ($wins, $r) => $ledger->collected((int) $r, $address))
            ->map(fn ($wins, $r) => ['round' => (int) $r, ...Presenter::prize(Amount::sum($wins->pluck('prize')))])
            ->sortBy('round')->values();

        $history = $ledger->allClaims()->where('holder', $address)->sortByDesc('round')->map(fn ($entry) => [
            'round' => (int) $entry->round,
            'status' => $ledger->status((int) $entry->round),
            'first_ticket' => (int) $entry->first_ticket,
            'count' => (int) $entry->count,
            'wins' => ($won->get($entry->round) ?? collect())->map(fn ($win) => [
                'tier' => (int) $win->tier, 'ticket' => (int) $win->ticket, ...Presenter::prize(Amount::normalize($win->prize)),
            ])->values()->all(),
        ])->values();

        return response()->json(['data' => [
            ...Presenter::player($address),
            'hold_balance' => Presenter::hold($balance),
            'current' => [
                'round' => $round,
                'eligible' => $started ? $this->lottery->eligibleTickets($round, $address) : 0,
                'claimed' => $claim ? ['first_ticket' => (int) $claim->first_ticket, 'count' => (int) $claim->count] : null,
            ],
            // If the balance stays as it is until the next round opens.
            'next_round_tickets' => $nextTickets,
            'unclaimed' => $unclaimed->all(),
            'unclaimed_total' => Presenter::prize(Amount::sum($unclaimed->pluck('base_units'))),
            'history' => $history->all(),
        ]]);
    }

    /** @return array{0: Ledger, 1: Presenter, 2: array{number: int, hash: string, timestamp: int}} */
    private function open(): array
    {
        $block = $this->chain->block($this->chain->blockNumber());
        $ledger = new Ledger($this->lottery, $block['timestamp']);

        return [$ledger, new Presenter($ledger, $this->lottery), $block];
    }
}

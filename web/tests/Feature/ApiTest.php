<?php

use App\Chain\Hex;
use App\Lottery\HashChain;
use Illuminate\Support\Facades\DB;

/** Two played rounds on a three-link hash chain; returns the chain and lottery fakes. */
function twoRounds(): array
{
    [$chain, $lottery] = fakeChain();
    $links = new HashChain('0x'.str_repeat('5', 64), 3);
    config(['lottery.initial_commitment' => $links->tip()]);
    $first = playRound($chain, $lottery, 0, [holder(1) => 50, holder(2) => 30, holder(3) => 20], '1000000000', $links->secretFor($links->tip()));
    playRound($chain, $lottery, 1, [holder(2) => 30, holder(1) => 50], '1000000000', $links->secretFor($first));
    index();

    return [$chain, $lottery];
}

it('reports the rules, the current round and the totals', function () {
    [$chain, $lottery] = twoRounds();
    $chain->emit('RoundFunded(uint256,address,uint256)', [2, holder(99)], ['700000000']);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [2, holder(3)], [0, 20]);
    index();

    $data = $this->getJson('/api/lottery')->assertOk()->json('data');

    expect($data['rules'])->toMatchArray(['hold_per_ticket' => '100', 'max_tickets' => 250, 'tier_bps' => [5000, 3000, 2000]])
        ->and($data['current'])->toMatchArray(['number' => 2, 'status' => 'open', 'tickets' => 20, 'entrants' => 1])
        ->and($data['current']['pool']['amount'])->toBe('700.00')
        ->and(array_column($data['current']['prizes'], 'amount'))->toBe(['350.00', '210.00', '140.00'])
        ->and($data['latest_draw']['number'])->toBe(1)
        ->and($data['totals']['rounds_drawn'])->toBe(2)
        ->and($data['totals']['prizes_awarded']['amount'])->toBe('2000.00')
        ->and($data['totals']['tickets_claimed'])->toBe(200)
        ->and($data['high_score']['total_won']['base_units'])->toBe(
            (string) DB::table('winners')->selectRaw('holder, sum(prize) as won')->groupBy('holder')->orderByDesc('won')->first()->won,
        );
});

it('derives each round status from its events', function () {
    [$chain, $lottery] = fakeChain();
    $round = fn () => collect($this->getJson('/api/rounds')->json('data'))->keyBy('number');

    expect($round()[0]['status'])->toBe('upcoming');
    $chain->warpTo($lottery->start + 5);
    index();
    expect($round()[0]['status'])->toBe('open');

    $chain->warpTo($lottery->start + $lottery->roundLength);
    index();
    expect($round()[0]['status'])->toBe('ended');

    $chain->emit('RoundFunded(uint256,address,uint256)', [0, holder(9)], ['500']);
    $chain->emit('RoundClosed(uint256,uint256,uint256)', [0], [0, 0]);
    $chain->emit('PoolCarriedOver(uint256,uint256,uint256)', [0, 1], ['500'], sameBlock: true);
    index();
    $rounds = $round();
    expect($rounds[0]['status'])->toBe('empty')
        ->and($rounds[0]['carried_out'])->toMatchArray(['to_round' => 1, 'base_units' => '500'])
        ->and($rounds[1]['pool']['base_units'])->toBe('500')
        ->and($rounds[1]['carried_in']['base_units'])->toBe('500');
});

it('marks a round closed until it is drawn, and voided if it never is', function () {
    [$chain, $lottery] = fakeChain();
    $chain->warpTo($lottery->start + 5);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(1)], [0, 5]);
    $chain->warpTo($lottery->start + $lottery->roundLength);
    $chain->emit('RoundClosed(uint256,uint256,uint256)', [0], [5, 99]);
    index();
    expect($this->getJson('/api/rounds/0')->json('data.status'))->toBe('closed')
        ->and($this->getJson('/api/rounds/0')->json('data.proof'))->toMatchArray(['total_tickets' => 5, 'target_block' => 99]);

    $chain->emit('RoundVoided(uint256)', [0]);
    index();
    expect($this->getJson('/api/rounds/0')->json('data.status'))->toBe('voided');
});

it('proves a draw: the secret extends the hash chain and the winners follow from the seed', function () {
    twoRounds();

    foreach ([0, 1] as $number) {
        $round = $this->getJson("/api/rounds/{$number}")->assertOk()->json('data');
        expect($round['status'])->toBe('drawn')
            ->and($round['proof']['checks'])->toBe([
                'secret_matches_commitment' => true, 'seed_recomputed' => true, 'winners_recomputed' => true,
            ])
            ->and(count($round['winners']))->toBe(3)
            ->and(array_sum(array_map(fn ($w) => (int) $w['prize']['base_units'], $round['winners'])))->toBe(1_000_000_000);
    }
    expect($this->getJson('/api/rounds/1')->json('data.proof.commitment'))
        ->toBe($this->getJson('/api/rounds/0')->json('data.proof.secret'));
});

it('flags a draw whose recorded winners do not follow from its seed', function () {
    twoRounds();
    $winner = DB::table('winners')->where('round', 1)->where('tier', 0)->first();
    DB::table('winners')->where('id', $winner->id)->update(['ticket' => ($winner->ticket + 1) % 80]);

    expect($this->getJson('/api/rounds/1')->json('data.proof.checks.winners_recomputed'))->toBeFalse()
        ->and($this->getJson('/api/rounds/0')->json('data.proof.checks.winners_recomputed'))->toBeTrue();
});

it('flags a secret that does not extend the hash chain', function () {
    [$chain, $lottery] = fakeChain();
    playRound($chain, $lottery, 0, [holder(1) => 5], '100', '0x'.str_repeat('7', 64));
    index();

    expect($this->getJson('/api/rounds/0')->json('data.proof.checks.secret_matches_commitment'))->toBeFalse();
});

it('ranks winners by prize money and lists recent wins', function () {
    twoRounds();
    $board = $this->getJson('/api/leaderboard')->assertOk()->json('data');

    $totals = array_map(fn ($row) => (int) $row['total_won']['base_units'], $board['hall_of_fame']);
    expect($totals)->toBe(collect($totals)->sortDesc()->values()->all())
        ->and(array_sum($totals))->toBe(2_000_000_000)
        ->and(array_sum(array_column($board['hall_of_fame'], 'wins')))->toBe(6)
        ->and(count($board['recent']))->toBe(6)
        ->and($board['recent'][0]['round'])->toBe(1);
});

it('shows a player their tickets, waiting prizes and history', function () {
    [$chain, $lottery] = twoRounds();
    $lucky = DB::table('winners')->where('round', 0)->where('tier', 0)->value('holder');
    $chain->emit('PrizeClaimed(uint256,address,uint256)', [1, $lucky], ['1']);
    $lottery->balances[$lucky] = '1234'.str_repeat('0', 18);
    $lottery->eligible["2:{$lucky}"] = 12;
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [2, $lucky], [0, 12]);
    index();

    $player = $this->getJson("/api/players/{$lucky}")->assertOk()->json('data');

    $wonRound0 = DB::table('winners')->where('round', 0)->where('holder', $lucky)->sum('prize');
    expect($player['hold_balance'])->toBe('1234')
        ->and($player['current'])->toMatchArray(['round' => 2, 'eligible' => 12, 'claimed' => ['first_ticket' => 0, 'count' => 12]])
        ->and($player['next_round_tickets'])->toBe(12)
        ->and(collect($player['unclaimed'])->firstWhere('round', 0)['base_units'])->toBe((string) $wonRound0)
        ->and(collect($player['unclaimed'])->firstWhere('round', 1))->toBeNull() // collected
        ->and($player['history'][0]['round'])->toBe(2);
});

it('caps next round tickets at the per-holder maximum', function () {
    [, $lottery] = fakeChain();
    $lottery->balances[holder(1)] = '1000000'.str_repeat('0', 18);

    expect($this->getJson('/api/players/'.holder(1))->json('data.next_round_tickets'))->toBe(250);
});

it('rejects malformed addresses and rounds far in the future', function () {
    fakeChain();
    $this->getJson('/api/players/0x123')->assertNotFound();
    $this->getJson('/api/rounds/99')->assertNotFound();
});

it('hides the demo helpers unless demo mode is on', function () {
    fakeChain();
    $this->getJson('/api/demo/players')->assertNotFound();
    $this->postJson('/api/demo/time', ['to' => 'draw'])->assertNotFound();
});

it('acts only as known demo players', function () {
    [$chain] = fakeChain();
    config(['lottery.demo' => true]);
    $players = $this->getJson('/api/demo/players')->assertOk()->json('data');
    expect(collect($players)->where('visitor', true))->toHaveCount(1);

    $this->postJson('/api/demo/players/'.holder(1).'/claim-tickets')->assertNotFound();
    $this->postJson("/api/demo/players/{$players[0]['address']}/claim-tickets")->assertStatus(202);
    expect($chain->sent[0])->toBe(['to' => config('lottery.address'), 'data' => Hex::selector('claimTickets()')]);
});

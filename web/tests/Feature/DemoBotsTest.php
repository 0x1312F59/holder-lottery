<?php

use App\Lottery\DemoBots;
use App\Lottery\LotteryContract;
use App\Lottery\Players;

it('has each demo player claim once per round, at its own moment, if it plays that round', function () {
    [$chain, $lottery] = fakeChain();
    config(['lottery.demo' => true]);
    $bots = Players::bots();
    foreach ($bots as $bot) {
        $lottery->eligible["0:{$bot['address']}"] = 10;
    }
    $chain->warpTo($lottery->start + $lottery->roundLength - 60); // after every player's moment
    $playing = array_filter($bots, fn ($bot) => DemoBots::plays($bot, 0));

    $sent = app(DemoBots::class)->tick($chain->now());

    expect($sent)->toHaveCount(count($playing))
        ->and(collect($chain->sent)->pluck('data')->unique()->all())->toBe([LotteryContract::claimTicketsCall()]);
});

it('does not claim before a player\'s moment, or twice', function () {
    [$chain, $lottery] = fakeChain();
    config(['lottery.demo' => true]);
    $bot = Players::bots()[0];
    $lottery->eligible["0:{$bot['address']}"] = 10;
    $delay = DemoBots::claimDelay($bot, 0, $lottery->roundLength);
    $chain->warpTo($lottery->start + $delay - 1);
    $bots = new DemoBots($chain, LotteryContract::fromConfig($chain));

    expect($bots->tick($chain->now(), players: [$bot]))->toBe([]);
    $chain->warpTo($lottery->start + $delay);
    expect($bots->tick($chain->now(), players: [$bot]))->toHaveCount(DemoBots::plays($bot, 0) ? 1 : 0);
    $chain->mine();
    $lottery->claimed["0:{$bot['address']}"] = 10;
    expect($bots->tick($chain->now(), players: [$bot]))->toBe([]);
});

it('collects prizes owed from recent rounds', function () {
    [$chain, $lottery] = fakeChain();
    config(['lottery.demo' => true]);
    $bot = Players::bots()[0];
    $lottery->nextRound = 3;
    $lottery->owed["1:{$bot['address']}"] = '500';
    $chain->warpTo($lottery->start + 3 * $lottery->roundLength + 1);
    $lottery->claimed["3:{$bot['address']}"] = 5;

    expect((new DemoBots($chain, LotteryContract::fromConfig($chain)))->tick($chain->now(), players: [$bot]))->toHaveCount(1)
        ->and($chain->sent[0]['data'])->toBe(LotteryContract::claimPrizesCall([1]));
});

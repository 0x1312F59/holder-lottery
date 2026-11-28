<?php

namespace App\Providers;

use App\Chain\ChainClient;
use App\Chain\JsonRpcChainClient;
use App\Chain\Signer;
use App\Lottery\HashChain;
use App\Lottery\Keeper;
use App\Lottery\LotteryContract;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ChainClient::class, fn () => new JsonRpcChainClient(config('lottery.rpc_url')));
        $this->app->bind(JsonRpcChainClient::class, fn ($app) => $app->make(ChainClient::class));
        $this->app->bind(LotteryContract::class, fn ($app) => LotteryContract::fromConfig($app->make(ChainClient::class)));
        $this->app->singleton(Keeper::class, fn ($app) => new Keeper(
            $app->make(ChainClient::class),
            $app->make(LotteryContract::class),
            new Signer($app->make(ChainClient::class), (string) config('lottery.keeper_private_key')),
            config('lottery.draw_seed') ? new HashChain(config('lottery.draw_seed'), config('lottery.chain_length')) : null,
        ));
    }

    public function boot(): void
    {
        //
    }
}

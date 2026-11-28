<?php

namespace App\Http\Controllers\Demo;

use App\Chain\Anvil;
use App\Chain\ChainClient;
use App\Chain\Hex;
use App\Chain\JsonRpcChainClient;
use App\Chain\Signer;
use App\Http\Controllers\Controller;
use App\Lottery\Amount;
use App\Lottery\DemoBots;
use App\Lottery\LotteryContract;
use App\Lottery\Players;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * Helpers that make the local demo playable without a browser wallet: act as one of the demo
 * players, top up tokens, and move the chain's clock. All routes are disabled unless
 * DEMO_MODE=true, which is only ever set for the local chain.
 */
class DemoController extends Controller
{
    public function __construct(
        private readonly ChainClient $chain,
        private readonly LotteryContract $lottery,
    ) {}

    public function players(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (array $player) => [
            'name' => $player['name'],
            'address' => $player['address'],
            'visitor' => $player['visitor'],
        ], Players::demo())]);
    }

    public function claimTickets(string $address): JsonResponse
    {
        return $this->sendAs($address, LotteryContract::claimTicketsCall());
    }

    public function collectPrizes(Request $request, string $address): JsonResponse
    {
        $rounds = $request->validate(['rounds' => ['required', 'array', 'min:1', 'max:52'], 'rounds.*' => ['integer', 'min:0']])['rounds'];

        return $this->sendAs($address, LotteryContract::claimPrizesCall(array_map('intval', $rounds)));
    }

    /** Mints HOLD to a demo player, standing in for buying it on an exchange. */
    public function buy(Request $request, string $address): JsonResponse
    {
        $player = $this->player($address);
        $amount = $request->validate(['amount' => ['required', 'string', 'regex:/^\d{1,7}$/']])['amount'];
        try {
            $units = Amount::toBaseUnits($amount, config('lottery.hold_token.decimals'));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
        $hash = (new Signer($this->chain, config('lottery.demo_minter_private_key')))->send(
            config('lottery.hold_token.address'),
            Hex::encodeCall('mint(address,uint256)', [$player['address'], $units]),
            150_000,
        );

        return response()->json(['data' => ['tx_hash' => $hash]], 202);
    }

    /**
     * Moves the chain's clock: to the end of the current round (the draw) or one day ahead.
     * Before a round ends, the other players who would have claimed by then do so.
     */
    public function timeTravel(Request $request, DemoBots $bots): JsonResponse
    {
        $to = $request->validate(['to' => ['required', 'in:draw,day']])['to'];
        abort_unless($this->chain instanceof JsonRpcChainClient, 501);
        $anvil = new Anvil($this->chain);
        $now = $anvil->now();
        if ($now < $this->lottery->roundStart(0)) {
            return response()->json(['data' => ['time' => $anvil->warpTo($this->lottery->roundStart(0))]]);
        }
        $round = $this->lottery->roundAt($now);
        $end = $this->lottery->roundEnd($round);
        $target = $to === 'draw' ? $end : $now + 86_400;

        if ($target >= $end) {
            $anvil->warpTo($end - 60);
            try {
                $anvil->settle($bots->tick($end - 60));
            } catch (RuntimeException) {
                // The keeper may have sent the same claim a moment earlier; one of them reverts.
            }
        }

        return response()->json(['data' => ['time' => $anvil->warpTo($target)]]);
    }

    private function sendAs(string $address, string $data): JsonResponse
    {
        $player = $this->player($address);

        return response()->json(['data' => [
            'tx_hash' => (new Signer($this->chain, $player['key']))->send($this->lottery->address(), $data, 400_000),
        ]], 202);
    }

    private function player(string $address): array
    {
        $player = Hex::isAddress($address) ? Players::find(strtolower($address)) : null;
        abort_if($player === null, 404, 'Not a demo player.');

        return $player;
    }
}

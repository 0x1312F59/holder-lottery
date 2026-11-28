<?php

namespace App\Lottery;

use App\Chain\ChainClient;
use App\Chain\Hex;
use App\Chain\RpcException;
use Illuminate\Support\Facades\Cache;

/** Read access to HolderLottery and its token over eth_call, and calldata for its functions. */
final class LotteryContract
{
    public const OPEN = 0;

    public const CLOSED = 1;

    public const DRAWN = 2;

    public const EMPTY = 3;

    public const VOIDED = 4;

    public const BLOCKHASH_WINDOW = 256;

    public function __construct(
        private readonly ChainClient $chain,
        private readonly string $address,
        private readonly string $holdToken,
    ) {}

    public static function fromConfig(ChainClient $chain): self
    {
        return new self($chain, config('lottery.address'), config('lottery.hold_token.address'));
    }

    /**
     * The lottery's fixed settings, read once per deployment.
     *
     * @return array{start: int, round_length: int, ticket_unit: string, max_tickets: int, tier_bps: list<int>}
     */
    public function params(): array
    {
        return Cache::rememberForever("lottery.params.{$this->address}.".config('lottery.initial_commitment'), fn () => [
            'start' => Hex::toInt($this->read('start()')),
            'round_length' => Hex::toInt($this->read('roundLength()')),
            'ticket_unit' => Hex::toDecimal($this->read('ticketUnit()')),
            'max_tickets' => Hex::toInt($this->read('maxTicketsPerHolder()')),
            'tier_bps' => array_map('intval', Hex::decodeUintArray(Hex::words($this->read('tierBps()')))),
        ]);
    }

    /** The round taking tickets at `$timestamp`, or -1 before the first one. */
    public function roundAt(int $timestamp): int
    {
        $params = $this->params();

        return $timestamp < $params['start'] ? -1 : intdiv($timestamp - $params['start'], $params['round_length']);
    }

    public function roundStart(int $round): int
    {
        $params = $this->params();

        return $params['start'] + $round * $params['round_length'];
    }

    public function roundEnd(int $round): int
    {
        return $this->roundStart($round + 1);
    }

    public function nextRound(): int
    {
        return Hex::toInt($this->read('nextRound()'));
    }

    public function seedCommitment(): string
    {
        return Hex::bytes32($this->read('seedCommitment()'));
    }

    /** @return array{status: int, target_block: int, total_tickets: int, pool: string, seed: string} */
    public function round(int $round): array
    {
        $w = Hex::words($this->read('getRound(uint256)', [$round]));

        return [
            'status' => Hex::toInt($w[0]),
            'target_block' => Hex::toInt($w[1]),
            'total_tickets' => Hex::toInt($w[2]),
            'pool' => Hex::toDecimal($w[3]),
            'seed' => Hex::bytes32($w[4]),
        ];
    }

    /** Tickets `$holder` may claim in `$round`; 0 if the round has not started. */
    public function eligibleTickets(int $round, string $holder): int
    {
        try {
            return Hex::toInt($this->read('eligibleTickets(uint256,address)', [$round, $holder]));
        } catch (RpcException) {
            return 0; // the snapshot is still in the future
        }
    }

    public function ticketsOf(int $round, string $holder): int
    {
        return Hex::toInt($this->read('ticketsOf(uint256,address)', [$round, $holder]));
    }

    public function holdBalance(string $holder): string
    {
        return Hex::toDecimal($this->chain->call($this->holdToken, Hex::encodeCall('balanceOf(address)', [$holder])));
    }

    // ───────────────────────────── calldata ─────────────────────────────

    public function address(): string
    {
        return $this->address;
    }

    public static function closeCall(): string
    {
        return Hex::encodeCall('close()', []);
    }

    public static function drawCall(string $secret): string
    {
        return Hex::encodeCall('draw(bytes32)', [$secret]);
    }

    public static function voidCall(): string
    {
        return Hex::encodeCall('voidRound()', []);
    }

    public static function claimTicketsCall(): string
    {
        return Hex::encodeCall('claimTickets()', []);
    }

    /** @param list<int> $rounds */
    public static function claimPrizesCall(array $rounds): string
    {
        return Hex::encodeCall('claimPrizes(uint256[])', [$rounds]);
    }

    private function read(string $signature, array $args = []): string
    {
        return $this->chain->call($this->address, Hex::encodeCall($signature, $args));
    }
}

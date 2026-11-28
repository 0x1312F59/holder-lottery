<?php

namespace Tests\Support;

use App\Chain\Hex;

/**
 * Answers the eth_calls the app makes to HolderLottery and HoldToken from plain PHP state, so
 * tests can set the lottery's view of the world directly.
 */
final class FakeLottery
{
    public const HOLD = '0x00000000000000000000000000000000000000bb';

    public int $start;

    public int $roundLength = 604_800;

    public string $ticketUnit = '100000000000000000000';

    public int $maxTickets = 250;

    /** @var list<int> */
    public array $tiers = [5000, 3000, 2000];

    public int $nextRound = 0;

    /** @var array<int, array{status: int, target_block: int, total_tickets: int, pool: string}> */
    public array $rounds = [];

    public string $commitment = '0x'.'00';

    /** @var array<string, string> address => HOLD base units */
    public array $balances = [];

    /** @var array<string, int> "round:address" => tickets */
    public array $eligible = [];

    /** @var array<string, int> "round:address" => tickets */
    public array $claimed = [];

    /** @var array<string, string> "round:address" => prize base units */
    public array $owed = [];

    public function __construct(private readonly FakeChain $chain)
    {
        $this->start = $chain->now() + 3600;
        $chain->calls = fn (string $to, string $data) => $this->answer($to, $data);
    }

    private function answer(string $to, string $data): string
    {
        $selector = substr($data, 0, 10);
        $args = Hex::words(substr($data, 10));
        $int = fn (int $i) => Hex::toInt($args[$i]);
        $address = fn (int $i) => Hex::addressFromWord($args[$i]);
        $word = fn (int|string $value) => Hex::word((string) $value, 'uint256');
        $is = fn (string $signature) => $selector === Hex::selector($signature);

        if ($to === self::HOLD) {
            return '0x'.$word($this->balances[$address(0)] ?? '0');
        }

        return '0x'.match (true) {
            $is('start()') => $word($this->start),
            $is('roundLength()') => $word($this->roundLength),
            $is('ticketUnit()') => $word($this->ticketUnit),
            $is('maxTicketsPerHolder()') => $word($this->maxTickets),
            $is('tierBps()') => $word(32).$word(count($this->tiers)).implode('', array_map($word, $this->tiers)),
            $is('nextRound()') => $word($this->nextRound),
            $is('seedCommitment()') => Hex::strip($this->commitment),
            $is('getRound(uint256)') => (function () use ($int, $word) {
                $round = $this->rounds[$int(0)] ?? ['status' => 0, 'target_block' => 0, 'total_tickets' => 0, 'pool' => '0'];

                return $word($round['status']).$word($round['target_block']).$word($round['total_tickets']).$word($round['pool']).str_repeat('0', 64);
            })(),
            $is('eligibleTickets(uint256,address)') => $word($this->eligible[$int(0).':'.$address(1)] ?? 0),
            $is('ticketsOf(uint256,address)') => $word($this->claimed[$int(0).':'.$address(1)] ?? 0),
            $is('prizeOwed(uint256,address)') => $word($this->owed[$int(0).':'.$address(1)] ?? '0'),
            default => throw new \RuntimeException("unexpected call {$selector}"),
        };
    }
}

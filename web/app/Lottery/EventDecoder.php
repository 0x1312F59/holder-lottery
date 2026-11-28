<?php

namespace App\Lottery;

use App\Chain\Hex;
use App\Chain\Log;

/** Turns HolderLottery logs into rows for the event tables. */
final class EventDecoder
{
    /** Every table the decoder writes to; each row carries its log's position. */
    public const TABLES = [
        'ticket_claims', 'round_fundings', 'round_closes', 'round_draws', 'winners',
        'round_voids', 'carry_overs', 'prize_claims', 'commitment_rotations',
    ];

    private const EVENTS = [
        'TicketsClaimed(uint256,address,uint256,uint256)' => 'ticket_claims',
        'RoundFunded(uint256,address,uint256)' => 'round_fundings',
        'RoundClosed(uint256,uint256,uint256)' => 'round_closes',
        'RoundDrawn(uint256,bytes32,bytes32,bytes32)' => 'round_draws',
        'WinnerDrawn(uint256,uint256,address,uint256,uint256)' => 'winners',
        'RoundVoided(uint256)' => 'round_voids',
        'PoolCarriedOver(uint256,uint256,uint256)' => 'carry_overs',
        'PrizeClaimed(uint256,address,uint256)' => 'prize_claims',
        'CommitmentRotated(bytes32)' => 'commitment_rotations',
    ];

    /** @var array<string, string> topic0 => table */
    private array $tables = [];

    public function __construct()
    {
        foreach (self::EVENTS as $signature => $table) {
            $this->tables[Hex::keccak($signature)] = $table;
        }
    }

    public static function topic(string $signature): string
    {
        return Hex::keccak($signature);
    }

    /**
     * The table and columns for a log, or null for events the app does not index (such as
     * OwnershipTransferred).
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public function decode(Log $log): ?array
    {
        $table = $this->tables[$log->topics[0] ?? ''] ?? null;
        if ($table === null) {
            return null;
        }
        $t = fn (int $i) => $log->topics[$i];
        $w = $log->words();

        $columns = match ($table) {
            'ticket_claims' => [
                'round' => Hex::toInt($t(1)), 'holder' => Hex::addressFromWord($t(2)),
                'first_ticket' => Hex::toInt($w[0]), 'count' => Hex::toInt($w[1]),
            ],
            'round_fundings' => [
                'round' => Hex::toInt($t(1)), 'funder' => Hex::addressFromWord($t(2)), 'amount' => Hex::toDecimal($w[0]),
            ],
            'round_closes' => [
                'round' => Hex::toInt($t(1)), 'total_tickets' => Hex::toInt($w[0]), 'target_block' => Hex::toInt($w[1]),
            ],
            'round_draws' => [
                'round' => Hex::toInt($t(1)), 'secret' => Hex::bytes32($w[0]),
                'target_hash' => Hex::bytes32($w[1]), 'seed' => Hex::bytes32($w[2]),
            ],
            'winners' => [
                'round' => Hex::toInt($t(1)), 'tier' => Hex::toInt($t(2)), 'holder' => Hex::addressFromWord($t(3)),
                'ticket' => Hex::toInt($w[0]), 'prize' => Hex::toDecimal($w[1]),
            ],
            'round_voids' => ['round' => Hex::toInt($t(1))],
            'carry_overs' => [
                'from_round' => Hex::toInt($t(1)), 'to_round' => Hex::toInt($t(2)), 'amount' => Hex::toDecimal($w[0]),
            ],
            'prize_claims' => [
                'round' => Hex::toInt($t(1)), 'holder' => Hex::addressFromWord($t(2)), 'amount' => Hex::toDecimal($w[0]),
            ],
            'commitment_rotations' => ['commitment' => Hex::bytes32($w[0])],
        };

        return [$table, $columns];
    }
}

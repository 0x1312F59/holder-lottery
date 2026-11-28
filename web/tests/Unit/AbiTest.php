<?php

use App\Chain\Hex;
use App\Chain\Log;
use App\Lottery\EventDecoder;

it('encodes dynamic uint256 arrays like the ABI', function () {
    // cast calldata "claimPrizes(uint256[])" "[1,2,30]"
    expect(Hex::encodeCall('claimPrizes(uint256[])', [[1, 2, 30]]))->toBe(
        '0x2869f35a'
        .'0000000000000000000000000000000000000000000000000000000000000020'
        .'0000000000000000000000000000000000000000000000000000000000000003'
        .'0000000000000000000000000000000000000000000000000000000000000001'
        .'0000000000000000000000000000000000000000000000000000000000000002'
        .'000000000000000000000000000000000000000000000000000000000000001e'
    );
});

it('encodes bytes32 arguments', function () {
    expect(substr(Hex::encodeCall('draw(bytes32)', ['0x'.str_repeat('a', 64)]), 0, 20))->toBe('0x629374abaaaaaaaaaa');
});

it('decodes a returned dynamic array', function () {
    $words = Hex::words('0x'.Hex::word('32', 'uint256').Hex::word('3', 'uint256')
        .Hex::word('5000', 'uint256').Hex::word('3000', 'uint256').Hex::word('2000', 'uint256'));
    expect(Hex::decodeUintArray($words))->toBe(['5000', '3000', '2000']);
});

it('decodes lottery events into rows', function () {
    $holder = '0x00000000000000000000000000000000000000a1';
    $log = new Log(
        address: '0xaa',
        topics: [
            '0x63b80531'.substr(Hex::keccak('TicketsClaimed(uint256,address,uint256,uint256)'), 10),
            '0x'.Hex::word('4', 'uint256'),
            '0x'.Hex::word($holder, 'address'),
        ],
        data: '0x'.Hex::word('120', 'uint256').Hex::word('25', 'uint256'),
        blockNumber: 9, blockHash: '0xb9', txHash: '0xt9', logIndex: 0,
    );
    expect((new EventDecoder)->decode($log))->toBe(['ticket_claims', [
        'round' => 4, 'holder' => $holder, 'first_ticket' => 120, 'count' => 25,
    ]]);
});

it('ignores events it does not index', function () {
    $log = new Log('0xaa', [Hex::keccak('OwnershipTransferred(address,address)')], '0x', 1, '0xb1', '0xt1', 0);
    expect((new EventDecoder)->decode($log))->toBeNull();
});

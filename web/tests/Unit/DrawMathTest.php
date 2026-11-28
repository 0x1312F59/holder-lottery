<?php

use App\Lottery\DrawMath;
use App\Lottery\HashChain;

// Reference values computed with Foundry's cast from the contract's formulas:
//   seed   = keccak256(abi.encode(secret, blockHash, round))
//   ticket = uint256(keccak256(abi.encode(seed, tier))) % totalTickets
const SECRET = '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const BLOCK_HASH = '0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const SEED = '0x90bcc3234b5f88d22ad91bcca5c5c7abac0b890d3fce039db58604ac598e4377';

it('derives the seed exactly as the contract does', function () {
    expect(DrawMath::seed(SECRET, BLOCK_HASH, 7))->toBe(SEED);
});

it('derives the winning ticket of each tier exactly as the contract does', function () {
    expect(DrawMath::winningTicket(SEED, 0, 854))->toBe(91)
        ->and(DrawMath::winningTicket(SEED, 1, 854))->toBe(340)
        ->and(DrawMath::winningTicket(SEED, 2, 854))->toBe(225);
});

it('splits the pool by tier and gives the remainder to the last tier', function () {
    expect(DrawMath::prizes('1000000001', [5000, 3000, 2000]))->toBe(['500000000', '300000000', '200000001'])
        ->and(DrawMath::prizes('0', [5000, 3000, 2000]))->toBe(['0', '0', '0']);
});

it('links a secret to its commitment by keccak256', function () {
    $commitment = '0x20ee8f1366f06926e9e8771d8fb9007a8537c8dfdb6a3f8c2cfd64db19d2ec90'; // cast keccak SECRET
    expect(HashChain::links(SECRET, $commitment))->toBeTrue()
        ->and(HashChain::links(BLOCK_HASH, $commitment))->toBeFalse();
});

it('reveals the hash chain backwards from its tip', function () {
    $chain = new HashChain(SECRET, 5);
    $tip = $chain->tip();
    $first = $chain->secretFor($tip);
    $second = $chain->secretFor($first);

    expect(HashChain::links($first, $tip))->toBeTrue()
        ->and(HashChain::links($second, $first))->toBeTrue()
        ->and($chain->secretFor('0x'.str_repeat('1', 64)))->toBeNull()
        ->and($chain->secretFor(SECRET))->toBeNull(); // the seed is the end of the chain
});

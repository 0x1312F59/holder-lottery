<?php

// Contract addresses come from the deploy step's output unless set explicitly.
$deploymentFile = env('DEPLOYMENT_FILE', base_path('../deployments/local.json'));
$deployment = is_file($deploymentFile) ? json_decode((string) file_get_contents($deploymentFile), true) : [];
$seedFile = env('DRAW_SEED_FILE', dirname($deploymentFile).'/draw-seed');

return [
    'rpc_url' => env('RPC_URL', 'http://127.0.0.1:8545'),
    // The chain's RPC as reachable from a visitor's browser wallet.
    'public_rpc_url' => env('PUBLIC_RPC_URL', 'http://localhost:8545'),
    'chain_id' => (int) env('CHAIN_ID', $deployment['chainId'] ?? 31337),
    'start_block' => (int) env('START_BLOCK', $deployment['deployBlock'] ?? 0),

    'address' => strtolower((string) env('LOTTERY_ADDRESS', $deployment['lottery'] ?? '')),
    // The commitment the lottery was deployed with: the first draw's secret must hash to it.
    'initial_commitment' => strtolower((string) env('INITIAL_COMMITMENT', $deployment['initialCommitment'] ?? '')),

    'hold_token' => [
        'address' => strtolower((string) env('HOLD_TOKEN_ADDRESS', $deployment['holdToken'] ?? '')),
        'symbol' => env('HOLD_TOKEN_SYMBOL', 'HOLD'),
        'decimals' => (int) env('HOLD_TOKEN_DECIMALS', 18),
    ],
    'prize_token' => [
        'address' => strtolower((string) env('PRIZE_TOKEN_ADDRESS', $deployment['prizeToken'] ?? '')),
        'symbol' => env('PRIZE_TOKEN_SYMBOL', 'DUSD'),
        'decimals' => (int) env('PRIZE_TOKEN_DECIMALS', 6),
    ],

    'blocks_per_scan' => (int) env('BLOCKS_PER_SCAN', 2000),
    // Block hashes kept to detect reorganisations this deep.
    'reorg_depth' => (int) env('REORG_DEPTH', 64),

    // The keeper closes and draws rounds. Its key only pays gas; its secret is the hash chain
    // seed, from which every draw's secret is derived.
    'keeper_private_key' => env('KEEPER_PRIVATE_KEY'),
    'draw_seed' => env('DRAW_SEED', is_file($seedFile) ? trim((string) file_get_contents($seedFile)) : null),
    'chain_length' => (int) env('DRAW_CHAIN_LENGTH', 1040),

    // Local demo: players with known keys, a time machine, simulated history.
    'demo' => (bool) env('DEMO_MODE', false),
    'demo_rounds' => (int) env('DEMO_HISTORY_ROUNDS', 8),
    // Anvil's public development accounts. They exist only on the local chain.
    'demo_minter_private_key' => '0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80',
    'demo_players' => [
        // How often each one remembers to claim tickets; the visitor plays by hand.
        ['name' => 'You', 'visitor' => true, 'key' => '0x2a871d0798f97d79848a013d4936a73bf4cc922c825d33c1cf7073dff6d409c6'],
        ['name' => 'Kraken Kate', 'habit' => 1.0, 'key' => '0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a'],
        ['name' => 'Diamond Dewi', 'habit' => 0.9, 'key' => '0x7c852118294e51e653712a81e05800f419141751be58f605c371e15141b007a6'],
        ['name' => 'Steady Sam', 'habit' => 1.0, 'key' => '0x47e179ec197488593b187f80a00eb0da91f1b9d0b13f8733639f19c30a34926a'],
        ['name' => 'Lucky Lin', 'habit' => 0.8, 'key' => '0x8b3a350cf5c34c9194ca85829a2df0ec3153be0318b5e2d3348e872092edffba'],
        ['name' => 'Weekend Wira', 'habit' => 0.85, 'key' => '0x92db14e403b83dfe3df233f83dfa3a0d7096f21ca9b0d6d6b8d88b2b4ec1564e'],
        ['name' => 'Tiny Toni', 'habit' => 1.0, 'key' => '0x4bbbf85ce3377467afe5d46f804f221813b2bb87f24d81f60f1fcdbf7cbf4356'],
        ['name' => 'Sleepy Sid', 'habit' => 0.5, 'key' => '0xdbda1821b80551c9d65939329250298aa3472ba22feea921c0cf5d620ea67b97'],
    ],
];

# Architecture

## Contracts

| Contract | Role |
|---|---|
| `HoldToken` | ERC-20 with per-account balance checkpoints keyed by timestamp (`balanceOfAt`) |
| `HolderLottery` | Ticket claims, funding, close / draw / void, prize collection. Reads balances through the `IBalanceHistory` interface |
| `DemoDollar` | Six-decimal prize token for the local demo; anyone can mint |

`script/DeployLocal.s.sol` derives the hash chain from `DRAW_SEED`, deploys all three,
mints HOLD to the demo players, funds 52 weeks of 1,000 DUSD and writes
`deployments/local.json`. `docker/deploy.sh` generates the seed from `/dev/urandom` into
`deployments/draw-seed`, which only the keeper reads.

## Web app (`web/`)

One Laravel application, run in three roles from the same image.

### Indexer (`php artisan lottery:index`)

`LotteryIndexer::tick()` reads the lottery's logs block range by block range and inserts
one row per event into its own table (`ticket_claims`, `round_fundings`, `round_closes`,
`round_draws`, `winners`, `round_voids`, `carry_overs`, `prize_claims`,
`commitment_rotations`). Each row carries `tx_hash`, `log_index`, `block_number` and the
block time, with a unique key on the log position, so replays are no-ops.

Reorganisations: the hashes of scanned blocks with events (and the last block of each
range) are kept for `REORG_DEPTH` blocks. Each pass compares them with the chain from the
newest down. If any changed, every row from the block after the highest unchanged one is
deleted and that range is scanned again. Starting from the highest *unchanged* block rather
than the lowest changed one matters: the new fork may have events in blocks where the old
one had none, and those blocks were never recorded. Nothing is updated in place, so there
is no other state to repair.

Round status is never stored. `Ledger` derives it from which events exist: drawn, voided,
empty (closed with no tickets), closed, or by time: upcoming, open, ended.

### Keeper (`php artisan lottery:keep`)

Every second: if the oldest unsettled round has ended and is open, `close()`; if it is
closed and its target block is mined, `draw(secret)` with the link before the current
commitment (`HashChain::secretFor`); if 256 blocks have passed, `voidRound()`. One
transaction at a time.

In demo mode the keeper also plays the seven other players (`DemoBots`): each claims once
per draw at a moment of its own, skips some draws according to its habit, and collects its
prizes. On first start `DemoSeeder` replays eight weeks with real transactions, moving only
the clock.

### API

| Route | Returns |
|---|---|
| `GET /api/lottery` | Rules, chain time, the open draw (pool, prizes, tickets), the latest draw, totals |
| `GET /api/rounds` | Every draw, newest first |
| `GET /api/rounds/{n}` | One draw with its ticket ranges and proof: secret, commitment, target block and hash, seed, and the server's three checks |
| `GET /api/leaderboard` | Winners by prize money, and the latest wins |
| `GET /api/players/{address}` | Balance, tickets this draw and next, prizes waiting, history |
| `GET /api/demo/players`, `POST /api/demo/players/{address}/claim-tickets`, `…/collect`, `…/buy`, `POST /api/demo/time` | Demo only (`DEMO_MODE=true`): act as a demo player, mint HOLD, move the clock |

### SPA (`resources/js`)

Vue 3, vue-router and viem. It polls `/api/lottery` (and the chosen player) every two
seconds and follows the chain's clock rather than the browser's. Visitors play as a demo
player, whose transactions the server signs with Anvil's development keys, or connect a
browser wallet, which signs `claimTickets` and `claimPrizes` itself. `lib/verify.ts`
recomputes the seed and winners of a draw with viem, independently of the server.

### Tests

`tests/Support/FakeChain.php` is an in-memory chain that mines blocks, emits lottery events
and reorganises on demand; `FakeLottery.php` answers the app's `eth_call`s from PHP state.
The feature tests drive the indexer, API and keeper against them.

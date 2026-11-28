# holder-lottery

[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Solidity](https://img.shields.io/badge/solidity-0.8.39-363636.svg)](contracts/foundry.toml)
[![Laravel](https://img.shields.io/badge/Laravel-12-red.svg)](web/composer.json)
[![Vue](https://img.shields.io/badge/Vue-3-green.svg)](web/package.json)

A weekly prize draw for the holders of a token. Holding is the ticket: every 100 tokens
held when a draw opens become one ticket, holders claim their tickets during the week, and
on Saturday each prize gets its own winning ticket. Anyone can check every draw.

![This week's draw, with the visitor's ticket and the last results](docs/images/play.png)

## Background

Token projects often reward holders with draws, airdrops or "lucky holder" giveaways. Most
are run off chain: someone exports a list of balances, picks winners with a script, and
asks everyone to trust both. On-chain versions usually fail in one of three ways:

- **Balances are read at draw time.** Anyone can borrow or buy tokens just before the
  draw, or pass the same tokens through several wallets, and count them many times.
- **The randomness can be steered.** A seed from `block.timestamp` or the operator's own
  number lets whoever controls it pick the winner after seeing the entries.
- **Nobody can check the result.** Winners are announced, not proven.

Holder Lottery closes all three. Tickets come from a balance snapshot taken before the
draw opened, the seed combines a secret committed long in advance with a block hash nobody
knew when tickets closed, and the web app recomputes every draw in the browser.

## How it works

```text
 holder                         HolderLottery                               keeper
 ──────                         ─────────────                               ──────
 holds HOLD  ──── balance history (HoldToken checkpoints, per second) ────▶
 claimTickets()  ─────────────▶ tickets = balance at (draw opens − 1 s) / 100,
                                capped at 250; numbered in claim order
                                         … the week ends …
                                close()  ◀──────────────────────────────── anyone
                                target block = next block
                                draw(secret) ◀───────────────── next link of the hash chain
                                seed = keccak(secret, blockhash(target), draw)
                                ticket of prize i = keccak(seed, i) mod tickets
 claimPrizes()  ◀───────────── prize tokens
```

1. **Tickets from a snapshot.** `HoldToken` records every balance change by timestamp.
   A draw counts what each holder had in the last second before it opened, so tokens bought,
   borrowed or moved during the week add nothing until the next draw, and the same tokens
   can never be counted in two wallets.
2. **Claimed, not automatic.** Holders claim once per draw. Claims are numbered
   consecutively, so ticket 0412 belongs to exactly one holder.
3. **A secret fixed in advance.** At deployment the operator commits to the end of a hash
   chain: a random seed hashed 1,040 times. Each draw must reveal the link before the current
   commitment, so every secret was fixed years before the tickets it decides.
4. **A block hash nobody knew.** When tickets close, the contract names the next block. Its
   hash goes into the seed, so not even the operator knew the outcome while tickets were open.
5. **Prizes split by tier.** 50%, 30% and 20% of the pool, each with its own winning ticket.
   A holder with many tickets can win more than one tier.

[docs/mechanics.md](docs/mechanics.md) covers the rules and the reasoning behind each.

## Engineering decisions

| Concern | Approach |
|---|---|
| Counting tokens twice | Balance checkpoints per second in the token; tickets read the balance at the second before the draw opened, which can no longer change |
| Flash loans and last-minute buys | The snapshot is in the past by the time a claim is possible, so nothing done in the claim transaction counts |
| Whales | Tickets are linear in holdings but capped per holder (250), so the largest holder cannot take every draw |
| Operator choosing a secret late | Hash-chain commitment: the next secret is the only preimage of the current commitment |
| Operator choosing which secret goes to which draw | Draws settle strictly in order and each consumes the next link |
| Operator withholding a bad outcome | Possible, but only once the block hash is known, and the round is then voided after 256 blocks with its prizes carried to the next draw. The operator can delay a draw, never choose a winner |
| Empty weeks | A draw without tickets carries its pool into the draw that is open |
| Verifiability | The contract's arithmetic is reimplemented in PHP (server-side checks) and in the browser with viem; the draw page shows each step |
| Reorganisations | The indexer stores events in append-only tables keyed by log position; a reorg is a delete from the fork block, then a rescan |
| Exact money | Amounts are integer base units in `NUMERIC(78, 0)` and handled with bcmath |

## Architecture

```text
             ┌──────────────────────────── docker compose ────────────────────────────┐
 browser ──▶ │ app (Laravel + Vue SPA) ──▶ PostgreSQL ◀── indexer (lottery:index)      │
             │        │                                      │                        │
             │        └──── eth_call ────▶ anvil ◀───────────┴── keeper (lottery:keep) │
             │                        (local chain) ◀── deploy (Foundry, once)         │
             └────────────────────────────────────────────────────────────────────────┘
```

| Part | What it does |
|---|---|
| [`contracts/`](contracts) | `HolderLottery`, `HoldToken` (balance history), a demo stablecoin for prizes; Foundry unit, fuzz and invariant tests |
| [`web/app/Lottery`](web/app/Lottery) | Indexer, keeper, draw arithmetic, hash chain, demo players and the replay of the first weeks |
| [`web/resources/js`](web/resources/js) | The single-page app: this week's draw and your tickets, high scores, replays of past draws with proofs |
| [`docker/`](docker) | The one-shot deploy step, which also generates the operator's secret seed |

[docs/architecture.md](docs/architecture.md) describes the indexer, the keeper and the API.

## Running it

Requires Docker with Compose.

```console
$ git clone --recurse-submodules https://github.com/0x1312F59/holder-lottery
$ cd holder-lottery
$ docker compose up --build
```

Open http://localhost:8080. The first start deploys the contracts, hands out tokens to
eight demo players, funds a year of weekly prizes and replays the first eight weeks, so
the leaderboard has history. This moves the local chain's clock about two months ahead.
If port 8080 or 8545 is taken, set `APP_PORT` or `ANVIL_PORT`, for example
`APP_PORT=8090 ANVIL_PORT=8645 docker compose up --build`.

| Service | Role |
|---|---|
| `anvil` | Local chain, one block per second |
| `deploy` | Deploys the contracts once and writes the operator's seed |
| `postgres` | Indexed events |
| `app` | API and web app (Laravel on FrankenPHP) |
| `indexer` | Copies contract events into the database, handling reorganisations |
| `keeper` | Closes and draws rounds; in the demo also plays the seven other players |

### Trying it

- **Claim your tickets.** You play as *You*, holding 2,500 HOLD: 25 tickets a week.
- **Skip to the draw.** The demo clock moves the chain to the end of the week. The other
  players claim, the keeper closes and draws, and the reels spin.
- **Check a draw.** *Watch the replay* opens the draw and its proof: the revealed secret against the
  commitment, the seed from the block hash, and each winning ticket, all recomputed in
  your browser.
- **See the snapshot at work.** *Buy 1,000 HOLD* mid-week: this week's tickets stay the
  same, next week's grow by ten.
- **Play as someone else.** *Player* switches to any demo player, or connects a
  browser wallet to the local chain.

The demo players use Anvil's public development keys. They exist only on this local chain
and must never hold real funds. `docker compose down -v` erases the chain and the database.

![A draw with its proof](docs/images/replay.png)

## Testing

```console
$ cd contracts && forge test
$ docker build --target test -t holder-lottery-test web && docker run --rm holder-lottery-test
```

| Suite | Covers |
|---|---|
| Contracts (34 unit and fuzz) | Snapshot timing (buys during the round, moving tokens to another wallet, the opening second itself), the cap, claim order and ticket ranges, funding rules, closing in order, empty rounds carrying over, the draw against a recomputed seed, the hash chain in order and without reuse, voiding after 256 blocks, prize collection, commitment rotation |
| Invariants (5) | 256 runs × 128 random actions (claims, transfers, mints, funding, time and block jumps, close, draw, void, collect): prize tokens fully accounted for, owed prizes backed, pools add up, tickets never exceed the snapshot, rounds settle in order |
| Unit (10) | Seed and winning tickets against values computed with Foundry's `cast`, prize split, hash chain, ABI encoding and event decoding |
| Feature (25) | The indexer against an in-memory chain (idempotent replays, reorganisations, including forks that add events to previously empty blocks), round status derivation, draw proofs and tampered draws, the leaderboard, player views, the keeper's decisions, the demo players |
| End to end | In a browser against the running stack: claim tickets, collect a prize, skip to the draw, watch the reels, and check its proof |

The contract tests were checked against eight deliberately injected bugs: a snapshot at
the round's first second, no double-claim check, no remainder for the last tier, a
commitment that does not advance, no cap, an off-by-one in the ticket search, voiding too
early, and carrying a pool into the wrong round. Each is caught.

## Design

The interface is an arcade cabinet. The page is a CRT screen in deep indigo with
scanlines, lit in the colours of cabinet art: coin yellow, cyan, magenta and button orange.
A score line runs along the top (`1UP`, `CREDITS` for your tickets, `HI-SCORE` for the
biggest winner), the leaderboard is a high-score table with one colour per rank, and past
draws are replays. Winning tickets appear on slot-machine reels, one per digit, that spin
and stop left to right, framed in the colour of their prize: gold for the jackpot, cyan
and magenta for the others. They spin once when a new draw arrives and again when a replay
opens. Headings, numbers and buttons use Press Start 2P; text uses VT323, a CRT terminal
face with unambiguous numerals.

![The high-score table](docs/images/high-scores.png)

## Limitations

- **Local demo.** The contracts have not been deployed elsewhere; the demo players, time
  machine and history replay assume Anvil.
- **Not audited.** Treat this as reference code.
- **Trust in liveness.** The operator cannot pick winners, but can delay a draw by not
  revealing. In production, Chainlink VRF or a threshold beacon would replace the hash chain.
- **The token must record history.** Tickets need balances at a past moment. An existing
  ERC20Votes token can be adapted through `getPastVotes` (votes follow delegation, so
  holders would self-delegate); a plain ERC-20 cannot.
- **Block hashes on a real chain.** A block producer could withhold a block to change the
  target hash. On a chain where producers could also hold many tickets, use VRF.
- **Reads scale with history.** The API loads indexed events per request, fine for
  hundreds of draws and thousands of claims; beyond that it would need summary tables.

## License

[MIT](LICENSE)

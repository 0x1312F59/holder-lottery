# Mechanics

The rules of `HolderLottery`, and why each is there.

## Draws

| Rule | Detail |
|---|---|
| Schedule | Draw *n* (round *n − 1* on chain) takes tickets for one week; the demo deployment aligns draws to Saturdays 13:00 UTC |
| Tickets | One per `ticketUnit` (100 HOLD) held at the snapshot, rounded down, capped at `maxTicketsPerHolder` (250) |
| Snapshot | The balance at the end of the last second before the draw opened (`roundStart − 1`) |
| Claiming | Once per draw, any time while it is open. Unclaimed tickets are not in the draw |
| Ticket numbers | Consecutive in claim order, from 0. Each claim is one range |
| Prize pool | Funded in advance by anyone, for the open draw or a later one, plus anything carried over |
| Tiers | 50%, 30%, 20% of the pool; the last tier takes the rounding remainder. Each tier is drawn independently, so one holder can win several |
| Collecting | Winners collect with `claimPrizes(rounds)`, any time, for any number of draws |

### Why the snapshot is one second before the draw opens

`HoldToken` writes a checkpoint on every transfer, keyed by block timestamp. Several blocks
can share a timestamp, so a lookup at the current second could still change within that
second. The token refuses lookups at or after the current second, and the lottery reads the
second before the draw opened. By the time anyone can claim, that second is over and its
balances are final. A flash loan, a purchase, or a transfer to a second wallet inside the
draw changes nothing until the next draw.

### Why tickets are claimed

Counting every holder automatically would mean iterating over all holders on chain, which
does not scale, or trusting an off-chain list, which is what this design avoids. A claim
costs the holder one transaction a week; in exchange each claim is a ticket range the draw
can search in O(log n).

## Randomness

```text
seed      = keccak256(abi.encode(secret, blockhash(targetBlock), round))
ticket(i) = uint256(keccak256(abi.encode(seed, i))) % totalTickets
```

**The secret.** Before deployment the operator picks a random seed `s₀` and computes
`sᵢ = keccak256(sᵢ₋₁)` up to `s₁₀₄₀`. The lottery is deployed with `s₁₀₄₀` as its
commitment. The first draw must reveal `s₁₀₃₉`, the only value that hashes to it; the
second `s₁₀₃₈`; and so on. Each secret was fixed at deployment, and revealing one tells
nothing about the next, which is one hash *earlier* in the chain.

**The block hash.** `close()` ends ticket claims and names the next block as the target.
When `close()` runs, that block does not exist yet, so its hash is unknown to everyone,
including the operator who already knows the secret.

**Order.** Rounds settle strictly in order (`nextRound`): a round cannot close before the
previous one is drawn or voided. Otherwise an operator with two rounds waiting could choose
which secret to use for which.

**Withholding.** Once the target block is mined the operator can compute the result before
revealing. Not revealing does not let them pick another outcome: after 256 blocks
`blockhash` returns zero, anyone can call `voidRound()`, and the pool carries over to the
open draw. The worst an operator can do is delay prizes. Chainlink VRF or a threshold
beacon would remove even that.

**Rotation.** When the chain runs out, the owner can commit to a new tip, but not while a
round is closed and waiting, when the target hash might already be known.

## Carry-overs

A round with no tickets is marked *empty* when closed and its pool moves to the round that
is open at that moment, which is not necessarily the next one if nobody closed it for a
while. A voided round does the same.

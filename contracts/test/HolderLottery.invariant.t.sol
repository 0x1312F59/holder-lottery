// SPDX-License-Identifier: MIT
pragma solidity 0.8.39;

import {Test} from "forge-std/Test.sol";

import {DemoDollar} from "../src/DemoDollar.sol";
import {HoldToken} from "../src/HoldToken.sol";
import {HolderLottery} from "../src/HolderLottery.sol";
import {IBalanceHistory} from "../src/IBalanceHistory.sol";

/// Drives the lottery through random sequences of everything that can happen to it, and keeps
/// ghost totals to check against.
contract LotteryHandler is Test {
    HoldToken internal hold;
    DemoDollar internal dusd;
    HolderLottery internal lottery;
    address internal owner;
    bytes32[] internal chain;
    uint256 internal revealed;

    address[] public holders;
    uint256 public funded;
    uint256 public collected;
    uint256 public owedTotal;
    /// Tickets each holder claimed in each round, as recorded by the handler.
    mapping(uint256 round => mapping(address holder => uint256)) public claimedTickets;
    /// Balance each holder had at each round's snapshot (recorded when the round opened).
    mapping(uint256 round => mapping(address holder => uint256)) public snapshotBalance;
    mapping(uint256 round => bool) internal snapshotRecorded;
    uint256 public drawnRounds;
    uint256 public settledPools; // pools of drawn rounds

    constructor(
        HoldToken hold_,
        DemoDollar dusd_,
        HolderLottery lottery_,
        address owner_,
        bytes32[] memory chain_
    ) {
        hold = hold_;
        dusd = dusd_;
        lottery = lottery_;
        owner = owner_;
        chain = chain_;
        for (uint256 i; i < 6; ++i) {
            address holder = address(uint160(0xA000 + i));
            holders.push(holder);
            vm.prank(owner);
            hold.mint(holder, (i + 1) * 1_000e18);
        }
    }

    function holderCount() external view returns (uint256) {
        return holders.length;
    }

    function _holder(uint256 seed) internal view returns (address) {
        return holders[seed % holders.length];
    }

    function _current() internal view returns (uint256) {
        return block.timestamp < lottery.start() ? 0 : lottery.currentRound();
    }

    /// Records each round's snapshot balances when the round is first seen open.
    function _recordSnapshot() internal {
        if (block.timestamp < lottery.start()) return;
        uint256 r = lottery.currentRound();
        if (snapshotRecorded[r]) return;
        snapshotRecorded[r] = true;
        for (uint256 i; i < holders.length; ++i) {
            snapshotBalance[r][holders[i]] = hold.balanceOfAt(holders[i], lottery.snapshotTime(r));
        }
    }

    function claimTickets(uint256 who) external {
        if (block.timestamp < lottery.start()) return;
        _recordSnapshot();
        address holder = _holder(who);
        uint256 r = lottery.currentRound();
        if (lottery.ticketsOf(r, holder) != 0 || lottery.eligibleTickets(r, holder) == 0) return;
        vm.prank(holder);
        claimedTickets[r][holder] = lottery.claimTickets();
    }

    function transfer(uint256 from, uint256 to, uint256 amount) external {
        _recordSnapshot();
        address sender = _holder(from);
        amount = bound(amount, 0, hold.balanceOf(sender));
        vm.prank(sender);
        hold.transfer(_holder(to), amount);
    }

    function mint(uint256 who, uint256 amount) external {
        _recordSnapshot();
        amount = bound(amount, 0, 100_000e18);
        vm.prank(owner);
        hold.mint(_holder(who), amount);
    }

    function fund(uint256 ahead, uint256 amount) external {
        amount = bound(amount, 1, 1e12);
        uint256 r = _current() + bound(ahead, 0, 3);
        dusd.mint(address(this), amount);
        dusd.approve(address(lottery), amount);
        lottery.fund(r, amount);
        funded += amount;
    }

    function skipTime(uint256 seconds_) external {
        vm.warp(vm.getBlockTimestamp() + bound(seconds_, 1, 10 days));
        vm.roll(vm.getBlockNumber() + 1);
        _recordSnapshot();
    }

    function skipBlocks(uint256 blocks) external {
        vm.roll(vm.getBlockNumber() + bound(blocks, 1, 300));
    }

    function close() external {
        uint256 r = lottery.nextRound();
        if (lottery.getRound(r).status != HolderLottery.Status.Open) return;
        if (block.timestamp < lottery.roundEnd(r)) return;
        lottery.close();
    }

    function draw() external {
        uint256 r = lottery.nextRound();
        HolderLottery.Round memory round = lottery.getRound(r);
        if (round.status != HolderLottery.Status.Closed) return;
        uint256 now_ = vm.getBlockNumber();
        if (now_ <= round.targetBlock || now_ > round.targetBlock + 256) return;
        lottery.draw(chain[chain.length - 2 - revealed]);
        revealed++;
        drawnRounds++;
        settledPools += round.pool;
        owedTotal += round.pool;
    }

    function voidRound() external {
        uint256 r = lottery.nextRound();
        HolderLottery.Round memory round = lottery.getRound(r);
        if (round.status != HolderLottery.Status.Closed) return;
        if (vm.getBlockNumber() <= round.targetBlock + 256) return;
        lottery.voidRound();
    }

    function collect(uint256 who) external {
        address holder = _holder(who);
        uint256 next = lottery.nextRound();
        uint256[] memory rounds = new uint256[](next);
        uint256 expected;
        for (uint256 r; r < next; ++r) {
            rounds[r] = r;
            expected += lottery.prizeOwed(r, holder);
        }
        if (expected == 0) return;
        vm.prank(holder);
        uint256 paid = lottery.claimPrizes(rounds);
        assertEq(paid, expected);
        collected += paid;
        owedTotal -= paid;
    }
}

contract HolderLotteryInvariantTest is Test {
    HoldToken internal hold;
    DemoDollar internal dusd;
    HolderLottery internal lottery;
    LotteryHandler internal handler;

    function setUp() public {
        vm.warp(1_000_000);
        address owner = makeAddr("owner");
        bytes32[] memory chain = new bytes32[](200);
        chain[0] = keccak256("invariant seed");
        for (uint256 i = 1; i < chain.length; ++i) {
            chain[i] = keccak256(abi.encodePacked(chain[i - 1]));
        }
        hold = new HoldToken(owner);
        dusd = new DemoDollar();
        uint16[] memory bps = new uint16[](3);
        bps[0] = 5000;
        bps[1] = 3000;
        bps[2] = 2000;
        lottery = new HolderLottery(
            IBalanceHistory(address(hold)),
            dusd,
            block.timestamp + 1 days,
            7 days,
            100e18,
            50,
            bps,
            chain[chain.length - 1],
            owner
        );
        handler = new LotteryHandler(hold, dusd, lottery, owner, chain);
        targetContract(address(handler));
    }

    /// The lottery holds exactly what was funded minus what was paid out.
    function invariant_prizeTokensAreAccountedFor() public view {
        assertEq(dusd.balanceOf(address(lottery)), handler.funded() - handler.collected());
    }

    /// Prizes still owed can always be paid.
    function invariant_owedPrizesAreBacked() public view {
        assertLe(handler.owedTotal(), dusd.balanceOf(address(lottery)));
    }

    /// Everything funded sits in exactly one place: the pool of an unsettled round, or the pool
    /// of a drawn round (now prizes). Pools of empty and voided rounds moved on and are not counted.
    function invariant_poolsAddUp() public view {
        uint256 next = lottery.nextRound();
        uint256 horizon = (block.timestamp < lottery.start() ? 0 : lottery.currentRound()) + 4;
        uint256 open;
        for (uint256 r = next; r <= horizon; ++r) {
            open += lottery.getRound(r).pool;
        }
        assertEq(open + handler.settledPools(), handler.funded());
    }

    /// No holder ever has more tickets in a round than their snapshot balance allows.
    function invariant_ticketsNeverExceedTheSnapshot() public view {
        uint256 last = block.timestamp < lottery.start() ? 0 : lottery.currentRound();
        for (uint256 r; r <= last; ++r) {
            uint256 total;
            for (uint256 i; i < handler.holderCount(); ++i) {
                address holder = handler.holders(i);
                uint256 tickets = lottery.ticketsOf(r, holder);
                assertEq(tickets, handler.claimedTickets(r, holder));
                if (tickets > 0) {
                    uint256 allowed = handler.snapshotBalance(r, holder) / 100e18;
                    assertLe(tickets, allowed > 50 ? 50 : allowed);
                }
                total += tickets;
            }
            assertEq(lottery.getRound(r).totalTickets, total);
        }
    }

    /// Rounds settle in order: nothing past the pointer is settled, nothing before it is open.
    function invariant_roundsSettleInOrder() public view {
        uint256 next = lottery.nextRound();
        for (uint256 r; r < next; ++r) {
            HolderLottery.Status status = lottery.getRound(r).status;
            assertTrue(
                status == HolderLottery.Status.Drawn || status == HolderLottery.Status.Empty
                    || status == HolderLottery.Status.Voided
            );
        }
        HolderLottery.Status pending = lottery.getRound(next).status;
        assertTrue(pending == HolderLottery.Status.Open || pending == HolderLottery.Status.Closed);
        assertTrue(lottery.getRound(next + 1).status == HolderLottery.Status.Open);
    }
}

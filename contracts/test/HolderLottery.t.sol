// SPDX-License-Identifier: MIT
pragma solidity 0.8.39;

import {Test} from "forge-std/Test.sol";

import {DemoDollar} from "../src/DemoDollar.sol";
import {HoldToken} from "../src/HoldToken.sol";
import {HolderLottery} from "../src/HolderLottery.sol";
import {IBalanceHistory} from "../src/IBalanceHistory.sol";

/// Shared setup: a token, a prize token, a lottery with a hash chain of secrets.
abstract contract LotteryFixture is Test {
    uint256 internal constant WEEK = 7 days;
    uint256 internal constant UNIT = 100e18; // 100 HOLD per ticket
    uint256 internal constant CAP = 500;
    uint256 internal constant CHAIN_LENGTH = 64;

    HoldToken internal hold;
    DemoDollar internal dusd;
    HolderLottery internal lottery;
    uint256 internal start;

    address internal owner = makeAddr("owner");
    address internal alice = makeAddr("alice");
    address internal bob = makeAddr("bob");
    address internal carol = makeAddr("carol");

    /// chain[i + 1] = keccak256(chain[i]); the lottery is committed to the last link and the
    /// operator reveals links backwards.
    bytes32[] internal chain;
    uint256 internal revealed;

    function setUp() public virtual {
        vm.warp(1_000_000);
        chain.push(keccak256("operator seed"));
        for (uint256 i = 1; i <= CHAIN_LENGTH; ++i) {
            chain.push(keccak256(abi.encodePacked(chain[i - 1])));
        }

        hold = new HoldToken(owner);
        dusd = new DemoDollar();
        start = block.timestamp + 1 hours;
        lottery = new HolderLottery(
            IBalanceHistory(address(hold)), dusd, start, WEEK, UNIT, CAP, tiers(), chain[CHAIN_LENGTH], owner
        );
    }

    function tiers() internal pure returns (uint16[] memory bps) {
        bps = new uint16[](3);
        bps[0] = 5000;
        bps[1] = 3000;
        bps[2] = 2000;
    }

    function nextSecret() internal returns (bytes32) {
        return chain[CHAIN_LENGTH - 1 - revealed++];
    }

    function give(address to, uint256 amount) internal {
        vm.prank(owner);
        hold.mint(to, amount);
    }

    function fundRound(uint256 r, uint256 amount) internal {
        dusd.mint(address(this), amount);
        dusd.approve(address(lottery), amount);
        lottery.fund(r, amount);
    }

    function warpTo(uint256 timestamp) internal {
        vm.warp(timestamp);
        vm.roll(vm.getBlockNumber() + 1);
    }

    function claim(address holder) internal returns (uint256) {
        vm.prank(holder);
        return lottery.claimTickets();
    }

    /// Ends round `r`, closes it and draws it with the next secret.
    function closeAndDraw(uint256 r) internal {
        warpTo(lottery.roundEnd(r));
        lottery.close();
        vm.roll(vm.getBlockNumber() + 2);
        lottery.draw(nextSecret());
    }

    function owed(uint256 r, address holder) internal view returns (uint256) {
        return lottery.prizeOwed(r, holder);
    }
}

contract HolderLotteryTest is LotteryFixture {
    // ───────────────────────────── tickets ─────────────────────────────

    function test_ticketsComeFromTheSnapshotBeforeTheRound() public {
        give(alice, 2_550e18);
        warpTo(start);
        assertEq(lottery.eligibleTickets(0, alice), 25, "one ticket per 100 HOLD, rounded down");
        assertEq(claim(alice), 25);
        assertEq(lottery.ticketsOf(0, alice), 25);
    }

    function test_tokensBoughtDuringTheRoundDoNotCount() public {
        warpTo(start + 1);
        give(alice, 10_000e18); // e.g. bought or flash-borrowed after the snapshot
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.NoTickets.selector, 0));
        claim(alice);
        // They count from the next round on.
        warpTo(lottery.roundStart(1));
        assertEq(claim(alice), 100);
    }

    function test_movingTokensToAnotherWalletDoesNotDoubleTickets() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        vm.prank(alice);
        hold.transfer(bob, 1_000e18);
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.NoTickets.selector, 0));
        claim(bob);
        assertEq(lottery.eligibleTickets(0, alice), 10, "the snapshot still credits alice");
    }

    function test_sellingAfterTheSnapshotKeepsThatRoundsTickets() public {
        give(alice, 1_000e18);
        warpTo(start + 1 days);
        vm.prank(alice);
        hold.transfer(bob, 1_000e18);
        assertEq(claim(alice), 10);
    }

    function test_balanceAtTheStartSecondItselfDoesNotCount() public {
        warpTo(start);
        give(alice, 1_000e18); // same second the round opens: after the snapshot
        assertEq(lottery.eligibleTickets(0, alice), 0);
    }

    function test_ticketsAreCappedPerHolder() public {
        give(alice, 1_000_000e18);
        warpTo(start);
        assertEq(claim(alice), CAP);
    }

    function test_claimingTwiceInARoundReverts() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.AlreadyClaimed.selector, 0));
        claim(alice);
    }

    function test_claimingBeforeTheStartReverts() public {
        give(alice, 1_000e18);
        vm.expectRevert(HolderLottery.NotStarted.selector);
        claim(alice);
    }

    function test_ticketNumbersFollowClaimOrder() public {
        give(alice, 300e18);
        give(bob, 500e18);
        warpTo(start);
        vm.expectEmit(address(lottery));
        emit HolderLottery.TicketsClaimed(0, bob, 0, 5);
        claim(bob);
        vm.expectEmit(address(lottery));
        emit HolderLottery.TicketsClaimed(0, alice, 5, 3);
        claim(alice);
        assertEq(lottery.holderOfTicket(0, 0), bob);
        assertEq(lottery.holderOfTicket(0, 4), bob);
        assertEq(lottery.holderOfTicket(0, 5), alice);
        assertEq(lottery.holderOfTicket(0, 7), alice);
        assertEq(lottery.getRound(0).totalTickets, 8);
    }

    function test_balanceHistoryRefusesTheOpenSecond() public {
        vm.expectRevert(
            abi.encodeWithSelector(HoldToken.FutureLookup.selector, block.timestamp, uint48(block.timestamp))
        );
        hold.balanceOfAt(alice, block.timestamp);
    }

    // ───────────────────────────── funding ─────────────────────────────

    function test_anyoneCanFundCurrentAndFutureRounds() public {
        fundRound(0, 100e6);
        fundRound(5, 70e6);
        assertEq(lottery.getRound(0).pool, 100e6);
        assertEq(lottery.getRound(5).pool, 70e6);
        assertEq(dusd.balanceOf(address(lottery)), 170e6);
    }

    function test_fundingAnEndedRoundReverts() public {
        warpTo(lottery.roundStart(2));
        dusd.mint(address(this), 1e6);
        dusd.approve(address(lottery), 1e6);
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.RoundAlreadyEnded.selector, 1));
        lottery.fund(1, 1e6);
    }

    function test_fundingNothingReverts() public {
        vm.expectRevert(HolderLottery.ZeroAmount.selector);
        lottery.fund(0, 0);
    }

    // ───────────────────────────── closing ─────────────────────────────

    function test_closingBeforeTheEndReverts() public {
        warpTo(lottery.roundEnd(0) - 1);
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.RoundNotEnded.selector, 0));
        lottery.close();
    }

    function test_claimsStopWhenTheRoundEnds() public {
        give(alice, 1_000e18);
        warpTo(lottery.roundEnd(0));
        // The current round is now round 1; a claim lands there, never in round 0.
        claim(alice);
        assertEq(lottery.ticketsOf(0, alice), 0);
        assertEq(lottery.ticketsOf(1, alice), 10);
    }

    function test_emptyRoundCarriesItsPoolToTheCurrentRound() public {
        fundRound(0, 1_000e6);
        fundRound(1, 200e6);
        warpTo(lottery.roundEnd(0) + 1 days);
        vm.expectEmit(address(lottery));
        emit HolderLottery.PoolCarriedOver(0, 1, 1_000e6);
        lottery.close();
        assertEq(uint8(lottery.getRound(0).status), uint8(HolderLottery.Status.Empty));
        assertEq(lottery.getRound(1).pool, 1_200e6);
        assertEq(lottery.nextRound(), 1);
    }

    function test_lateCloseCarriesIntoTheRoundThatIsOpenNow() public {
        fundRound(0, 1_000e6);
        warpTo(lottery.roundStart(3) + 1);
        lottery.close(); // round 0, empty
        assertEq(lottery.getRound(3).pool, 1_000e6);
        lottery.close(); // round 1, empty, nothing to carry
        lottery.close(); // round 2
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.RoundNotEnded.selector, 3));
        lottery.close();
    }

    function test_roundsCloseInOrder() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        warpTo(lottery.roundEnd(1));
        lottery.close(); // round 0 now waits for its draw
        vm.expectRevert(HolderLottery.NothingToClose.selector);
        lottery.close(); // round 1 must wait until round 0 is drawn
    }

    function test_closeFixesTheNextBlockAsTarget() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        warpTo(lottery.roundEnd(0));
        vm.expectEmit(address(lottery));
        emit HolderLottery.RoundClosed(0, 10, block.number + 1);
        lottery.close();
        assertEq(lottery.getRound(0).targetBlock, block.number + 1);
    }

    // ───────────────────────────── drawing ─────────────────────────────

    function test_drawPicksWinnersFromTheSeedAndSplitsThePool() public {
        give(alice, 1_000e18);
        give(bob, 3_000e18);
        give(carol, 6_000e18);
        fundRound(0, 1_000e6 + 1); // an odd amount: the last tier gets the remainder
        warpTo(start);
        claim(alice);
        claim(bob);
        claim(carol);

        warpTo(lottery.roundEnd(0));
        lottery.close();
        uint256 target = lottery.getRound(0).targetBlock;
        vm.roll(target + 1);
        bytes32 hash = keccak256("target block");
        vm.setBlockhash(target, hash);
        bytes32 secret = nextSecret();
        bytes32 seed = keccak256(abi.encode(secret, hash, uint256(0)));

        vm.expectEmit(address(lottery));
        emit HolderLottery.RoundDrawn(0, secret, hash, seed);
        lottery.draw(secret);

        HolderLottery.Round memory round = lottery.getRound(0);
        assertEq(uint8(round.status), uint8(HolderLottery.Status.Drawn));
        assertEq(round.seed, seed);
        (address[] memory holders, uint256[] memory tickets) = lottery.winners(0);
        assertEq(holders.length, 3);
        uint256[3] memory prizes = [uint256(500e6), 300e6, 200e6 + 1];
        uint256 sum;
        for (uint256 tier; tier < 3; ++tier) {
            uint256 expected = uint256(keccak256(abi.encode(seed, tier))) % 100;
            assertEq(tickets[tier], expected, "ticket from the seed");
            address holder = expected < 10 ? alice : expected < 40 ? bob : carol;
            assertEq(holders[tier], holder, "holder of that ticket");
            sum += prizes[tier];
        }
        assertEq(owed(0, alice) + owed(0, bob) + owed(0, carol), sum, "whole pool assigned");
        assertEq(sum, 1_000e6 + 1);
        assertEq(lottery.seedCommitment(), secret, "the chain moves one link");
        assertEq(lottery.nextRound(), 1);
    }

    function test_drawNeedsTheTargetBlockToBeMined() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        warpTo(lottery.roundEnd(0));
        lottery.close();
        uint256 target = lottery.getRound(0).targetBlock;
        vm.roll(target);
        bytes32 secret = nextSecret();
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.TooEarly.selector, target));
        lottery.draw(secret);
    }

    function test_drawRejectsASecretOffTheChain() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        warpTo(lottery.roundEnd(0));
        lottery.close();
        vm.roll(vm.getBlockNumber() + 2);
        vm.expectRevert(HolderLottery.WrongSecret.selector);
        lottery.draw(keccak256("a secret chosen after seeing the tickets"));
        // A link further down the chain is not accepted either: links go strictly in order.
        vm.expectRevert(HolderLottery.WrongSecret.selector);
        lottery.draw(chain[CHAIN_LENGTH - 2]);
    }

    function test_eachDrawConsumesTheNextLink() public {
        give(alice, 1_000e18);
        warpTo(start);
        claim(alice);
        closeAndDraw(0);
        // Revealing the same secret again would let the operator reuse a known value.
        bytes32 used = chain[CHAIN_LENGTH - 1];
        warpTo(lottery.roundStart(1));
        claim(alice);
        warpTo(lottery.roundEnd(1));
        lottery.close();
        vm.roll(vm.getBlockNumber() + 2);
        vm.expectRevert(HolderLottery.WrongSecret.selector);
        lottery.draw(used);
        lottery.draw(nextSecret());
        assertEq(uint8(lottery.getRound(1).status), uint8(HolderLottery.Status.Drawn));
    }

    function test_drawWithoutAClosedRoundReverts() public {
        vm.expectRevert(HolderLottery.NothingToDraw.selector);
        lottery.draw(chain[CHAIN_LENGTH - 1]);
    }

    function test_soleHolderWinsEveryTier() public {
        give(alice, 100e18);
        fundRound(0, 900e6);
        warpTo(start);
        claim(alice);
        closeAndDraw(0);
        assertEq(owed(0, alice), 900e6);
    }

    // ───────────────────────────── voiding ─────────────────────────────

    function test_roundNotDrawnInTimeIsVoidedAndCarriesOver() public {
        give(alice, 1_000e18);
        fundRound(0, 1_000e6);
        warpTo(start);
        claim(alice);
        warpTo(lottery.roundEnd(0));
        lottery.close();
        uint256 target = lottery.getRound(0).targetBlock;

        vm.roll(target + 256);
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.StillDrawable.selector, target));
        lottery.voidRound();

        vm.roll(target + 257);
        bytes32 secret = nextSecret();
        vm.expectRevert(abi.encodeWithSelector(HolderLottery.BlockhashExpired.selector, target));
        lottery.draw(secret);

        lottery.voidRound();
        assertEq(uint8(lottery.getRound(0).status), uint8(HolderLottery.Status.Voided));
        assertEq(lottery.getRound(1).pool, 1_000e6);
        // The withheld secret is still the next link, now for a different block hash.
        assertEq(lottery.seedCommitment(), chain[CHAIN_LENGTH]);
        claim(alice);
        warpTo(lottery.roundEnd(1));
        lottery.close();
        vm.roll(vm.getBlockNumber() + 2);
        lottery.draw(secret);
        assertEq(owed(1, alice), 1_000e6);
    }

    function test_voidingWithoutAClosedRoundReverts() public {
        vm.expectRevert(HolderLottery.NothingToDraw.selector);
        lottery.voidRound();
    }

    // ───────────────────────────── prizes ─────────────────────────────

    function test_winnerCollectsPrizesFromSeveralRounds() public {
        give(alice, 100e18);
        fundRound(0, 300e6);
        fundRound(1, 200e6);
        warpTo(start);
        claim(alice);
        closeAndDraw(0);
        warpTo(lottery.roundStart(1));
        claim(alice);
        closeAndDraw(1);

        uint256[] memory rounds = new uint256[](2);
        rounds[0] = 0;
        rounds[1] = 1;
        vm.prank(alice);
        assertEq(lottery.claimPrizes(rounds), 500e6);
        assertEq(dusd.balanceOf(alice), 500e6);
        assertEq(owed(0, alice), 0);

        vm.prank(alice);
        vm.expectRevert(HolderLottery.NothingToCollect.selector);
        lottery.claimPrizes(rounds);
    }

    function test_nonWinnerCannotCollect() public {
        give(alice, 100e18);
        fundRound(0, 300e6);
        warpTo(start);
        claim(alice);
        closeAndDraw(0);
        uint256[] memory rounds = new uint256[](1);
        vm.prank(bob);
        vm.expectRevert(HolderLottery.NothingToCollect.selector);
        lottery.claimPrizes(rounds);
    }

    // ───────────────────────────── admin ─────────────────────────────

    function test_commitmentCanBeRotatedOnlyWhileNoDrawIsPending() public {
        give(alice, 100e18);
        warpTo(start);
        claim(alice);
        warpTo(lottery.roundEnd(0));
        lottery.close();
        vm.prank(owner);
        vm.expectRevert(HolderLottery.DrawPending.selector);
        lottery.rotateCommitment(keccak256("new tip"));

        vm.roll(vm.getBlockNumber() + 2);
        lottery.draw(nextSecret());
        vm.prank(owner);
        lottery.rotateCommitment(keccak256("new tip"));
        assertEq(lottery.seedCommitment(), keccak256("new tip"));
    }

    function test_onlyTheOwnerRotates() public {
        vm.prank(alice);
        vm.expectRevert();
        lottery.rotateCommitment(keccak256("new tip"));
    }

    function test_constructorRejectsBadConfig() public {
        uint16[] memory bad = new uint16[](2);
        bad[0] = 6000;
        bad[1] = 3000; // sums to 90%
        vm.expectRevert(HolderLottery.InvalidConfig.selector);
        new HolderLottery(
            IBalanceHistory(address(hold)), dusd, start, WEEK, UNIT, CAP, bad, bytes32(uint256(1)), owner
        );

        vm.expectRevert(HolderLottery.InvalidConfig.selector);
        new HolderLottery(
            IBalanceHistory(address(hold)), dusd, start, WEEK, UNIT, CAP, tiers(), bytes32(0), owner
        );

        uint16[] memory none = new uint16[](0);
        vm.expectRevert(HolderLottery.InvalidConfig.selector);
        new HolderLottery(
            IBalanceHistory(address(hold)), dusd, start, WEEK, UNIT, CAP, none, bytes32(uint256(1)), owner
        );

        vm.expectRevert(HolderLottery.InvalidConfig.selector);
        new HolderLottery(
            IBalanceHistory(address(hold)), dusd, start, 0, UNIT, CAP, tiers(), bytes32(uint256(1)), owner
        );
    }

    // ───────────────────────────── fuzz ─────────────────────────────

    /// Every ticket number maps to the holder whose claimed range contains it.
    function testFuzz_holderOfTicketMatchesTheClaimedRanges(uint8 holders, uint256 salt) public {
        holders = uint8(bound(holders, 1, 40));
        address[] memory accounts = new address[](holders);
        uint256[] memory counts = new uint256[](holders);
        for (uint256 i; i < holders; ++i) {
            accounts[i] = address(uint160(0x1000 + i));
            counts[i] = bound(uint256(keccak256(abi.encode(salt, i))), 1, CAP + 50);
            give(accounts[i], counts[i] * UNIT);
        }
        warpTo(start);
        uint256 first;
        for (uint256 i; i < holders; ++i) {
            uint256 got = claim(accounts[i]);
            assertEq(got, counts[i] > CAP ? CAP : counts[i]);
            assertEq(lottery.holderOfTicket(0, first), accounts[i], "first ticket");
            assertEq(lottery.holderOfTicket(0, first + got - 1), accounts[i], "last ticket");
            first += got;
        }
        assertEq(lottery.getRound(0).totalTickets, first);
    }

    /// The prizes of a draw always add up to the pool, whatever the pool and the tickets.
    function testFuzz_prizesAddUpToThePool(uint256 pool, uint8 holders) public {
        pool = bound(pool, 1, 1e30);
        holders = uint8(bound(holders, 1, 12));
        for (uint256 i; i < holders; ++i) {
            give(address(uint160(0x2000 + i)), (i + 1) * UNIT);
        }
        fundRound(0, pool);
        warpTo(start);
        for (uint256 i; i < holders; ++i) {
            claim(address(uint160(0x2000 + i)));
        }
        closeAndDraw(0);
        uint256 total;
        for (uint256 i; i < holders; ++i) {
            total += owed(0, address(uint160(0x2000 + i)));
        }
        assertEq(total, pool);
    }
}

// SPDX-License-Identifier: MIT
pragma solidity 0.8.39;

import {Ownable} from "@openzeppelin/contracts/access/Ownable.sol";
import {IERC20} from "@openzeppelin/contracts/token/ERC20/IERC20.sol";
import {SafeERC20} from "@openzeppelin/contracts/token/ERC20/utils/SafeERC20.sol";
import {SafeCast} from "@openzeppelin/contracts/utils/math/SafeCast.sol";

import {IBalanceHistory} from "./IBalanceHistory.sol";

/// @title HolderLottery
/// @notice A weekly prize draw for the holders of a token. Holding is the ticket: during a
/// round, each holder can claim one ticket per `ticketUnit` tokens they held at the round's
/// snapshot (the last second before it began). After the round ends, winning tickets are drawn
/// for each prize tier and the winners collect their prizes.
///
/// Fairness rests on three rules:
///  - Tickets come from a snapshot taken before the round opened, so tokens bought, borrowed
///    or passed to another wallet during the round add no tickets.
///  - The draw seed mixes a secret the operator committed to in advance (one link of a hash
///    chain) with the hash of a block mined after ticket sales closed. Neither part can be
///    chosen once tickets are known, and anyone can recompute the seed and the winners.
///  - Rounds are drawn strictly in order and each draw consumes the next link of the chain,
///    so the operator cannot pick which secret goes with which round. The most an operator
///    can do is not reveal: after 256 blocks the round is voided and its prizes carry over.
contract HolderLottery is Ownable {
    using SafeERC20 for IERC20;

    enum Status {
        Open, // taking ticket claims, or ended and not yet closed
        Closed, // ticket sales over, waiting for the draw
        Drawn,
        Empty, // nobody claimed tickets; the pool carried over
        Voided // not drawn in time; the pool carried over
    }

    struct Round {
        Status status;
        uint64 targetBlock; // block whose hash goes into the seed
        uint96 totalTickets;
        uint256 pool; // prize tokens funded for or carried into this round
        bytes32 seed;
    }

    /// One holder's claim: tickets [previous entry's end, end).
    struct Entry {
        address holder;
        uint96 end;
    }

    uint256 public constant BLOCKHASH_WINDOW = 256;
    uint256 public constant MAX_TIERS = 5;
    uint256 internal constant BPS = 10_000;

    IBalanceHistory public immutable token;
    IERC20 public immutable prizeToken;
    uint256 public immutable start;
    uint256 public immutable roundLength;
    /// Token base units per ticket.
    uint256 public immutable ticketUnit;
    /// Upper bound on one holder's tickets per round, so large holders cannot crowd out the rest.
    uint256 public immutable maxTicketsPerHolder;
    uint16[] internal _tierBps;

    /// The next secret must hash to this value; each draw replaces it with the revealed secret.
    bytes32 public seedCommitment;
    /// The oldest round that is not settled yet (drawn, empty or voided).
    uint256 public nextRound;

    mapping(uint256 round => Round) internal _rounds;
    mapping(uint256 round => Entry[]) internal _entries;
    mapping(uint256 round => mapping(address holder => uint256)) public ticketsOf;
    mapping(uint256 round => mapping(address holder => uint256)) public prizeOwed;
    mapping(uint256 round => address[]) internal _winners;
    mapping(uint256 round => uint256[]) internal _winningTickets;

    event TicketsClaimed(uint256 indexed round, address indexed holder, uint256 firstTicket, uint256 count);
    event RoundFunded(uint256 indexed round, address indexed funder, uint256 amount);
    event RoundClosed(uint256 indexed round, uint256 totalTickets, uint256 targetBlock);
    event RoundDrawn(uint256 indexed round, bytes32 secret, bytes32 blockHash, bytes32 seed);
    event WinnerDrawn(
        uint256 indexed round, uint256 indexed tier, address indexed winner, uint256 ticket, uint256 prize
    );
    event RoundVoided(uint256 indexed round);
    event PoolCarriedOver(uint256 indexed fromRound, uint256 indexed toRound, uint256 amount);
    event PrizeClaimed(uint256 indexed round, address indexed winner, uint256 amount);
    event CommitmentRotated(bytes32 commitment);

    error InvalidConfig();
    error NotStarted();
    error AlreadyClaimed(uint256 round);
    error NoTickets(uint256 round);
    error RoundAlreadyEnded(uint256 round);
    error RoundNotEnded(uint256 round);
    error NothingToClose();
    error NothingToDraw();
    error TooEarly(uint256 targetBlock);
    error BlockhashExpired(uint256 targetBlock);
    error StillDrawable(uint256 targetBlock);
    error WrongSecret();
    error NothingToCollect();
    error DrawPending();
    error ZeroAmount();

    constructor(
        IBalanceHistory token_,
        IERC20 prizeToken_,
        uint256 start_,
        uint256 roundLength_,
        uint256 ticketUnit_,
        uint256 maxTicketsPerHolder_,
        uint16[] memory tierBps_,
        bytes32 seedCommitment_,
        address owner_
    ) Ownable(owner_) {
        if (
            address(token_) == address(0) || address(prizeToken_) == address(0) || start_ == 0
                || roundLength_ == 0 || ticketUnit_ == 0 || maxTicketsPerHolder_ == 0
                || seedCommitment_ == bytes32(0) || tierBps_.length == 0 || tierBps_.length > MAX_TIERS
        ) revert InvalidConfig();
        uint256 sum = 0;
        for (uint256 i; i < tierBps_.length; ++i) {
            // forge-lint: disable-next-line(require-revert-in-loop)
            if (tierBps_[i] == 0) revert InvalidConfig();
            sum += tierBps_[i];
        }
        if (sum != BPS) revert InvalidConfig();

        token = token_;
        prizeToken = prizeToken_;
        start = start_;
        roundLength = roundLength_;
        ticketUnit = ticketUnit_;
        maxTicketsPerHolder = maxTicketsPerHolder_;
        _tierBps = tierBps_;
        seedCommitment = seedCommitment_;
    }

    // ───────────────────────────── holders ─────────────────────────────

    /// @notice Claims the caller's tickets for the current round.
    function claimTickets() external returns (uint256 count) {
        uint256 r = currentRound();
        if (ticketsOf[r][msg.sender] != 0) revert AlreadyClaimed(r);
        count = eligibleTickets(r, msg.sender);
        if (count == 0) revert NoTickets(r);

        Round storage round = _rounds[r];
        uint256 first = round.totalTickets;
        uint96 end = SafeCast.toUint96(first + count);
        round.totalTickets = end;
        _entries[r].push(Entry(msg.sender, end));
        ticketsOf[r][msg.sender] = count;
        emit TicketsClaimed(r, msg.sender, first, count);
    }

    /// @notice Pays out the caller's prizes from the given drawn rounds.
    function claimPrizes(uint256[] calldata rounds) external returns (uint256 total) {
        for (uint256 i; i < rounds.length; ++i) {
            uint256 amount = prizeOwed[rounds[i]][msg.sender];
            if (amount == 0) continue;
            prizeOwed[rounds[i]][msg.sender] = 0;
            total += amount;
            emit PrizeClaimed(rounds[i], msg.sender, amount);
        }
        if (total == 0) revert NothingToCollect();
        prizeToken.safeTransfer(msg.sender, total);
    }

    // ───────────────────────────── funding ─────────────────────────────

    /// @notice Adds prize tokens to the pool of the current or a future round. Anyone can fund.
    function fund(uint256 r, uint256 amount) external {
        if (amount == 0) revert ZeroAmount();
        if (block.timestamp >= start && r < currentRound()) revert RoundAlreadyEnded(r);
        _rounds[r].pool += amount;
        prizeToken.safeTransferFrom(msg.sender, address(this), amount);
        emit RoundFunded(r, msg.sender, amount);
    }

    // ───────────────────────────── drawing ─────────────────────────────

    /// @notice Ends ticket sales for the oldest unsettled round once its time is up, and fixes
    /// the block whose hash will seed the draw. A round without tickets carries its pool over.
    /// Anyone can call this.
    function close() external {
        uint256 r = nextRound;
        Round storage round = _rounds[r];
        if (round.status != Status.Open) revert NothingToClose();
        if (block.timestamp < roundEnd(r)) revert RoundNotEnded(r);

        if (round.totalTickets == 0) {
            round.status = Status.Empty;
            nextRound = r + 1;
            emit RoundClosed(r, 0, 0);
            _carryOver(r, round.pool);
            return;
        }
        uint256 target = block.number + 1;
        round.status = Status.Closed;
        round.targetBlock = SafeCast.toUint64(target);
        emit RoundClosed(r, round.totalTickets, target);
    }

    /// @notice Draws the closed round by revealing the next secret of the operator's hash chain.
    /// Whoever knows the secret can call it; the secret is checked against the commitment.
    function draw(bytes32 secret) external {
        uint256 r = nextRound;
        Round storage round = _rounds[r];
        if (round.status != Status.Closed) revert NothingToDraw();
        uint256 target = round.targetBlock;
        if (block.number <= target) revert TooEarly(target);
        bytes32 blockHash = blockhash(target);
        if (blockHash == bytes32(0)) revert BlockhashExpired(target);
        if (keccak256(abi.encodePacked(secret)) != seedCommitment) revert WrongSecret();

        seedCommitment = secret;
        bytes32 seed = drawSeed(secret, blockHash, r);
        round.seed = seed;
        round.status = Status.Drawn;
        nextRound = r + 1;
        emit RoundDrawn(r, secret, blockHash, seed);

        uint256 total = round.totalTickets;
        uint256 pool = round.pool;
        uint256 paid = 0;
        uint256 tiers = _tierBps.length;
        for (uint256 tier; tier < tiers; ++tier) {
            uint256 prize = tier == tiers - 1 ? pool - paid : pool * _tierBps[tier] / BPS;
            paid += prize;
            uint256 ticket = winningTicket(seed, tier, total);
            address winner = holderOfTicket(r, ticket);
            prizeOwed[r][winner] += prize;
            _winners[r].push(winner);
            _winningTickets[r].push(ticket);
            emit WinnerDrawn(r, tier, winner, ticket, prize);
        }
    }

    /// @notice Voids a closed round that was not drawn while its target block hash was still
    /// readable, and carries its pool over. Anyone can call this.
    function voidRound() external {
        uint256 r = nextRound;
        Round storage round = _rounds[r];
        if (round.status != Status.Closed) revert NothingToDraw();
        uint256 target = round.targetBlock;
        if (block.number <= target + BLOCKHASH_WINDOW) revert StillDrawable(target);

        round.status = Status.Voided;
        nextRound = r + 1;
        emit RoundVoided(r);
        _carryOver(r, round.pool);
    }

    /// @notice Starts a new hash chain, for when the current one runs out. Not allowed while a
    /// round waits for its draw, when the target block hash may already be known.
    function rotateCommitment(bytes32 commitment) external onlyOwner {
        if (commitment == bytes32(0)) revert InvalidConfig();
        if (_rounds[nextRound].status == Status.Closed) revert DrawPending();
        seedCommitment = commitment;
        emit CommitmentRotated(commitment);
    }

    // ───────────────────────────── views ─────────────────────────────

    function currentRound() public view returns (uint256) {
        if (block.timestamp < start) revert NotStarted();
        return (block.timestamp - start) / roundLength;
    }

    function roundStart(uint256 r) public view returns (uint256) {
        return start + r * roundLength;
    }

    function roundEnd(uint256 r) public view returns (uint256) {
        return start + (r + 1) * roundLength;
    }

    /// @notice The moment whose balances count for round `r`: the last second before it began.
    function snapshotTime(uint256 r) public view returns (uint256) {
        return roundStart(r) - 1;
    }

    /// @notice Tickets `holder` can claim in round `r`, whether or not already claimed.
    function eligibleTickets(uint256 r, address holder) public view returns (uint256) {
        uint256 count = token.balanceOfAt(holder, snapshotTime(r)) / ticketUnit;
        return count > maxTicketsPerHolder ? maxTicketsPerHolder : count;
    }

    function getRound(uint256 r) external view returns (Round memory) {
        return _rounds[r];
    }

    function tierBps() external view returns (uint16[] memory) {
        return _tierBps;
    }

    function entryCount(uint256 r) external view returns (uint256) {
        return _entries[r].length;
    }

    function entries(uint256 r, uint256 offset, uint256 limit) external view returns (Entry[] memory page) {
        Entry[] storage all = _entries[r];
        uint256 end = offset + limit > all.length ? all.length : offset + limit;
        if (offset >= end) return page;
        page = new Entry[](end - offset);
        for (uint256 i = offset; i < end; ++i) {
            page[i - offset] = all[i];
        }
    }

    function winners(uint256 r) external view returns (address[] memory holders, uint256[] memory tickets) {
        return (_winners[r], _winningTickets[r]);
    }

    /// @notice The holder of ticket number `ticket` (0-based) in round `r`.
    function holderOfTicket(uint256 r, uint256 ticket) public view returns (address) {
        Entry[] storage all = _entries[r];
        // First entry whose end is beyond the ticket.
        uint256 low = 0;
        uint256 high = all.length;
        while (low < high) {
            uint256 mid = (low + high) / 2;
            if (all[mid].end > ticket) high = mid;
            else low = mid + 1;
        }
        return all[low].holder;
    }

    function drawSeed(bytes32 secret, bytes32 blockHash, uint256 r) public pure returns (bytes32) {
        return keccak256(abi.encode(secret, blockHash, r));
    }

    function winningTicket(bytes32 seed, uint256 tier, uint256 totalTickets) public pure returns (uint256) {
        return uint256(keccak256(abi.encode(seed, tier))) % totalTickets;
    }

    // ───────────────────────────── internal ─────────────────────────────

    /// Moves a settled round's unpaid pool into the round now taking tickets.
    function _carryOver(uint256 from, uint256 amount) internal {
        if (amount == 0) return;
        uint256 to = currentRound();
        _rounds[to].pool += amount;
        emit PoolCarriedOver(from, to, amount);
    }
}

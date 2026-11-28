// SPDX-License-Identifier: MIT
pragma solidity 0.8.39;

import {Ownable} from "@openzeppelin/contracts/access/Ownable.sol";
import {ERC20} from "@openzeppelin/contracts/token/ERC20/ERC20.sol";
import {SafeCast} from "@openzeppelin/contracts/utils/math/SafeCast.sol";
import {Checkpoints} from "@openzeppelin/contracts/utils/structs/Checkpoints.sol";

import {IBalanceHistory} from "./IBalanceHistory.sol";

/// @notice The token whose holders get lottery tickets. It records every balance change, keyed
/// by block timestamp, so the lottery can read balances at a past moment: tokens moved after a
/// round's snapshot cannot be counted twice.
contract HoldToken is ERC20, Ownable, IBalanceHistory {
    using Checkpoints for Checkpoints.Trace208;

    error FutureLookup(uint256 timepoint, uint48 now_);

    mapping(address account => Checkpoints.Trace208) private _history;

    constructor(address owner_) ERC20("Holder Token", "HOLD") Ownable(owner_) {}

    function mint(address to, uint256 amount) external onlyOwner {
        _mint(to, amount);
    }

    function balanceOfAt(address account, uint256 timepoint) external view returns (uint256) {
        uint48 now_ = SafeCast.toUint48(block.timestamp);
        // The current second is still open: later transactions in it could change the answer.
        if (timepoint >= now_) revert FutureLookup(timepoint, now_);
        return _history[account].upperLookupRecent(SafeCast.toUint48(timepoint));
    }

    function _update(address from, address to, uint256 value) internal override {
        super._update(from, to, value);
        uint48 now_ = SafeCast.toUint48(block.timestamp);
        if (from != address(0)) _history[from].push(now_, SafeCast.toUint208(balanceOf(from)));
        if (to != address(0)) _history[to].push(now_, SafeCast.toUint208(balanceOf(to)));
    }
}

// SPDX-License-Identifier: MIT
pragma solidity 0.8.39;

/// @notice A token that can tell what an account held at a past moment.
/// @dev Any ERC20Votes token can be adapted with `getPastVotes` (votes follow delegation,
/// not balances, so the adapter would require self-delegation).
interface IBalanceHistory {
    /// @return The balance of `account` at the end of second `timepoint`, which must be in the past.
    function balanceOfAt(address account, uint256 timepoint) external view returns (uint256);
}

// SPDX-License-Identifier: MIT
pragma solidity 0.8.39;

import {Script, console} from "forge-std/Script.sol";

import {DemoDollar} from "../src/DemoDollar.sol";
import {HoldToken} from "../src/HoldToken.sol";
import {HolderLottery} from "../src/HolderLottery.sol";
import {IBalanceHistory} from "../src/IBalanceHistory.sol";

/// @notice Deploys the token, a demo prize stablecoin and the lottery to a local Anvil chain,
/// hands out tokens to the demo players, funds a year of weekly prizes, and writes the
/// addresses to deployments/local.json.
///
///     DRAW_SEED=0x… forge script script/DeployLocal.s.sol --rpc-url http://localhost:8545 --broadcast \
///         --mnemonics "test test test test test test test test test test test junk" --mnemonic-indexes 0
///
/// DRAW_SEED is the first link of the operator's hash chain; the lottery is committed to the
/// last one. The keeper derives the same chain from the same seed and reveals it backwards.
contract DeployLocal is Script {
    string internal constant MNEMONIC = "test test test test test test test test test test test junk";
    uint256 internal constant CHAIN_LENGTH = 1040; // twenty years of weekly draws
    uint256 internal constant WEEK = 7 days;
    uint256 internal constant WEEKLY_PRIZE = 1_000e6;
    uint256 internal constant FUNDED_ROUNDS = 52;

    function run() external {
        bytes32 link = vm.envBytes32("DRAW_SEED");
        for (uint256 i; i < CHAIN_LENGTH; ++i) {
            link = keccak256(abi.encodePacked(link));
        }

        // Draws happen on Saturdays at 13:00 UTC (20:00 in Jakarta). 1970-01-01 was a Thursday.
        uint256 anchor = 2 days + 13 hours;
        uint256 start = block.timestamp + WEEK - ((block.timestamp - anchor) % WEEK);

        // Anvil account 9 is the visitor; 2-8 are other players. Balances in whole HOLD.
        uint256[8] memory holdings = [uint256(90_000), 18_000, 7_500, 4_200, 2_000, 900, 300, 2_500];

        vm.startBroadcast();
        address owner = msg.sender;
        HoldToken hold = new HoldToken(owner);
        DemoDollar dusd = new DemoDollar();
        uint16[] memory tiers = new uint16[](3);
        tiers[0] = 5000;
        tiers[1] = 3000;
        tiers[2] = 2000;
        HolderLottery lottery = new HolderLottery(
            IBalanceHistory(address(hold)), dusd, start, WEEK, 100e18, 250, tiers, link, owner
        );
        for (uint32 i; i < holdings.length; ++i) {
            hold.mint(vm.addr(vm.deriveKey(MNEMONIC, i + 2)), holdings[i] * 1e18);
        }
        dusd.mint(owner, WEEKLY_PRIZE * FUNDED_ROUNDS);
        dusd.approve(address(lottery), type(uint256).max);
        for (uint256 r; r < FUNDED_ROUNDS; ++r) {
            lottery.fund(r, WEEKLY_PRIZE);
        }
        vm.stopBroadcast();

        string memory json = "deployment";
        vm.serializeUint(json, "chainId", block.chainid);
        vm.serializeUint(json, "deployBlock", block.number);
        vm.serializeAddress(json, "holdToken", address(hold));
        vm.serializeAddress(json, "prizeToken", address(dusd));
        vm.serializeBytes32(json, "initialCommitment", link);
        string memory out = vm.serializeAddress(json, "lottery", address(lottery));
        vm.writeJson(out, "../deployments/local.json");
        console.log("HoldToken    ", address(hold));
        console.log("DemoDollar   ", address(dusd));
        console.log("HolderLottery", address(lottery));
        console.log("first round starts", start);
    }
}

#!/bin/sh
# Deploys the contracts unless the recorded deployment still exists on the chain.
set -eu
RPC="${RPC_URL:-http://anvil:8545}"
OUT=/app/deployments/local.json
SEED_FILE=/app/deployments/draw-seed
MNEMONIC="test test test test test test test test test test test junk"  # Anvil's public dev mnemonic

if [ -f "$OUT" ]; then
  lottery=$(sed -n 's/.*"lottery": *"\(0x[0-9a-fA-F]*\)".*/\1/p' "$OUT")
  if [ -n "$lottery" ] && [ "$(cast code "$lottery" --rpc-url "$RPC")" != "0x" ]; then
    echo "contracts already deployed at $lottery"
    exit 0
  fi
fi

# The operator's secret: a fresh random seed per chain. Only the keeper reads it back; the
# lottery only ever sees its hash chain's last link.
DRAW_SEED="0x$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')"
printf '%s\n' "$DRAW_SEED" > "$SEED_FILE"
export DRAW_SEED

cd /app/contracts
forge script script/DeployLocal.s.sol --rpc-url "$RPC" --broadcast --slow --mnemonics "$MNEMONIC" --mnemonic-indexes 0

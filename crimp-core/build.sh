#!/usr/bin/env sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
MANIFEST="$ROOT/crimp-core/Cargo.toml"
WASM="$ROOT/crimp-core/target/wasm32-unknown-unknown/release/crimp_core.wasm"
OUT="$ROOT/crimp-pdf/wasm"

command -v cargo >/dev/null 2>&1 || { echo "cargo is required" >&2; exit 1; }
command -v wasm-bindgen >/dev/null 2>&1 || {
  echo "wasm-bindgen CLI 0.2.130 is required (cargo install wasm-bindgen-cli --version 0.2.130 --locked)" >&2
  exit 1
}
WASM_BINDGEN_VERSION=$(wasm-bindgen --version | awk '{print $2}')
if [ "$WASM_BINDGEN_VERSION" != "0.2.130" ]; then
  echo "wasm-bindgen CLI 0.2.130 is required; found $WASM_BINDGEN_VERSION" >&2
  echo "Install the matching CLI with: cargo install wasm-bindgen-cli --version 0.2.130 --locked" >&2
  exit 1
fi

cargo check --locked --manifest-path "$MANIFEST"
cargo build --locked --manifest-path "$MANIFEST" --target wasm32-unknown-unknown --release
mkdir -p "$OUT"
wasm-bindgen "$WASM" --target web --out-dir "$OUT" --out-name crimp_core

if command -v wasm-opt >/dev/null 2>&1; then
  wasm-opt -Oz "$OUT/crimp_core_bg.wasm" -o "$OUT/crimp_core_bg.optimized.wasm"
  mv "$OUT/crimp_core_bg.optimized.wasm" "$OUT/crimp_core_bg.wasm"
fi

WASM_BYTES=$(wc -c < "$OUT/crimp_core_bg.wasm" | tr -d ' ')
echo "Wasm size: ${WASM_BYTES} bytes"
if command -v gzip >/dev/null 2>&1; then
  GZIP_BYTES=$(gzip -n -9 -c "$OUT/crimp_core_bg.wasm" | wc -c | tr -d ' ')
  echo "Gzip size (-9): ${GZIP_BYTES} bytes"
fi

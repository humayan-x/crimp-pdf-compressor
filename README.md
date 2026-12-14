# Crimp - PDF Compression

Crimp is a WordPress PDF compressor whose Rust engine runs locally in the administrator's browser through WebAssembly. PDFs are processed in a lazy-loaded Web Worker with zero cloud uploads, zero API keys, zero server CPU/PHP memory load, and zero telemetry.

## Features

- **100% Local Browser Processing**: Runs `crimp-core` compiled to WebAssembly (`wasm32-unknown-unknown`) in `crimp-worker.js`.
- **Auto-Compress on Upload**: Intercepts PDFs before upload in both the Classic Media Library (`Plupload`) and Block Editor (`@wordpress/media-utils`), and records `_crimp_stats` on upload.
- **Selective Bulk & Single-File Optimization**: Select specific PDFs or all PDFs on a page under **Media -> Crimp PDF**, or optimize individual files from **Media -> Library** and the attachment details modal.
- **Safe & Reversible**: Keeps `.orig.pdf` backups beside optimized files (enabled by default) with one-click **Restore** (`POST /wp-json/crimp/v1/restore/{id}`).
- **Protection & Size Guards**: Automatically skips encrypted or digitally signed PDFs, preserves text and vector paths, and only replaces files when savings exceed 5%.
- **Three Presets**:
  - `Light` (2200 px / Q82)
  - `Balanced` (1600 px / Q72, default)
  - `Strong` (1200 px / Q60)

## Repository layout

- `crimp-core/` - Rust compression engine and its public API contract.
- `crimp-pdf/` - WordPress plugin wrapper, assets, and compiled WebAssembly module.
- `dist/` - Packaged WordPress plugin archive (`dist/crimp-pdf.zip`).

## Build prerequisites

- Rust and Cargo (`rustc 1.98.0`, `cargo 1.98.0`).
- Rust target `wasm32-unknown-unknown` (`rustup target add wasm32-unknown-unknown`).
- `wasm-bindgen` CLI matching the locked `wasm-bindgen` crate version (`0.2.130`):
  `cargo install wasm-bindgen-cli --version 0.2.130 --locked`.
- Optional: Binaryen's `wasm-opt` for a final `-Oz` optimization pass.

## Build & package commands

Run from the repository root:

```sh
# Run Rust unit tests
cargo test --manifest-path crimp-core/Cargo.toml

# Build the WebAssembly module and JS glue into crimp-pdf/wasm/
./crimp-core/build.sh

# Package the installable WordPress plugin zip
zip -r dist/crimp-pdf.zip crimp-pdf -x '*/.*'
```

`Cargo.lock` is committed and `./crimp-core/build.sh` uses `--locked` so dependency resolution stays reproducible.

## Build contract

The canonical result statuses are `Compressed`, `AlreadyOptimal`, `SkippedProtected`, and `Failed`. Their Rust source of truth is `crimp-core/src/lib.rs` (`Preset::parameters`).

The release profile uses size optimization (`opt-level = "z"`), LTO, one codegen unit, aborting panics, and symbol stripping. `lopdf`'s `wasm_js` feature enables the browser `Crypto.getRandomValues` backend required by `getrandom`, so this build targets JavaScript hosts such as the browser Web Worker.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) and [crimp-pdf/LICENSE](crimp-pdf/LICENSE).

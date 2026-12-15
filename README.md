# Crimp - PDF Compression

Crimp is a WordPress PDF compressor. Its Rust engine runs inside the admin browser using WebAssembly. PDFs are processed in a Web Worker with no cloud uploads, no API keys, no server CPU load, and no tracking.

## Features

- **Runs in Your Browser**: Runs `crimp-core` compiled to WebAssembly (`wasm32-unknown-unknown`) inside `crimp-worker.js`.
- **Auto-Compress on Upload**: Compresses PDFs before upload in both the Classic Media Library (`Plupload`) and Block Editor (`@wordpress/media-utils`). Skips files under `min_size_kb` and saves `_crimp_stats` on upload.
- **Bulk and Single-File Tools**: **Media -> Crimp PDF** shows only unoptimized PDFs at or above `min_size_kb`. You can also compress single files from **Media -> Library** and the attachment modal.
- **Safe Backup and Restore**: Keeps `.orig.pdf` backups beside compressed files by default. Click **Restore** in **Media -> Library** or the attachment modal to bring back the original (`POST /wp-json/crimp/v1/restore/{id}`).
- **Protection and Size Checks**: Ignores encrypted or digitally signed PDFs untouched (showing a `Protected PDF, ignored` notice), ignores files under `min_size_kb` across upload and manual runs, keeps text and vector paths intact, and replaces files only when savings exceed 5%.
- **Three Presets**:
  - `Light` (2200 px / Q82)
  - `Balanced` (1600 px / Q72, default)
  - `Strong` (1200 px / Q60)

## Repository Layout

- `crimp-core/`: Rust compression engine and its public API.
- `crimp-pdf/`: WordPress plugin files, JS/CSS assets, and compiled WebAssembly module.
- `dist/`: Packaged WordPress plugin zip (`dist/crimp-pdf.zip`).

## Build Prerequisites

- Rust and Cargo (`rustc 1.98.0`, `cargo 1.98.0`).
- Rust target `wasm32-unknown-unknown` (`rustup target add wasm32-unknown-unknown`).
- `wasm-bindgen` CLI matching the locked `wasm-bindgen` crate version (`0.2.130`):
  `cargo install wasm-bindgen-cli --version 0.2.130 --locked`
- Optional: Binaryen's `wasm-opt` for a final `-Oz` size pass.

## Build and Package Commands

Run from the repository root:

```sh
# Run Rust unit tests
cargo test --manifest-path crimp-core/Cargo.toml

# Build the WebAssembly module and JS glue into crimp-pdf/wasm/
./crimp-core/build.sh

# Package the installable WordPress plugin zip
zip -r dist/crimp-pdf.zip crimp-pdf -x '*/.*'
```

`Cargo.lock` is committed and `./crimp-core/build.sh` uses `--locked` so builds stay reproducible.

## Build Contract

The result statuses are `Compressed`, `AlreadyOptimal`, `SkippedProtected`, and `Failed`. Their Rust source of truth is `crimp-core/src/lib.rs` (`Preset::parameters`).

The release profile uses size optimization (`opt-level = "z"`), LTO, one codegen unit, aborting panics, and symbol stripping. `lopdf`'s `wasm_js` feature enables the browser `Crypto.getRandomValues` backend required by `getrandom`, so this build targets browser Web Workers.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) and [crimp-pdf/LICENSE](crimp-pdf/LICENSE).

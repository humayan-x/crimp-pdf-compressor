=== Crimp - PDF Compression ===
Contributors: humayanx
Tags: pdf, pdf compression, media library, webassembly, optimize
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Client-side PDF compressor for the WordPress Media Library powered by Rust and WebAssembly. Zero cloud uploads, zero API keys, and zero server load.

== Description ==

Crimp is a free, unlimited, client-side PDF compressor for the WordPress Media Library powered by a lightweight Rust-to-WebAssembly engine. All compression runs locally inside the administrator's browser via a lazy-loaded Web Worker, meaning zero cloud uploads, zero API keys, zero monthly credit limits, zero server CPU or PHP memory usage, and zero telemetry.

= Key Features =

* **100% Local Browser Processing**: PDFs are compressed directly in your browser using WebAssembly and never leave your server for external processing.
* **Zero Server Load or Timeouts**: Works reliably on shared hosting without Ghostscript, Imagick, or PHP memory limit errors.
* **Auto-Compress on Upload**: Automatically optimizes PDFs before upload in both the Classic Media Library and the Block Editor, and records savings right away.
* **Selective Bulk & Single-File Optimization**: Select specific PDFs or all PDFs on a page from **Media -> Crimp PDF**, or optimize individual files from **Media -> Library** and the attachment details modal.
* **Safe & Reversible**: Keeps an original `.orig.pdf` backup beside optimized files (enabled by default) with one-click **Restore**.
* **Protects Signed & Encrypted PDFs**: Automatically detects and skips encrypted or digitally signed PDFs so signatures and permissions remain intact.
* **Lossless Text & Vector Preservation**: Never rasterizes pages. Text, fonts, vector paths, links, and bookmarks stay sharp and searchable.
* **Three Compression Presets**: Choose Light (2200px / Q82), Balanced (1600px / Q72), or Strong (1200px / Q60), plus optional metadata and thumbnail stripping.

== Installation ==

1. Upload the `crimp-pdf` folder to `/wp-content/plugins/`, or upload `crimp-pdf.zip` via **Plugins -> Add New -> Upload Plugin**.
2. Activate Crimp from the **Plugins** screen.
3. Configure presets and options under **Media -> Crimp PDF**.

== Frequently Asked Questions ==

= Do my PDFs get uploaded to an external server? =
No. All PDF parsing, image resampling, and stream compression run locally in your browser using WebAssembly.

= Does it require Ghostscript or server-side PHP extensions? =
No. Compression runs client-side in a Web Worker, so it works on any standard WordPress host without extra server binaries.

= What happens to encrypted or digitally signed PDFs? =
Crimp inspects each PDF first and automatically skips encrypted or signed files untouched.

= Can I restore an original PDF after compressing it? =
Yes. When "Keep original backup" is enabled (on by default), click **Restore** next to any optimized PDF in **Media -> Crimp PDF** or **Media -> Library** to restore the original file.

== Source Code & Build Instructions ==

The complete human-readable Rust source code for the WebAssembly engine (`crimp-core/`) is publicly available at [https://github.com/humayan-x/crimp-pdf-compressor](https://github.com/humayan-x/crimp-pdf-compressor).

= What `wasm/crimp_core_bg.wasm` Does =

`crimp_core_bg.wasm` is the compiled Rust-to-WebAssembly PDF compression engine, loaded exclusively inside the browser Web Worker (`assets/crimp-worker.js`). Given raw PDF bytes in memory, it:

1. Inspects the PDF for encryption or digital signatures and skips protected files untouched.
2. Parses the PDF structure (`lopdf`), deduplicates identical image XObjects, and optionally strips `Metadata`, `PieceInfo`, and page `Thumb` entries while leaving text, fonts, vectors, links, and bookmarks intact.
3. Decodes, downsamples, and recompresses oversized embedded images (`zune-jpeg`, `fast_image_resize`, `jpeg-encoder`, `miniz_oxide`) using the selected preset (`Light`, `Balanced`, or `Strong`), losslessly re-deflates eligible `FlateDecode` streams, and prunes unreferenced objects.
4. Re-serializes and validates the PDF bytes in memory and returns them to the browser only if the output saves more than 5% of the original size.

It runs completely sandboxed in browser memory and makes zero network requests, zero external API calls, and zero telemetry transmissions.

= Build Instructions =

Requirements: Rust/Cargo, the `wasm32-unknown-unknown` target, `wasm-bindgen-cli` 0.2.130, and optionally Binaryen's `wasm-opt`.

From the repository root, run:

1. `cargo check --locked --manifest-path crimp-core/Cargo.toml`
2. `cargo build --locked --manifest-path crimp-core/Cargo.toml --target wasm32-unknown-unknown --release`
3. `wasm-bindgen crimp-core/target/wasm32-unknown-unknown/release/crimp_core.wasm --target web --out-dir crimp-pdf/wasm --out-name crimp_core`
4. Optionally optimize: `wasm-opt -Oz crimp-pdf/wasm/crimp_core_bg.wasm -o crimp-pdf/wasm/crimp_core_bg.optimized.wasm`, then replace `crimp_core_bg.wasm` with the optimized file.

The same commands are provided by `./crimp-core/build.sh`. Dependency versions are locked in `crimp-core/Cargo.lock`.

== Changelog ==

= 1.0.0 =
* Improved real-world PDF image compression (`/ICCBased`, `/SMask`, `FlateDecode` PNG predictors, and optional `/Type /XObject`).
* Fixed Plupload and Block Editor upload interception and added upload-time `_crimp_stats` tracking.
* Added one-click **Restore** from `.orig.pdf` backups and Media Library savings display.
* Added selective bulk checkboxes, enabled backups by default, and upgraded the **Media -> Crimp PDF** admin UI.

== License ==

GPL-2.0-or-later. The full license text is included in `LICENSE`.

=== Crimp ===
Contributors: humayanx
Tags: pdf, pdf compression, media library, webassembly, optimize
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compress PDF files in your browser with Rust and WebAssembly. No cloud uploads, no API keys, and no server load.

== Description ==

Crimp is a free PDF compressor for the WordPress Media Library. It runs inside your browser using a small Rust and WebAssembly engine.

Compression happens in a browser Web Worker. Your PDFs are never sent to an external server. There are no API keys, no monthly limits, no extra PHP memory use, and no tracking.

= Key Features =

* **Runs in Your Browser**: PDFs are compressed in your browser with WebAssembly. Nothing is sent to an external API.
* **No Server Load**: Works on shared hosting. You do not need Ghostscript, Imagick, or extra PHP memory.
* **Auto-Compress on Upload**: Compresses new PDFs before upload in both the Classic Media Library and the Block Editor. Skips PDFs under your set KB limit and saves compression stats right away.
* **Bulk and Single-File Tools**: **Media -> Crimp PDF** lists unoptimized PDFs at or above your set KB limit. You can also compress single files from **Media -> Library** or the attachment modal.
* **Safe Backup and Restore**: Saves a `.orig.pdf` backup file by default. Click **Restore** anytime in **Media -> Library** or the attachment modal to bring back the original PDF.
* **Protects Signed and Encrypted PDFs**: Checks each PDF first. Encrypted or digitally signed files are ignored untouched and show a "Protected PDF, ignored" notice.
* **Keeps Text and Vectors Sharp**: Never turns pages into flat images. Text, fonts, vector graphics, links, and bookmarks stay intact.
* **Three Compression Presets**: Pick Light (2200px / Q82), Balanced (1600px / Q72), or Strong (1200px / Q60). You can also strip metadata and page thumbnails.

== Installation ==

1. Upload the `crimp` folder to `/wp-content/plugins/`, or upload `crimp.zip` under **Plugins -> Add New -> Upload Plugin**.
2. Activate Crimp from the **Plugins** screen.
3. Open **Media -> Crimp PDF** to pick a preset and manage your PDFs.

== Frequently Asked Questions ==

= Do my PDFs get uploaded to an external server? =
No. All PDF parsing, image resizing, and stream compression happen in your browser using WebAssembly.

= Does it need Ghostscript or extra PHP extensions? =
No. Compression runs in a browser Web Worker, so it works on standard WordPress hosting.

= What happens to encrypted or digitally signed PDFs? =
Crimp checks each PDF before changing it. Encrypted or signed PDFs are ignored untouched and show a "Protected PDF, ignored" notice.

= Can I restore an original PDF after compressing it? =
Yes. Keep "Keep original backup" turned on (it is on by default). Then click **Restore** next to any compressed PDF in **Media -> Library** or the attachment details modal.

== Source Code & Build Instructions ==

The full Rust source code for the WebAssembly engine (`crimp-core/`) is public on GitHub: [https://github.com/humayan-x/crimp-pdf-compressor](https://github.com/humayan-x/crimp-pdf-compressor).

= What `wasm/crimp_core_bg.wasm` Does =

`crimp_core_bg.wasm` is the compiled Rust PDF engine. It runs only inside the browser Web Worker (`assets/crimp-worker.js`). When given PDF bytes in memory, it does these steps:

1. Checks for encryption or digital signatures. Protected PDFs are skipped untouched.
2. Reads the PDF structure (`lopdf`) and removes duplicate image objects. If enabled, it strips `Metadata`, `PieceInfo`, and page `Thumb` entries. Text, fonts, vectors, links, and bookmarks stay intact.
3. Decodes, resizes, and recompresses large embedded images (`zune-jpeg`, `fast_image_resize`, `jpeg-encoder`, `miniz_oxide`) using your chosen preset (`Light`, `Balanced`, or `Strong`). It also recompresses eligible `FlateDecode` streams and removes unused objects.
4. Builds and checks the new PDF bytes in memory. It returns the new file only if it saves more than 5% of the original size.

It runs in browser memory only. It makes no network requests, no API calls, and no tracking calls.

= Build Instructions =

Requirements: Rust/Cargo, the `wasm32-unknown-unknown` target, `wasm-bindgen-cli` 0.2.130, and optionally Binaryen's `wasm-opt`.

From the repository root, run:

1. `cargo check --locked --manifest-path crimp-core/Cargo.toml`
2. `cargo build --locked --manifest-path crimp-core/Cargo.toml --target wasm32-unknown-unknown --release`
3. `wasm-bindgen crimp-core/target/wasm32-unknown-unknown/release/crimp_core.wasm --target web --out-dir crimp/wasm --out-name crimp_core`
4. Optional: `wasm-opt -Oz crimp/wasm/crimp_core_bg.wasm -o crimp/wasm/crimp_core_bg.optimized.wasm`, then replace `crimp_core_bg.wasm` with the optimized file.

You can also run `./crimp-core/build.sh`. Dependency versions are locked in `crimp-core/Cargo.lock`.

== Screenshots ==

1. Compression settings and bulk PDF queue on **Media -> Crimp PDF** before optimization.
2. After compression: 10 MB reduced to 304 KB (97% saved) with one-click **Restore**.
3. Media Library integration with status filtering, savings display, **Restore**, protected PDF notice, and small-file skipping.
4. Crimp active on the WordPress Plugins screen (v1.0.0).

== Changelog ==

= 1.0.0 =
* Initial release on WordPress.org.
* In-browser PDF compression using Rust and WebAssembly inside a Web Worker.
* Auto-compress on upload (Classic Media Library and Block Editor), bulk optimization, and single-file controls with `.orig.pdf` backup and one-click restore.
* Automatic protection checks to skip encrypted or digitally signed PDFs untouched.

== License ==

GPL-2.0-or-later. The full license text is in `LICENSE`.

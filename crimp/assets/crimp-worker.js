/* One worker handles one compression job at a time. Callers may terminate it
 * after each file (or after a batch) to release the Wasm linear memory. */

const wasmAssets = new URL("../wasm/", self.location.href);
const assetVersion = new URL(self.location.href).searchParams.get("ver");
let corePromise;
let busy = false;

function loadCore() {
  if (!corePromise) {
    corePromise = (async () => {
      const glueUrl = new URL("crimp_core.js", wasmAssets);
      const wasmUrl = new URL("crimp_core_bg.wasm", wasmAssets);
      if (assetVersion) {
        glueUrl.searchParams.set("ver", assetVersion);
        wasmUrl.searchParams.set("ver", assetVersion);
      }
      const [glue, response] = await Promise.all([
        import(glueUrl.href),
        fetch(wasmUrl.href, { credentials: "same-origin" }),
      ]);
      if (!response.ok) {
        throw new Error(`Could not load Crimp Wasm module (${response.status}).`);
      }

      // Passing an ArrayBuffer makes wasm-bindgen use WebAssembly.instantiate
      // directly; it does not depend on application/wasm MIME configuration.
      const wasmBytes = await response.arrayBuffer();
      await glue.default({ module_or_path: wasmBytes });
      if (typeof glue.compress_pdf !== "function") {
        throw new Error("Crimp Wasm bindings do not export compress_pdf.");
      }
      return glue;
    })();
  }
  return corePromise;
}

function sendError(id, code, message) {
  self.postMessage({
    type: "error",
    id,
    error: { code, message },
  });
}

function inputView(buffer) {
  if (buffer instanceof ArrayBuffer) return new Uint8Array(buffer);
  if (ArrayBuffer.isView(buffer) && buffer.BYTES_PER_ELEMENT === 1) {
    return new Uint8Array(buffer.buffer, buffer.byteOffset, buffer.byteLength);
  }
  throw new TypeError("The compression job must include PDF bytes.");
}

self.addEventListener("message", async (event) => {
  const message = event.data;
  if (!message || typeof message !== "object") return;
  if (message.type === "dispose") {
    corePromise = undefined;
    self.close();
    return;
  }
  if (message.type !== "compress") return;

  const { id, buffer, preset, maxPx, jpegQuality, stripMeta } = message;
  if (busy) {
    sendError(id, "worker_busy", "This worker is already processing a PDF.");
    return;
  }
  busy = true;
  let input;
  let result;
  try {
    input = inputView(buffer);
    if (
      typeof preset !== "string" &&
      (!Number.isInteger(maxPx) || !Number.isInteger(jpegQuality))
    ) {
      throw new TypeError("A valid compression preset is required.");
    }

    self.postMessage({ type: "progress", id, stage: "initializing" });
    const core = await loadCore();
    self.postMessage({ type: "progress", id, stage: "compressing" });
    result = typeof preset === "string"
      ? core.compress_pdf_preset(input, preset, Boolean(stripMeta))
      : core.compress_pdf(input, maxPx, jpegQuality, Boolean(stripMeta));

    const output = result.output;
    const outputBuffer = output.byteLength
      ? output.buffer.slice(output.byteOffset, output.byteOffset + output.byteLength)
      : new ArrayBuffer(0);
    const response = {
      type: "result",
      id,
      result: {
        status: result.status,
        detail: result.detail,
        inputBytes: result.inputBytes,
        outputBytes: result.outputBytes,
        error: result.error,
        output: outputBuffer,
      },
    };
    self.postMessage({ type: "progress", id, stage: "complete" });
    self.postMessage(response, [outputBuffer]);
  } catch (error) {
    const code = error instanceof TypeError ? "invalid_request" : "compression_error";
    sendError(id, code, error instanceof Error ? error.message : "Crimp could not process this PDF.");
  } finally {
    if (result && typeof result.free === "function") {
      result.free();
    }
    input = undefined;
    result = undefined;
    busy = false;
  }
});

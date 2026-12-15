/* tslint:disable */
/* eslint-disable */

/**
 * Structured result returned by the Rust and Wasm APIs.
 */
export class CompressResult {
    private constructor();
    free(): void;
    [Symbol.dispose](): void;
    /**
     * Stable explanation for an `already_optimal` result, if available.
     */
    readonly detail: string | undefined;
    /**
     * Stable error code, or `null` when the request did not fail.
     */
    readonly error: string | undefined;
    /**
     * Original input size in bytes.
     */
    readonly inputBytes: number;
    /**
     * Candidate output size in bytes.
     */
    readonly outputBytes: number;
    /**
     * Candidate bytes. Empty for protected, failed, or already-optimal input.
     */
    readonly output: Uint8Array;
    /**
     * Stable status name: `compressed`, `already_optimal`,
     * `skipped_protected`, or `failed`.
     */
    readonly status: string;
}

/**
 * Compress supported image and content streams without rasterizing pages.
 * Parameters must exactly match one of Crimp's documented presets.
 */
export function compress_pdf(bytes: Uint8Array | number[], max_px: number, jpeg_quality: number, strip_meta: boolean): CompressResult;

/**
 * Preset-oriented adapter for callers that should not duplicate numeric
 * preset parameters outside Rust.
 */
export function compress_pdf_preset(bytes: Uint8Array | number[], preset: string, strip_meta: boolean): CompressResult;

export type InitInput = RequestInfo | URL | Response | BufferSource | WebAssembly.Module;

export interface InitOutput {
    readonly memory: WebAssembly.Memory;
    readonly __wbg_compressresult_free: (a: number, b: number) => void;
    readonly compress_pdf: (a: number, b: number, c: number, d: number, e: number) => number;
    readonly compress_pdf_preset: (a: number, b: number, c: number, d: number, e: number) => number;
    readonly compressresult_detail: (a: number, b: number) => void;
    readonly compressresult_error: (a: number, b: number) => void;
    readonly compressresult_inputBytes: (a: number) => number;
    readonly compressresult_output: (a: number, b: number) => void;
    readonly compressresult_outputBytes: (a: number) => number;
    readonly compressresult_status: (a: number, b: number) => void;
    readonly __wbindgen_export: (a: number) => void;
    readonly __wbindgen_export2: () => number;
    readonly __wbindgen_externrefs: WebAssembly.Table;
    readonly __wbindgen_export3: (a: number, b: number) => number;
    readonly __wbindgen_export4: (a: number, b: number, c: number) => void;
    readonly __wbindgen_export5: (a: number, b: number, c: number, d: number) => number;
    readonly __wbindgen_add_to_stack_pointer: (a: number) => number;
    readonly __wbindgen_start: () => void;
}

export type SyncInitInput = BufferSource | WebAssembly.Module;

/**
 * Instantiates the given `module`, which can either be bytes or
 * a precompiled `WebAssembly.Module`.
 *
 * @param {{ module: SyncInitInput }} module - Passing `SyncInitInput` directly is deprecated.
 *
 * @returns {InitOutput}
 */
export function initSync(module: { module: SyncInitInput } | SyncInitInput): InitOutput;

/**
 * If `module_or_path` is {RequestInfo} or {URL}, makes a request and
 * for everything else, calls `WebAssembly.instantiate` directly.
 *
 * @param {{ module_or_path: InitInput | Promise<InitInput> }} module_or_path - Passing `InitInput` directly is deprecated.
 *
 * @returns {Promise<InitOutput>}
 */
export default function __wbg_init (module_or_path?: { module_or_path: InitInput | Promise<InitInput> } | InitInput | Promise<InitInput>): Promise<InitOutput>;

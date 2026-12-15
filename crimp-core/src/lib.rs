//! Public API contracts and Wasm entry point for Crimp's PDF engine.

pub(crate) mod image_compression;
mod pdf_cleanup;
mod pdf_images;
mod protection;

use lopdf::Document;
use wasm_bindgen::prelude::*;

/// Supported image dimension and JPEG quality settings.
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub struct PresetParameters {
    /// Maximum width or height of an embedded image after downsampling.
    pub max_px: u32,
    /// JPEG quality passed to the encoder (0–100).
    pub jpeg_quality: u8,
}

/// User-selectable compression strength.
#[derive(Clone, Copy, Debug, Default, Eq, PartialEq)]
pub enum Preset {
    /// Preserve more image detail: 2200 px / JPEG quality 82.
    Light,
    /// General-purpose setting: 1600 px / JPEG quality 72.
    #[default]
    Balanced,
    /// Favor smaller files: 1200 px / JPEG quality 60.
    Strong,
}

impl Preset {
    /// Return the canonical parameters for this preset.
    pub const fn parameters(self) -> PresetParameters {
        match self {
            Self::Light => PresetParameters {
                max_px: 2200,
                jpeg_quality: 82,
            },
            Self::Balanced => PresetParameters {
                max_px: 1600,
                jpeg_quality: 72,
            },
            Self::Strong => PresetParameters {
                max_px: 1200,
                jpeg_quality: 60,
            },
        }
    }

    /// Parse a stable preset identifier.
    pub fn from_str(value: &str) -> Option<Self> {
        match value {
            "light" => Some(Self::Light),
            "balanced" => Some(Self::Balanced),
            "strong" => Some(Self::Strong),
            _ => None,
        }
    }

    /// Stable identifier used by the plugin and Wasm boundary.
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Light => "light",
            Self::Balanced => "balanced",
            Self::Strong => "strong",
        }
    }

    fn from_parameters(max_px: u32, jpeg_quality: u8) -> Option<Self> {
        [Self::Light, Self::Balanced, Self::Strong]
            .into_iter()
            .find(|preset| {
                preset.parameters()
                    == PresetParameters {
                        max_px,
                        jpeg_quality,
                    }
            })
    }
}

/// Outcome of a compression request. Every result except `Compressed` must
/// leave the caller's original file untouched.
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub enum Status {
    /// The output passed the savings guard and can be considered for use.
    Compressed,
    /// No output met the minimum savings threshold.
    AlreadyOptimal,
    /// Encryption or a digital signature prevents safe rewriting.
    SkippedProtected,
    /// The input could not be parsed or the request was invalid.
    Failed,
}

impl Status {
    /// Stable status name for the JavaScript boundary.
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Compressed => "compressed",
            Self::AlreadyOptimal => "already_optimal",
            Self::SkippedProtected => "skipped_protected",
            Self::Failed => "failed",
        }
    }
}

/// Machine-readable reason for a failed request.
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub enum FailureReason {
    /// The supplied dimensions or quality do not match a supported preset.
    InvalidParameters,
    /// The input is not a parseable PDF.
    InvalidPdf,
    /// The candidate could not be serialized or validated safely.
    InvalidOutput,
}

/// Why a valid PDF was left unchanged after compression was attempted.
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
enum UnchangedReason {
    /// No supported PDF objects could be reduced or removed.
    NoSupportedChanges,
    /// A rewritten candidate did not pass the minimum savings guard.
    BelowSavingsThreshold,
}

impl UnchangedReason {
    const fn as_str(self) -> &'static str {
        match self {
            Self::NoSupportedChanges => "no_supported_changes",
            Self::BelowSavingsThreshold => "below_savings_threshold",
        }
    }
}

impl FailureReason {
    const fn as_str(self) -> &'static str {
        match self {
            Self::InvalidParameters => "invalid_parameters",
            Self::InvalidPdf => "invalid_pdf",
            Self::InvalidOutput => "invalid_output",
        }
    }
}

/// Structured result returned by the Rust and Wasm APIs.
#[wasm_bindgen]
pub struct CompressResult {
    status: Status,
    output: Vec<u8>,
    input_bytes: usize,
    output_bytes: usize,
    error: Option<FailureReason>,
    detail: Option<UnchangedReason>,
}

#[wasm_bindgen]
impl CompressResult {
    /// Stable status name: `compressed`, `already_optimal`,
    /// `skipped_protected`, or `failed`.
    #[wasm_bindgen(getter)]
    pub fn status(&self) -> String {
        self.status.as_str().to_owned()
    }

    /// Candidate bytes. Empty for protected, failed, or already-optimal input.
    #[wasm_bindgen(getter)]
    pub fn output(&self) -> Vec<u8> {
        self.output.clone()
    }

    /// Original input size in bytes.
    #[wasm_bindgen(getter, js_name = inputBytes)]
    pub fn input_bytes(&self) -> usize {
        self.input_bytes
    }

    /// Candidate output size in bytes.
    #[wasm_bindgen(getter, js_name = outputBytes)]
    pub fn output_bytes(&self) -> usize {
        self.output_bytes
    }

    /// Stable error code, or `null` when the request did not fail.
    #[wasm_bindgen(getter)]
    pub fn error(&self) -> Option<String> {
        self.error.map(|reason| reason.as_str().to_owned())
    }

    /// Stable explanation for an `already_optimal` result, if available.
    #[wasm_bindgen(getter)]
    pub fn detail(&self) -> Option<String> {
        self.detail.map(|reason| reason.as_str().to_owned())
    }
}

impl CompressResult {
    fn new(status: Status, input_bytes: usize, error: Option<FailureReason>) -> Self {
        Self {
            status,
            output: Vec::new(),
            input_bytes,
            output_bytes: 0,
            error,
            detail: None,
        }
    }

    fn unchanged(input_bytes: usize, detail: UnchangedReason) -> Self {
        Self {
            status: Status::AlreadyOptimal,
            output: Vec::new(),
            input_bytes,
            output_bytes: 0,
            error: None,
            detail: Some(detail),
        }
    }

    fn below_threshold(input_bytes: usize, candidate_bytes: usize) -> Self {
        Self {
            status: Status::AlreadyOptimal,
            output: Vec::new(),
            input_bytes,
            output_bytes: candidate_bytes,
            error: None,
            detail: Some(UnchangedReason::BelowSavingsThreshold),
        }
    }

    fn compressed(output: Vec<u8>, input_bytes: usize) -> Self {
        let output_bytes = output.len();
        Self {
            status: Status::Compressed,
            output,
            input_bytes,
            output_bytes,
            error: None,
            detail: None,
        }
    }

    /// Typed result status for Rust callers.
    pub const fn status_code(&self) -> Status {
        self.status
    }

    /// Candidate bytes for Rust callers; empty unless compression succeeds.
    pub fn candidate_bytes(&self) -> &[u8] {
        &self.output
    }

    /// Typed failure reason for Rust callers.
    pub const fn error_code(&self) -> Option<FailureReason> {
        self.error
    }
}

/// Compress supported image and content streams without rasterizing pages.
/// Parameters must exactly match one of Crimp's documented presets.
#[wasm_bindgen]
pub fn compress_pdf(
    bytes: &[u8],
    max_px: u32,
    jpeg_quality: u8,
    strip_meta: bool,
) -> CompressResult {
    if Preset::from_parameters(max_px, jpeg_quality).is_none() {
        return CompressResult::new(
            Status::Failed,
            bytes.len(),
            Some(FailureReason::InvalidParameters),
        );
    }

    match protection::inspect(bytes) {
        protection::Inspection::Protected => {
            CompressResult::new(Status::SkippedProtected, bytes.len(), None)
        }
        protection::Inspection::InvalidPdf => {
            CompressResult::new(Status::Failed, bytes.len(), Some(FailureReason::InvalidPdf))
        }
        protection::Inspection::Safe(mut document) => {
            compress_document(&mut document, bytes, max_px, jpeg_quality, strip_meta)
        }
    }
}

/// Preset-oriented adapter for callers that should not duplicate numeric
/// preset parameters outside Rust.
#[wasm_bindgen]
pub fn compress_pdf_preset(bytes: &[u8], preset: &str, strip_meta: bool) -> CompressResult {
    let Some(preset) = Preset::from_str(preset) else {
        return CompressResult::new(
            Status::Failed,
            bytes.len(),
            Some(FailureReason::InvalidParameters),
        );
    };
    let parameters = preset.parameters();
    compress_pdf(
        bytes,
        parameters.max_px,
        parameters.jpeg_quality,
        strip_meta,
    )
}

fn compress_document(
    document: &mut Document,
    original: &[u8],
    max_px: u32,
    quality: u8,
    strip_meta: bool,
) -> CompressResult {
    let mut changed = pdf_images::deduplicate_images(document);
    changed |= pdf_images::compress_images(document, max_px, quality);
    changed |= pdf_cleanup::compress_content_streams(document);
    if strip_meta {
        changed |= pdf_cleanup::strip_metadata(document);
    }
    changed |= !document.prune_objects().is_empty();

    if !changed {
        return CompressResult::unchanged(original.len(), UnchangedReason::NoSupportedChanges);
    }

    let mut output = Vec::new();
    if document.save_to(&mut output).is_err() || !valid_serialized_pdf(&output) {
        return CompressResult::new(
            Status::Failed,
            original.len(),
            Some(FailureReason::InvalidOutput),
        );
    }

    if !meets_savings_threshold(output.len(), original.len()) {
        return CompressResult::below_threshold(original.len(), output.len());
    }

    CompressResult::compressed(output, original.len())
}

fn meets_savings_threshold(output_bytes: usize, input_bytes: usize) -> bool {
    // Compare using a wide integer to avoid overflow on large buffers.
    (output_bytes as u128) * 100 < (input_bytes as u128) * 95
}

fn valid_serialized_pdf(output: &[u8]) -> bool {
    output.starts_with(b"%PDF-") && Document::load_mem(output).is_ok()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn savings_guard_requires_strictly_more_than_five_percent() {
        assert!(meets_savings_threshold(94, 100));
        assert!(!meets_savings_threshold(95, 100));
        assert!(!meets_savings_threshold(96, 100));
    }

    #[test]
    fn below_threshold_result_exposes_candidate_size_without_bytes() {
        let result = CompressResult::below_threshold(100, 96);

        assert_eq!(result.output_bytes(), 96);
        assert!(result.candidate_bytes().is_empty());
    }

    #[test]
    fn deduplicates_identical_image_xobjects_and_remaps_references() {
        use lopdf::{Dictionary, Object, Stream};

        let mut document = Document::new();
        let make_image = || {
            let mut dict = Dictionary::new();
            dict.set("Type", Object::Name(b"XObject".to_vec()));
            dict.set("Subtype", Object::Name(b"Image".to_vec()));
            dict.set("Width", 10_i64);
            dict.set("Height", 10_i64);
            dict.set("BitsPerComponent", 8_i64);
            dict.set("ColorSpace", Object::Name(b"DeviceRGB".to_vec()));
            Object::Stream(Stream::new(dict, vec![1, 2, 3, 4]))
        };

        document.objects.insert((10, 0), make_image());
        document.objects.insert((11, 0), make_image());

        let mut xobjects = Dictionary::new();
        xobjects.set("Im0", Object::Reference((10, 0)));
        xobjects.set("Im1", Object::Reference((11, 0)));
        let mut resources = Dictionary::new();
        resources.set("XObject", Object::Dictionary(xobjects));
        let mut page = Dictionary::new();
        page.set("Type", Object::Name(b"Page".to_vec()));
        page.set("Resources", Object::Dictionary(resources));
        document.objects.insert((1, 0), Object::Dictionary(page));

        assert!(pdf_images::deduplicate_images(&mut document));

        let page_dict = document.objects[&(1, 0)].as_dict().unwrap();
        let res = page_dict.get(b"Resources").unwrap().as_dict().unwrap();
        let xobj = res.get(b"XObject").unwrap().as_dict().unwrap();
        assert_eq!(xobj.get(b"Im0").unwrap().as_reference().unwrap(), (10, 0));
        assert_eq!(xobj.get(b"Im1").unwrap().as_reference().unwrap(), (10, 0));
    }

    #[test]
    fn near_grayscale_rgb_converts_to_device_gray_jpeg() {
        use miniz_oxide::deflate::compress_to_vec_zlib;

        let width = 160u32;
        let height = 160u32;
        let mut rgb = Vec::with_capacity((width * height * 3) as usize);
        for i in 0..(width * height) {
            let v = (i % 256) as u8;
            rgb.push(v);
            rgb.push(v.saturating_add(1));
            rgb.push(v);
        }
        let deflated = compress_to_vec_zlib(&rgb, 6);
        let encoded = image_compression::compress_image(
            &deflated,
            width,
            height,
            b"DeviceRGB",
            false,
            image_compression::ImageFormat::Flate {
                png_predictor: false,
            },
            1600,
            72,
            64 * 1024 * 1024,
        )
        .unwrap();

        assert_eq!(encoded.color_space, b"DeviceGray");
    }

    #[test]
    fn cmyk_flate_converts_to_device_rgb_jpeg() {
        use miniz_oxide::deflate::compress_to_vec_zlib;

        let width = 160u32;
        let height = 160u32;
        let mut cmyk = Vec::with_capacity((width * height * 4) as usize);
        for _ in 0..(width * height) {
            // Pure cyan: C=255, M=0, Y=0, K=0 -> R=0, G=255, B=255.
            cmyk.extend_from_slice(&[255, 0, 0, 0]);
        }
        let deflated = compress_to_vec_zlib(&cmyk, 6);
        let encoded = image_compression::compress_image(
            &deflated,
            width,
            height,
            b"DeviceCMYK",
            false,
            image_compression::ImageFormat::Flate {
                png_predictor: false,
            },
            1600,
            72,
            64 * 1024 * 1024,
        )
        .unwrap();

        assert_eq!(encoded.color_space, b"DeviceRGB");
    }

    #[test]
    fn cmyk_jpeg_converts_to_device_rgb_jpeg() {
        use jpeg_encoder::{ColorType, Encoder};

        let width = 160u16;
        let height = 160u16;
        let mut cmyk = Vec::with_capacity(usize::from(width) * usize::from(height) * 4);
        for _ in 0..(usize::from(width) * usize::from(height)) {
            cmyk.extend_from_slice(&[200, 40, 10, 20]);
        }
        let mut jpeg = Vec::new();
        Encoder::new(&mut jpeg, 90)
            .encode(&cmyk, width, height, ColorType::Cmyk)
            .unwrap();

        let encoded = image_compression::compress_image(
            &jpeg,
            u32::from(width),
            u32::from(height),
            b"DeviceCMYK",
            false,
            image_compression::ImageFormat::Jpeg,
            1600,
            72,
            64 * 1024 * 1024,
        )
        .unwrap();

        assert_eq!(encoded.color_space, b"DeviceRGB");
    }
}

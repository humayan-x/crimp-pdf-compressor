//! Finds supported image XObjects and replaces only successfully smaller ones.

use std::collections::{HashMap, HashSet};

use lopdf::{Dictionary, Document, Object, ObjectId, Stream};

use crate::image_compression::{self, ImageFormat};

/// Maximum decoded image allocation. Oversized images are left intact.
const MAX_DECODED_BYTES: usize = 64 * 1024 * 1024;

struct ResolvedImage {
    color_space: &'static [u8],
    preserve_color_space: bool,
    format: ImageFormat,
    keep_dimensions: bool,
}

pub(super) fn compress_images(document: &mut Document, max_px: u32, quality: u8) -> bool {
    let mut changed = false;
    let mask_objects = referenced_mask_objects(document);
    let resolved = resolve_candidate_images(document, &mask_objects);

    for (object_id, info) in resolved {
        let Some(object) = document.objects.get_mut(&object_id) else {
            continue;
        };
        let Ok(stream) = object.as_stream_mut() else {
            continue;
        };

        let Some(width) = positive_dimension(stream, b"Width") else {
            continue;
        };
        let Some(height) = positive_dimension(stream, b"Height") else {
            continue;
        };
        let effective_max_px = if info.keep_dimensions {
            u32::MAX
        } else {
            max_px
        };
        let Some(candidate) = image_compression::compress_image(
            &stream.content,
            width,
            height,
            info.color_space,
            info.format,
            effective_max_px,
            quality,
            MAX_DECODED_BYTES,
        ) else {
            continue;
        };
        if candidate.bytes.len() >= stream.content.len() {
            continue;
        }

        stream.set_content(candidate.bytes);
        stream
            .dict
            .set("Filter", Object::Name(b"DCTDecode".to_vec()));
        stream.dict.set("Width", i64::from(candidate.width));
        stream.dict.set("Height", i64::from(candidate.height));
        stream.dict.set("BitsPerComponent", 8_i64);
        if !info.preserve_color_space {
            stream
                .dict
                .set("ColorSpace", Object::Name(candidate.color_space.to_vec()));
        }
        stream.dict.remove(b"DecodeParms");
        changed = true;
    }

    changed
}

fn resolve_candidate_images(
    document: &Document,
    mask_objects: &HashSet<ObjectId>,
) -> HashMap<ObjectId, ResolvedImage> {
    let mut candidates = HashMap::new();
    for (object_id, object) in &document.objects {
        if mask_objects.contains(object_id) {
            continue;
        }
        let Ok(stream) = object.as_stream() else {
            continue;
        };
        if let Ok(obj_type) = stream.dict.get(b"Type") {
            if obj_type.as_name().ok() != Some(b"XObject") {
                continue;
            }
        }
        if !name_is(&stream.dict, b"Subtype", b"Image") {
            continue;
        }

        let Some(width) = positive_dimension(stream, b"Width") else {
            continue;
        };
        let Some(height) = positive_dimension(stream, b"Height") else {
            continue;
        };
        if width < 150 || height < 150 || has_true(stream, b"ImageMask") {
            continue;
        }
        if stream.dict.has(b"Alternates") || has_color_key_mask(stream) {
            continue;
        }
        if !is_eight_bit(stream) || stream.dict.has(b"Decode") {
            continue;
        }

        let Some((color_space, preserve_color_space)) = resolve_color_space(document, stream)
        else {
            continue;
        };
        let Some(filter) = filter(stream) else {
            continue;
        };
        let format = match filter {
            b"DCTDecode" | b"DCT" => {
                if !default_decode_parameters(stream) {
                    continue;
                }
                ImageFormat::Jpeg
            }
            b"FlateDecode" | b"Fl" => {
                let Some(png_predictor) = flate_predictor(document, stream, width, color_space)
                else {
                    continue;
                };
                ImageFormat::Flate { png_predictor }
            }
            _ => continue,
        };

        let keep_dimensions = stream.dict.has(b"SMask") || stream.dict.has(b"Mask");
        candidates.insert(
            *object_id,
            ResolvedImage {
                color_space,
                preserve_color_space,
                format,
                keep_dimensions,
            },
        );
    }
    candidates
}

fn referenced_mask_objects(document: &Document) -> HashSet<ObjectId> {
    let mut mask_objects = HashSet::new();
    for object in document.objects.values() {
        let Ok(stream) = object.as_stream() else {
            continue;
        };
        if !name_is(&stream.dict, b"Subtype", b"Image") {
            continue;
        }
        for key in [b"SMask".as_slice(), b"Mask"] {
            if let Ok(mask) = stream.dict.get(key) {
                collect_references(mask, &mut mask_objects);
            }
        }
    }
    mask_objects
}

fn collect_references(object: &Object, output: &mut HashSet<ObjectId>) {
    match object {
        Object::Reference(object_id) => {
            output.insert(*object_id);
        }
        Object::Array(items) => {
            for item in items {
                collect_references(item, output);
            }
        }
        _ => {}
    }
}

fn positive_dimension(stream: &Stream, key: &[u8]) -> Option<u32> {
    stream
        .dict
        .get(key)
        .and_then(Object::as_i64)
        .ok()
        .and_then(|value| u32::try_from(value).ok())
        .filter(|value| *value > 0)
}

fn is_eight_bit(stream: &Stream) -> bool {
    stream
        .dict
        .get(b"BitsPerComponent")
        .and_then(Object::as_i64)
        .is_ok_and(|bits| bits == 8)
}

fn default_decode_parameters(stream: &Stream) -> bool {
    match stream.dict.get(b"DecodeParms") {
        Err(_) | Ok(Object::Null) => true,
        _ => false,
    }
}

fn has_color_key_mask(stream: &Stream) -> bool {
    matches!(stream.dict.get(b"Mask"), Ok(Object::Array(_)))
}

fn resolve_object<'a>(document: &'a Document, mut object: &'a Object) -> &'a Object {
    for _ in 0..4 {
        let Ok(id) = object.as_reference() else {
            break;
        };
        let Some(target) = document.objects.get(&id) else {
            break;
        };
        object = target;
    }
    object
}

fn resolve_color_space(document: &Document, stream: &Stream) -> Option<(&'static [u8], bool)> {
    let cs = resolve_object(document, stream.dict.get(b"ColorSpace").ok()?);
    if let Ok(name) = cs.as_name() {
        return match name {
            b"DeviceRGB" | b"RGB" => Some((b"DeviceRGB".as_slice(), false)),
            b"DeviceGray" | b"G" => Some((b"DeviceGray".as_slice(), false)),
            _ => None,
        };
    }
    let items = cs.as_array().ok()?;
    let kind = items.first().and_then(|o| o.as_name().ok())?;
    if kind != b"ICCBased" {
        return None;
    }
    let profile = resolve_object(document, items.get(1)?).as_stream().ok()?;
    let n = profile.dict.get(b"N").and_then(Object::as_i64).ok()?;
    match n {
        1 => Some((b"DeviceGray".as_slice(), true)),
        3 => Some((b"DeviceRGB".as_slice(), true)),
        _ => None,
    }
}

fn flate_predictor(
    document: &Document,
    stream: &Stream,
    width: u32,
    color_space: &[u8],
) -> Option<bool> {
    let Ok(raw_parms) = stream.dict.get(b"DecodeParms") else {
        return Some(false);
    };
    let parms = resolve_object(document, raw_parms);
    if matches!(parms, Object::Null) {
        return Some(false);
    }
    let dict = parms.as_dict().ok()?;
    let predictor = dict
        .get(b"Predictor")
        .and_then(Object::as_i64)
        .unwrap_or(1);
    if predictor == 1 {
        return Some(false);
    }
    if !(10..=15).contains(&predictor) {
        return None;
    }
    let expected_colors = if color_space == b"DeviceGray" { 1 } else { 3 };
    let colors = dict
        .get(b"Colors")
        .and_then(Object::as_i64)
        .unwrap_or(expected_colors);
    let bpc = dict
        .get(b"BitsPerComponent")
        .and_then(Object::as_i64)
        .unwrap_or(8);
    let columns = dict
        .get(b"Columns")
        .and_then(Object::as_i64)
        .unwrap_or(i64::from(width));
    if colors == expected_colors && bpc == 8 && columns == i64::from(width) {
        Some(true)
    } else {
        None
    }
}

fn filter(stream: &Stream) -> Option<&[u8]> {
    let filter = stream.dict.get(b"Filter").ok()?;
    if let Ok(name) = filter.as_name() {
        return Some(name);
    }
    let filters = filter.as_array().ok()?;
    if filters.len() != 1 {
        return None;
    }
    filters[0].as_name().ok()
}

fn name_is(dictionary: &Dictionary, key: &[u8], expected: &[u8]) -> bool {
    dictionary
        .get(key)
        .and_then(Object::as_name)
        .is_ok_and(|name| name == expected)
}

fn has_true(stream: &Stream, key: &[u8]) -> bool {
    stream
        .dict
        .get(key)
        .and_then(Object::as_bool)
        .is_ok_and(|value| value)
}

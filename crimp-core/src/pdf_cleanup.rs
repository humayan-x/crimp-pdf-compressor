//! Lossless stream cleanup and optional removal of document metadata pointers.

use lopdf::{Dictionary, Document, Object, Stream};
use miniz_oxide::deflate::compress_to_vec_zlib;

const MAX_STREAM_BYTES: usize = 16 * 1024 * 1024;

/// Losslessly re-deflate eligible PDF streams when the result is smaller.
pub(super) fn compress_content_streams(document: &mut Document) -> bool {
    let mut changed = false;
    for object in document.objects.values_mut() {
        let Ok(stream) = object.as_stream_mut() else {
            continue;
        };
        if stream.dict.has(b"F") {
            continue;
        }
        if !eligible_filter(stream) {
            continue;
        }

        let plain = if stream.dict.has(b"Filter") {
            match stream.get_plain_content_with_limit(MAX_STREAM_BYTES) {
                Ok(bytes) => bytes,
                Err(_) => continue,
            }
        } else {
            if stream.content.len() > MAX_STREAM_BYTES {
                continue;
            }
            stream.content.clone()
        };
        let compressed = compress_to_vec_zlib(&plain, 9);
        if compressed.len() >= stream.content.len() {
            continue;
        }

        stream.set_content(compressed);
        stream
            .dict
            .set("Filter", Object::Name(b"FlateDecode".to_vec()));
        stream.dict.remove(b"DecodeParms");
        changed = true;
    }
    changed
}

/// Remove only metadata references and page thumbnails; object pruning is done
/// separately after all references have been removed.
pub(super) fn strip_metadata(document: &mut Document) -> bool {
    let mut changed = false;
    for object in document.objects.values_mut() {
        changed |= strip_metadata_from_object(object);
    }
    changed
}

fn strip_metadata_from_object(object: &mut Object) -> bool {
    match object {
        Object::Dictionary(dictionary) => strip_metadata_from_dictionary(dictionary),
        Object::Stream(stream) => strip_metadata_from_dictionary(&mut stream.dict),
        Object::Array(items) => items.iter_mut().fold(false, |changed, item| {
            strip_metadata_from_object(item) || changed
        }),
        _ => false,
    }
}

fn strip_metadata_from_dictionary(dictionary: &mut Dictionary) -> bool {
    let mut changed = dictionary.remove(b"Metadata").is_some();
    changed |= dictionary.remove(b"PieceInfo").is_some();
    if dictionary.has_type(b"Page") {
        changed |= dictionary.remove(b"Thumb").is_some();
    }
    for (_, value) in dictionary.iter_mut() {
        changed |= strip_metadata_from_object(value);
    }
    changed
}

fn eligible_filter(stream: &Stream) -> bool {
    let default_decode_parameters = match stream.dict.get(b"DecodeParms") {
        Err(_) | Ok(Object::Null) => true,
        _ => false,
    };
    if !default_decode_parameters {
        return false;
    }

    match stream.dict.get(b"Filter") {
        Err(_) => true,
        Ok(filter)
            if filter
                .as_name()
                .is_ok_and(|name| name == b"FlateDecode" || name == b"Fl") =>
        {
            true
        }
        Ok(Object::Array(filters)) if filters.len() == 1 => filters[0]
            .as_name()
            .is_ok_and(|name| name == b"FlateDecode" || name == b"Fl"),
        _ => false,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use lopdf::{Object, Stream};

    #[test]
    fn recompresses_unreferenced_streams_without_changing_decoded_bytes() {
        let content = vec![b'a'; 4096];
        let mut document = Document::new();
        document.objects.insert(
            (1, 0),
            Object::Stream(Stream::new(Dictionary::new(), content.clone())),
        );

        assert!(compress_content_streams(&mut document));

        let stream = document.objects[&(1, 0)].as_stream().unwrap();
        assert!(stream.content.len() < content.len());
        assert_eq!(
            stream
                .get_plain_content_with_limit(MAX_STREAM_BYTES)
                .unwrap(),
            content
        );
    }
}

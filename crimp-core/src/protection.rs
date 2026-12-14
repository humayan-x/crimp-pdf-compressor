//! Conservative, read-only inspection of PDFs before any rewrite is allowed.

use lopdf::{Dictionary, Document, Object};

pub(super) enum Inspection {
    Safe(Document),
    Protected,
    InvalidPdf,
}

/// Parse and inspect input. Signature and encryption markers are checked in
/// the original bytes first because parsing can normalize or decrypt a PDF.
pub(super) fn inspect(bytes: &[u8]) -> Inspection {
    if has_raw_protection_marker(bytes) {
        return Inspection::Protected;
    }

    if !has_pdf_header(bytes) {
        return Inspection::InvalidPdf;
    }

    let Ok(document) = Document::load_mem(bytes) else {
        return Inspection::InvalidPdf;
    };

    // `was_encrypted` is important: lopdf can decrypt PDFs with an empty user
    // password while loading, removing /Encrypt from the resulting trailer.
    if document.is_encrypted()
        || document.was_encrypted()
        || document.trailer.get(b"Encrypt").is_ok()
        || document.objects.values().any(contains_signature_marker)
        || contains_signature_marker(&Object::Dictionary(document.trailer.clone()))
    {
        Inspection::Protected
    } else {
        Inspection::Safe(document)
    }
}

fn has_pdf_header(bytes: &[u8]) -> bool {
    bytes
        .get(..bytes.len().min(1024))
        .is_some_and(|prefix| prefix.windows(5).any(|window| window == b"%PDF-"))
}

/// Byte-level checks catch older incremental revisions and encrypted inputs
/// that fail to parse. A marker can occur in unrelated content, which only
/// causes a conservative skip and never permits an unsafe rewrite.
fn has_raw_protection_marker(bytes: &[u8]) -> bool {
    [
        b"/Encrypt".as_slice(),
        b"/ByteRange",
        b"/Type /Sig",
        b"/FT /Sig",
    ]
    .iter()
    .any(|marker| bytes.windows(marker.len()).any(|window| window == *marker))
}

fn contains_signature_marker(object: &Object) -> bool {
    match object {
        Object::Dictionary(dictionary) => contains_signature_dictionary_marker(dictionary),
        Object::Stream(stream) => contains_signature_dictionary_marker(&stream.dict),
        Object::Array(items) => items.iter().any(contains_signature_marker),
        _ => false,
    }
}

fn contains_signature_dictionary_marker(dictionary: &Dictionary) -> bool {
    if dictionary.get(b"ByteRange").is_ok()
        || name_is(dictionary, b"Type", b"Sig")
        || name_is(dictionary, b"FT", b"Sig")
    {
        return true;
    }

    dictionary.iter().any(|(_, value)| match value {
        Object::Dictionary(_) | Object::Stream(_) | Object::Array(_) => {
            contains_signature_marker(value)
        }
        // References are checked through Document::objects so this traversal
        // stays bounded and cannot loop on cyclic object graphs.
        _ => false,
    })
}

fn name_is(dictionary: &Dictionary, key: &[u8], expected: &[u8]) -> bool {
    dictionary
        .get(key)
        .and_then(Object::as_name)
        .is_ok_and(|name| name == expected)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn incremental_pdf_marker_is_not_treated_as_protection() {
        let pdf = b"%PDF-1.7\n1 0 obj\n<</Size 1 /Prev 100>>\nendobj\n%%EOF";
        assert_eq!(has_raw_protection_marker(pdf), false);
    }

    #[test]
    fn encrypt_marker_is_treated_as_protection() {
        let pdf = b"%PDF-1.7\n1 0 obj\n<</Encrypt 2 0 R>>\nendobj\n%%EOF";
        assert_eq!(has_raw_protection_marker(pdf), true);
    }
}

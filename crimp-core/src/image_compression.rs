//! Decode, proportionally resize, and JPEG-encode supported image data.

use fast_image_resize::{
    FilterType, PixelType, ResizeAlg, ResizeOptions, Resizer,
    images::{Image, ImageRef},
};
use jpeg_encoder::{ColorType, Encoder, SamplingFactor};
use miniz_oxide::inflate::decompress_to_vec_zlib_with_limit;
use zune_core::{bytestream::ZCursor, colorspace::ColorSpace, options::DecoderOptions};
use zune_jpeg::JpegDecoder;

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum ImageFormat {
    Jpeg,
    Flate { png_predictor: bool },
}

pub(super) struct EncodedImage {
    pub bytes: Vec<u8>,
    pub width: u32,
    pub height: u32,
    pub color_space: &'static [u8],
}

pub(super) fn compress_image(
    source: &[u8],
    pdf_width: u32,
    pdf_height: u32,
    pdf_color_space: &'static [u8],
    preserve_color_space: bool,
    format: ImageFormat,
    max_px: u32,
    quality: u8,
    max_decoded_bytes: usize,
) -> Option<EncodedImage> {
    let (mut pixels, width, height, mut color_type, mut output_color_space) = match format {
        ImageFormat::Jpeg => decode_jpeg(
            source,
            pdf_width,
            pdf_height,
            pdf_color_space,
            max_decoded_bytes,
        )?,
        ImageFormat::Flate { png_predictor } => decode_flate(
            source,
            pdf_width,
            pdf_height,
            pdf_color_space,
            png_predictor,
            max_decoded_bytes,
        )?,
    };

    if !preserve_color_space && color_type == ColorType::Rgb {
        if let Some(gray) = try_rgb_to_grayscale(&pixels) {
            pixels = gray;
            color_type = ColorType::Luma;
            output_color_space = b"DeviceGray".as_slice();
        }
    }

    let (pixels, width, height) = resize_if_needed(pixels, width, height, color_type, max_px)?;
    let width = u16::try_from(width).ok()?;
    let height = u16::try_from(height).ok()?;
    let mut encoded = Vec::new();
    {
        let mut encoder = Encoder::new(&mut encoded, quality);
        if color_type == ColorType::Rgb {
            // Use 4:2:0 for RGB; grayscale streams remain full resolution.
            encoder.set_sampling_factor(SamplingFactor::F_2_2);
        }
        encoder.encode(&pixels, width, height, color_type).ok()?;
    }

    Some(EncodedImage {
        bytes: encoded,
        width: u32::from(width),
        height: u32::from(height),
        color_space: output_color_space,
    })
}

fn decode_jpeg(
    source: &[u8],
    pdf_width: u32,
    pdf_height: u32,
    pdf_color_space: &'static [u8],
    max_decoded_bytes: usize,
) -> Option<(Vec<u8>, u32, u32, ColorType, &'static [u8])> {
    let requested_space = if pdf_color_space == b"DeviceGray" {
        ColorSpace::Luma
    } else {
        ColorSpace::RGB
    };
    let options = DecoderOptions::default().jpeg_set_out_colorspace(requested_space);
    let mut decoder = JpegDecoder::new_with_options(ZCursor::new(source), options);
    decoder.decode_headers().ok()?;
    let info = decoder.info()?;
    let width = u32::from(info.width);
    let height = u32::from(info.height);
    let valid_components = if pdf_color_space == b"DeviceCMYK" {
        info.components == 4
    } else {
        matches!(info.components, 1 | 3)
    };
    if width != pdf_width || height != pdf_height || !valid_components {
        return None;
    }
    let output_space = decoder.output_colorspace()?;
    let (color_type, color_name, channels) = match output_space {
        ColorSpace::Luma => (ColorType::Luma, b"DeviceGray".as_slice(), 1usize),
        ColorSpace::RGB => (ColorType::Rgb, b"DeviceRGB".as_slice(), 3usize),
        _ => return None,
    };
    let expected_size = pixel_bytes(width, height, channels)?;
    if expected_size > max_decoded_bytes
        || decoder
            .output_buffer_size()
            .is_none_or(|size| size != expected_size)
    {
        return None;
    }
    let pixels = decoder.decode().ok()?;
    (pixels.len() == expected_size).then_some((pixels, width, height, color_type, color_name))
}

fn decode_flate(
    source: &[u8],
    width: u32,
    height: u32,
    color_space: &'static [u8],
    png_predictor: bool,
    max_decoded_bytes: usize,
) -> Option<(Vec<u8>, u32, u32, ColorType, &'static [u8])> {
    let (color_type, color_name, channels, is_cmyk) = match color_space {
        b"DeviceGray" => (ColorType::Luma, b"DeviceGray".as_slice(), 1usize, false),
        b"DeviceRGB" => (ColorType::Rgb, b"DeviceRGB".as_slice(), 3usize, false),
        b"DeviceCMYK" => (ColorType::Rgb, b"DeviceRGB".as_slice(), 4usize, true),
        _ => return None,
    };
    let expected_size = pixel_bytes(width, height, channels)?;
    if expected_size > max_decoded_bytes {
        return None;
    }
    let pixels = if !png_predictor {
        decompress_to_vec_zlib_with_limit(source, expected_size).ok()?
    } else {
        let row_bytes = usize::try_from(width).ok()?.checked_mul(channels)?;
        let encoded_row_bytes = row_bytes.checked_add(1)?;
        let expected_filtered_size = encoded_row_bytes.checked_mul(usize::try_from(height).ok()?)?;
        if expected_filtered_size > max_decoded_bytes {
            return None;
        }
        let filtered = decompress_to_vec_zlib_with_limit(source, expected_filtered_size).ok()?;
        unfilter_png_rows(&filtered, row_bytes, channels, usize::try_from(height).ok()?)?
    };
    if pixels.len() != expected_size {
        return None;
    }
    let final_pixels = if is_cmyk {
        cmyk_to_rgb(&pixels)
    } else {
        pixels
    };
    Some((final_pixels, width, height, color_type, color_name))
}

fn try_rgb_to_grayscale(pixels: &[u8]) -> Option<Vec<u8>> {
    if pixels.is_empty() || pixels.len() % 3 != 0 {
        return None;
    }
    let mut gray = Vec::with_capacity(pixels.len() / 3);
    for chunk in pixels.chunks_exact(3) {
        let (r, g, b) = (chunk[0], chunk[1], chunk[2]);
        if r.abs_diff(g) >= 4 || g.abs_diff(b) >= 4 {
            return None;
        }
        gray.push(((u16::from(r) + u16::from(g) + u16::from(b)) / 3) as u8);
    }
    Some(gray)
}

fn cmyk_to_rgb(cmyk: &[u8]) -> Vec<u8> {
    let mut rgb = Vec::with_capacity((cmyk.len() / 4) * 3);
    for chunk in cmyk.chunks_exact(4) {
        let inv_k = 255 - u16::from(chunk[3]);
        let r = ((255 - u16::from(chunk[0])) * inv_k + 127) / 255;
        let g = ((255 - u16::from(chunk[1])) * inv_k + 127) / 255;
        let b = ((255 - u16::from(chunk[2])) * inv_k + 127) / 255;
        rgb.push(r as u8);
        rgb.push(g as u8);
        rgb.push(b as u8);
    }
    rgb
}

fn unfilter_png_rows(
    filtered: &[u8],
    row_bytes: usize,
    bpp: usize,
    height: usize,
) -> Option<Vec<u8>> {
    let stride = row_bytes + 1;
    if filtered.len() != stride * height {
        return None;
    }
    let mut output = vec![0u8; row_bytes * height];
    for row in 0..height {
        let src = &filtered[row * stride..(row + 1) * stride];
        let filter = src[0];
        let src_row = &src[1..];
        let dst_start = row * row_bytes;
        let (prev_rows, curr_rows) = output.split_at_mut(dst_start);
        let dst_row = &mut curr_rows[..row_bytes];
        let prev_row = if row > 0 {
            Some(&prev_rows[dst_start - row_bytes..dst_start])
        } else {
            None
        };

        for i in 0..row_bytes {
            let x = src_row[i];
            let a = if i >= bpp { dst_row[i - bpp] } else { 0 };
            let b = prev_row.map_or(0, |p| p[i]);
            let c = if i >= bpp {
                prev_row.map_or(0, |p| p[i - bpp])
            } else {
                0
            };
            dst_row[i] = match filter {
                0 => x,
                1 => x.wrapping_add(a),
                2 => x.wrapping_add(b),
                3 => x.wrapping_add(((u16::from(a) + u16::from(b)) / 2) as u8),
                4 => x.wrapping_add(paeth_predictor(a, b, c)),
                _ => return None,
            };
        }
    }
    Some(output)
}

fn paeth_predictor(a: u8, b: u8, c: u8) -> u8 {
    let a = i32::from(a);
    let b = i32::from(b);
    let c = i32::from(c);
    let p = a + b - c;
    let pa = (p - a).abs();
    let pb = (p - b).abs();
    let pc = (p - c).abs();
    if pa <= pb && pa <= pc {
        a as u8
    } else if pb <= pc {
        b as u8
    } else {
        c as u8
    }
}

fn resize_if_needed(
    pixels: Vec<u8>,
    width: u32,
    height: u32,
    color_type: ColorType,
    max_px: u32,
) -> Option<(Vec<u8>, u32, u32)> {
    let largest = width.max(height);
    if largest <= max_px {
        return Some((pixels, width, height));
    }

    let ratio = f64::from(max_px) / f64::from(largest);
    let target_width = (f64::from(width) * ratio).round().max(1.0) as u32;
    let target_height = (f64::from(height) * ratio).round().max(1.0) as u32;
    let pixel_type = match color_type {
        ColorType::Luma => PixelType::U8,
        ColorType::Rgb => PixelType::U8x3,
        _ => return None,
    };
    let source = ImageRef::new(width, height, &pixels, pixel_type).ok()?;
    let mut destination = Image::new(target_width, target_height, pixel_type);
    let options = ResizeOptions::new().resize_alg(ResizeAlg::Convolution(FilterType::Lanczos3));
    Resizer::new()
        .resize(&source, &mut destination, Some(&options))
        .ok()?;
    Some((destination.into_vec(), target_width, target_height))
}

fn pixel_bytes(width: u32, height: u32, channels: usize) -> Option<usize> {
    usize::try_from(width)
        .ok()?
        .checked_mul(usize::try_from(height).ok()?)?
        .checked_mul(channels)
}

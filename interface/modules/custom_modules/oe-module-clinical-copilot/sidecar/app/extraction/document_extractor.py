"""Document extraction module supporting PDFs and images via pdfplumber and Claude Vision."""

import base64
import io
import json
import logging
import re
import unicodedata

import anthropic
import pdfplumber
from PIL import Image, ImageChops

try:
    import pytesseract
    _HAS_TESSERACT = True
except ImportError:
    _HAS_TESSERACT = False

from app.extraction.schemas import BoundingBox, IntakeForm, LabReport

logger = logging.getLogger(__name__)

LAB_SYSTEM_PROMPT = """\
You are a clinical document extraction assistant. Extract lab results from the provided text.

Rules:
- Extract ONLY fields that are explicitly visible in the document.
- Set missing or illegible values to null.
- Never infer or guess values that are not present.
- Dates on US clinical forms are typically MM/DD/YYYY. Convert to YYYY-MM-DD output format.
  For example, "01/15/2026" means month=01, day=15, year=2026 → "2026-01-15".
- Return strict JSON matching this schema:

{
  "results": [
    {
      "test_name": "string",
      "value": "string",
      "unit": "string",
      "reference_range": "string",
      "collection_date": "YYYY-MM-DD",
      "abnormal_flag": true/false,
      "source_citation": {
        "source_type": "lab_pdf",
        "source_id": "<will be provided>",
        "page_or_section": <int or string>,
        "field_or_chunk_id": "string",
        "quote_or_value": "exact quote from document"
      }
    }
  ]
}

Return ONLY valid JSON. No markdown, no explanation."""

INTAKE_SYSTEM_PROMPT = """\
You are a clinical document extraction assistant. Extract patient intake form data from the provided text.

Rules:
- Extract ONLY fields that are explicitly visible in the document.
- Set missing or illegible values to null.
- Never infer or guess values that are not present.
- Dates on US clinical forms are typically MM/DD/YYYY. Convert to YYYY-MM-DD output format.
  For example, "12/19/1983" means month=12, day=19, year=1983 → "1983-12-19".
  If an age in parentheses follows the date (e.g. "12/19/1983 (42)"), ignore the age — extract only the date.
- Return strict JSON matching this schema:

{
  "demographics": {
    "first_name": "", "last_name": "", "dob": "YYYY-MM-DD",
    "sex": "", "gender_identity": "", "race": "", "ethnicity": "",
    "address": "", "phone": "", "email": "",
    "insurance": "", "insurance_member_id": "", "insurance_group": "",
    "mrn": ""
  },
  "chief_concern": "string",
  "current_medications": [
    {"name": "", "dose": "", "frequency": "", "route": "", "rxnorm": "", "reason": "", "started": ""}
  ],
  "allergies": [
    {"substance": "", "reaction": "", "severity": "", "onset": "", "snomed_code": ""}
  ],
  "active_problems": [
    {"condition": "", "icd10": "", "snomed_code": ""}
  ],
  "surgical_history": ["string"],
  "social_history": {
    "tobacco": "", "alcohol": "", "recreational_drugs": "", "exercise": "", "occupation": "", "caffeine": ""
  },
  "family_history": [{"relation": "", "condition": ""}],
  "source_citation": {
    "source_type": "intake_form",
    "source_id": "<will be provided>",
    "page_or_section": <int or string>,
    "field_or_chunk_id": "string",
    "quote_or_value": "exact quote from document"
  }
}

Return ONLY valid JSON. No markdown, no explanation."""

_MIN_TEXT_LENGTH = 50
# Keep image extraction bounded so `/extract` stays responsive for UI uploads.
_MAX_RESULTS_FOR_SINGLE_ROW_VISION = 2

# Image MIME types supported for vision-based extraction
_IMAGE_MEDIA_TYPES = frozenset({
    "image/jpeg",
    "image/png",
    "image/gif",
    "image/webp",
    "image/tiff",
    "image/bmp",
})

# Subset that Claude Vision API accepts natively
_CLAUDE_VISION_MEDIA_TYPES = frozenset({
    "image/jpeg",
    "image/png",
    "image/gif",
    "image/webp",
})


def _is_image_media_type(media_type: str) -> bool:
    """Return True if media_type is a supported image format."""
    return media_type.lower() in _IMAGE_MEDIA_TYPES


def _normalize_media_type_for_claude(media_type: str) -> str:
    """Map non-native image types to a Claude-compatible type.

    Claude Vision accepts jpeg, png, gif, webp. For other image formats
    (tiff, bmp), we fall back to jpeg since those will need conversion
    or we send as-is and let Claude handle it.
    """
    mt = media_type.lower()
    if mt in _CLAUDE_VISION_MEDIA_TYPES:
        return mt
    # For unsupported image types, send as jpeg (best compatibility)
    return "image/jpeg"


def _extract_page_words(pdf_bytes: bytes) -> list[dict]:
    """Extract words with positions from each page using pdfplumber.

    Returns a list of page dicts: {page_index, width, height, words: [{text, x0, y0, x1, y1}]}.
    """
    pages = []
    with pdfplumber.open(io.BytesIO(pdf_bytes)) as pdf:
        for i, page in enumerate(pdf.pages):
            words = page.extract_words() or []
            pages.append({
                "page_index": i,
                "width": float(page.width),
                "height": float(page.height),
                "words": words,
            })
    return pages


def _extract_page_words_from_image(image_bytes: bytes) -> list[dict]:
    """Extract words with positions from an image using Tesseract OCR.

    Returns the same format as _extract_page_words: a list with a single
    page dict containing {page_index, width, height, words}.
    Falls back to an empty list if tesseract is not available.
    """
    if not _HAS_TESSERACT:
        logger.debug("pytesseract not available, skipping image word extraction")
        return []

    try:
        img = Image.open(io.BytesIO(image_bytes))
        width, height = img.size

        # pytesseract.image_to_data returns per-word bounding boxes
        data = pytesseract.image_to_data(img, output_type=pytesseract.Output.DICT)

        words = []
        for i in range(len(data["text"])):
            text = data["text"][i].strip()
            if not text:
                continue
            words.append({
                "text": text,
                "x0": float(data["left"][i]),
                "top": float(data["top"][i]),
                "x1": float(data["left"][i] + data["width"][i]),
                "bottom": float(data["top"][i] + data["height"][i]),
            })

        return [{
            "page_index": 0,
            "width": float(width),
            "height": float(height),
            "words": words,
        }]
    except Exception:
        logger.exception("Failed to extract words from image via tesseract")
        return []


def _find_bbox_for_quote(
    quote: str,
    page_words: list[dict],
    exclude: list[dict] | None = None,
    whole_word: bool = False,
) -> BoundingBox | None:
    """Search page words for a substring match and return the enclosing bounding box.

    Args:
        quote: Text to search for in the PDF.
        page_words: Per-page word data from pdfplumber.
        exclude: Optional list of bbox dicts to skip. If a match overlaps with
            any excluded region (same page, overlapping coordinates), it is
            skipped and the search continues to the next occurrence.
        whole_word: When True, only return matches that are aligned with word
            boundaries — i.e. the match starts at the beginning of some word
            and ends at the end of some word. Use this for short or numeric
            needles where partial substring matches inside longer tokens
            cause false positives (e.g. searching "38" matching the digits
            3-8 inside the SNOMED code "763875007"). Multi-word needles like
            "Type 2 diabetes" still match because their start/end coincide
            with word boundaries even though they span multiple words.
    """
    if not quote or not quote.strip():
        return None

    needle = _normalize_text_for_bbox_search(quote)
    if not needle:
        return None

    for page in page_words:
        words = page["words"]
        if not words:
            continue

        # Build a running text with word indices so we can map character offsets back to words
        running_text = ""
        word_spans: list[tuple[int, int, int]] = []  # (char_start, char_end, word_index)
        for wi, w in enumerate(words):
            char_start = len(running_text)
            running_text += _normalize_text_for_bbox_search(str(w.get("text", "")))
            char_end = len(running_text)
            word_spans.append((char_start, char_end, wi))
            running_text += " "  # space between words

        word_starts: set[int] | None = None
        word_ends: set[int] | None = None
        if whole_word:
            word_starts = {cs for cs, _, _ in word_spans}
            word_ends = {ce for _, ce, _ in word_spans}

        # Search for all occurrences of the needle in the running text
        search_start = 0
        while True:
            pos = running_text.find(needle, search_start)
            if pos == -1:
                break

            match_end = pos + len(needle)

            if whole_word:
                # Reject matches that fall inside a longer token. The match
                # is only valid when both endpoints coincide with word
                # boundaries in word_spans.
                if pos not in word_starts or match_end not in word_ends:
                    search_start = pos + 1
                    continue

            # Find which words overlap with the matched range
            x0, y0, x1, y1 = float("inf"), float("inf"), 0.0, 0.0
            for char_start, char_end, wi in word_spans:
                if char_end > pos and char_start < match_end:
                    w = words[wi]
                    x0 = min(x0, float(w["x0"]))
                    y0 = min(y0, float(w["top"]))
                    x1 = max(x1, float(w["x1"]))
                    y1 = max(y1, float(w["bottom"]))

            if x0 < float("inf"):
                bbox = BoundingBox(
                    page=page["page_index"],
                    x0=x0,
                    y0=y0,
                    x1=x1,
                    y1=y1,
                    page_width=page["width"],
                    page_height=page["height"],
                )
                if not _bbox_overlaps_any(bbox, exclude):
                    return bbox

            search_start = pos + 1

    return None


def _bbox_overlaps_any(bbox: BoundingBox, exclude: list[dict] | None) -> bool:
    """Check if a bbox overlaps with any region in the exclude list."""
    if not exclude:
        return False
    for ex in exclude:
        if (
            ex.get("page") == bbox.page
            and ex.get("x0", 0) < bbox.x1
            and ex.get("x1", 0) > bbox.x0
            and ex.get("y0", 0) < bbox.y1
            and ex.get("y1", 0) > bbox.y0
        ):
            return True
    return False


def _normalize_text_for_bbox_search(value: str) -> str:
    """Normalize text for resilient OCR quote matching."""
    if not value:
        return ""

    normalized = unicodedata.normalize("NFKC", str(value)).lower()
    normalized = normalized.replace("≥", ">=").replace("≤", "<=")
    normalized = normalized.replace("–", "-").replace("—", "-")
    normalized = normalized.replace("’", "'").replace("“", '"').replace("”", '"')
    normalized = re.sub(r"\s+", " ", normalized)
    return normalized.strip()


def _iter_lab_bbox_search_candidates(result: dict, citation: dict) -> list[str]:
    """Return ordered search candidates for lab-result bbox matching."""
    candidates: list[str] = []
    quote = citation.get("quote_or_value", "")
    value = result.get("value", "")
    test_name = result.get("test_name", "")
    unit = result.get("unit", "")
    reference_range = result.get("reference_range", "")

    for raw in (
        quote,
        f"{test_name} {value} {unit}".strip(),
        f"{test_name} {value}".strip(),
        value,
        test_name,
        reference_range,
    ):
        cleaned = str(raw or "").strip()
        if cleaned and cleaned not in candidates:
            candidates.append(cleaned)
    return candidates


def _extract_image_dimensions(image_bytes: bytes) -> tuple[float, float]:
    """Return (width, height) for an image payload."""
    img = Image.open(io.BytesIO(image_bytes))
    width, height = img.size
    return float(width), float(height)


# Minimum trim amount (in pixels) before we bother re-encoding the image.
# Below this threshold the savings are negligible and the cost of re-encoding
# (PNG compression) outweighs the benefit.
_AUTO_TRIM_MIN_PIXELS = 8

# Difference threshold (0–255) when comparing each pixel to the sampled
# background color. A higher threshold tolerates noisy photo backgrounds
# (mottled desk surfaces, JPEG artifacts) without trimming into real content.
_AUTO_TRIM_DIFFERENCE_THRESHOLD = 25

# Padding (in pixels) to keep around the detected content bbox so we never
# clip text on the edges due to slightly aggressive thresholding.
_AUTO_TRIM_CONTENT_PADDING = 4


def _sample_background_color(img: Image.Image) -> tuple[int, ...]:
    """Sample the four corners and return the median per-channel value.

    Median is more robust than picking a single corner because one corner may
    contain a stray dark pixel (paper edge, watermark) that would otherwise
    poison background detection.
    """
    w, h = img.size
    if w == 0 or h == 0:
        return tuple(0 for _ in img.getbands())

    corner_pixels = [
        img.getpixel((0, 0)),
        img.getpixel((w - 1, 0)),
        img.getpixel((0, h - 1)),
        img.getpixel((w - 1, h - 1)),
    ]
    bands = len(img.getbands())
    if bands == 1:
        # Convert non-tuple integer pixels to a 1-tuple for uniform handling.
        normalized = [(int(p),) if not isinstance(p, tuple) else p for p in corner_pixels]
    else:
        normalized = [p if isinstance(p, tuple) else (int(p),) * bands for p in corner_pixels]

    median: list[int] = []
    for ch in range(bands):
        ch_values = sorted(int(p[ch]) for p in normalized)
        median.append(ch_values[len(ch_values) // 2])
    return tuple(median)


def _auto_trim_image_borders(image_bytes: bytes) -> tuple[bytes, dict]:
    """Crop uniform-color borders (e.g., dark photo background) from an image.

    Pre-cropping deterministically before any Vision call eliminates the
    coordinate drift that Anthropic's internal image preprocessing introduces
    when most of the input pixels are wasted on uniform background. After the
    trim, the document content fills more of Claude's downscaled working
    canvas, so returned bbox coordinates round-trip more accurately.

    Returns a tuple of (possibly_trimmed_bytes, metadata) where metadata
    contains the offsets and dimensions needed to translate bboxes from
    trimmed-image space back to the caller's original image space:

        {
            "offset_x": float,        # pixels trimmed from the left
            "offset_y": float,        # pixels trimmed from the top
            "original_width": float,  # untrimmed image width
            "original_height": float, # untrimmed image height
            "trimmed_width": float,   # width of the returned bytes
            "trimmed_height": float,  # height of the returned bytes
            "trimmed": bool,          # True if bytes differ from input
        }

    The function never raises; on any failure the original bytes are returned
    with an identity-offset metadata payload so callers can stay agnostic.
    """
    try:
        img = Image.open(io.BytesIO(image_bytes))
        original_width, original_height = img.size

        identity = {
            "offset_x": 0.0,
            "offset_y": 0.0,
            "original_width": float(original_width),
            "original_height": float(original_height),
            "trimmed_width": float(original_width),
            "trimmed_height": float(original_height),
            "trimmed": False,
        }
        if original_width == 0 or original_height == 0:
            return image_bytes, identity

        # Work in a uniform color space so ImageChops.difference behaves
        # consistently across input modes (RGBA photos, grayscale scans).
        comparison_mode = "RGB" if img.mode in {"L", "1"} else (
            "RGB" if img.mode != "RGBA" else "RGBA"
        )
        comparison_img = img.convert(comparison_mode)

        bg_color = _sample_background_color(comparison_img)
        bg = Image.new(comparison_mode, comparison_img.size, bg_color)
        diff = ImageChops.difference(comparison_img, bg)

        # ImageChops.add(diff, diff, scale=2.0, offset=-threshold) maps any
        # per-channel difference <= threshold to 0, anything above that becomes
        # positive (and is amplified). getbbox() then ignores the suppressed
        # pixels entirely, isolating the true foreground bounding box.
        suppressed = ImageChops.add(diff, diff, 2.0, -_AUTO_TRIM_DIFFERENCE_THRESHOLD)
        bbox = suppressed.getbbox()
        if bbox is None:
            return image_bytes, identity

        left, top, right, bottom = bbox
        left = max(0, left - _AUTO_TRIM_CONTENT_PADDING)
        top = max(0, top - _AUTO_TRIM_CONTENT_PADDING)
        right = min(original_width, right + _AUTO_TRIM_CONTENT_PADDING)
        bottom = min(original_height, bottom + _AUTO_TRIM_CONTENT_PADDING)

        trim_left = left
        trim_top = top
        trim_right = original_width - right
        trim_bottom = original_height - bottom

        # If barely anything would be cropped, skip re-encoding entirely.
        if max(trim_left, trim_top, trim_right, trim_bottom) < _AUTO_TRIM_MIN_PIXELS:
            return image_bytes, identity

        cropped = img.crop((left, top, right, bottom))
        out = io.BytesIO()
        # PNG keeps the document text crisp and is universally accepted by
        # Claude Vision. We always normalize to PNG so the rest of the
        # pipeline can stop tracking the source media type internally.
        cropped.save(out, format="PNG")
        return out.getvalue(), {
            "offset_x": float(left),
            "offset_y": float(top),
            "original_width": float(original_width),
            "original_height": float(original_height),
            "trimmed_width": float(cropped.width),
            "trimmed_height": float(cropped.height),
            "trimmed": True,
        }
    except Exception:
        logger.exception("Failed to auto-trim image borders; using original bytes")
        try:
            img = Image.open(io.BytesIO(image_bytes))
            ow, oh = img.size
        except Exception:
            ow, oh = 0, 0
        return image_bytes, {
            "offset_x": 0.0,
            "offset_y": 0.0,
            "original_width": float(ow),
            "original_height": float(oh),
            "trimmed_width": float(ow),
            "trimmed_height": float(oh),
            "trimmed": False,
        }


def _build_intake_field_targets(extracted_data: dict) -> list[dict]:
    """Build per-section localization targets from intake-form extracted data.

    Each target provides the field identifier the synthesizer cites by, a
    short human-readable section label (so Claude knows what kind of block
    to look for), and a sample of the text Claude itself extracted (so the
    grounding in the image is unambiguous). Sections with no populated
    values are skipped — there is nothing to highlight for them.
    """
    if not isinstance(extracted_data, dict):
        return []

    targets: list[dict] = []

    demographics = extracted_data.get("demographics")
    if isinstance(demographics, dict):
        demo_summary_parts = [
            demographics.get("first_name"),
            demographics.get("last_name"),
            demographics.get("dob"),
            demographics.get("mrn"),
        ]
        demo_text = " ".join(p for p in demo_summary_parts if p)
        if demo_text:
            targets.append({
                "field_or_chunk_id": "demographics",
                "label": "Patient demographics block (name, DOB, MRN, address, phone)",
                "text": demo_text,
            })

    chief_concern = extracted_data.get("chief_concern")
    if chief_concern:
        targets.append({
            "field_or_chunk_id": "chief_concern",
            "label": "Chief concern / reason for visit",
            "text": str(chief_concern),
        })

    medications = extracted_data.get("current_medications") or []
    med_names = [
        m.get("name", "")
        for m in medications
        if isinstance(m, dict) and m.get("name")
    ]
    if med_names:
        targets.append({
            "field_or_chunk_id": "current_medications",
            "label": "Current medications list / table",
            "text": ", ".join(med_names),
        })

    allergies = extracted_data.get("allergies") or []
    substances = [
        a.get("substance", "")
        for a in allergies
        if isinstance(a, dict) and a.get("substance")
    ]
    if substances:
        targets.append({
            "field_or_chunk_id": "allergies",
            "label": "Allergies list / table",
            "text": ", ".join(substances),
        })

    problems = extracted_data.get("active_problems") or []
    conditions = [
        p.get("condition", "")
        for p in problems
        if isinstance(p, dict) and p.get("condition")
    ]
    if conditions:
        targets.append({
            "field_or_chunk_id": "active_problems",
            "label": "Active problems / problem list / past medical history",
            "text": ", ".join(conditions),
        })

    surgical = extracted_data.get("surgical_history") or []
    surgical_clean = [s for s in surgical if isinstance(s, str) and s]
    if surgical_clean:
        targets.append({
            "field_or_chunk_id": "surgical_history",
            "label": "Surgical history section",
            "text": "; ".join(surgical_clean),
        })

    family = extracted_data.get("family_history") or []
    family_entries = [
        f"{f.get('relation', '')} {f.get('condition', '')}".strip()
        for f in family
        if isinstance(f, dict)
    ]
    family_entries = [e for e in family_entries if e]
    if family_entries:
        targets.append({
            "field_or_chunk_id": "family_history",
            "label": "Family history section",
            "text": "; ".join(family_entries),
        })

    social = extracted_data.get("social_history")
    if isinstance(social, dict):
        social_parts = [f"{k}: {v}" for k, v in social.items() if v]
        if social_parts:
            targets.append({
                "field_or_chunk_id": "social_history",
                "label": "Social history section (tobacco, alcohol, exercise, occupation)",
                "text": "; ".join(social_parts),
            })

    return targets


def _bbox_dict_to_original_space(bbox: dict, trim_meta: dict) -> dict:
    """Translate a bbox produced against the trimmed image into original-image space.

    The frontend renders the original (untrimmed) document image, so every
    bbox we surface must use the original image's dimensions as its
    page_width/page_height and have x/y offsets shifted by the trim amount.
    """
    if not isinstance(bbox, dict) or not trim_meta.get("trimmed"):
        return bbox
    offset_x = float(trim_meta.get("offset_x", 0.0))
    offset_y = float(trim_meta.get("offset_y", 0.0))
    original_width = float(trim_meta.get("original_width", bbox.get("page_width", 0.0)))
    original_height = float(trim_meta.get("original_height", bbox.get("page_height", 0.0)))
    return {
        "page": int(bbox.get("page", 0) or 0),
        "x0": max(0.0, min(float(bbox.get("x0", 0.0)) + offset_x, original_width)),
        "y0": max(0.0, min(float(bbox.get("y0", 0.0)) + offset_y, original_height)),
        "x1": max(0.0, min(float(bbox.get("x1", 0.0)) + offset_x, original_width)),
        "y1": max(0.0, min(float(bbox.get("y1", 0.0)) + offset_y, original_height)),
        "page_width": original_width,
        "page_height": original_height,
    }


def _estimate_lab_bbox_from_image_text(
    result: dict,
    citation: dict,
    extracted_text: str,
    image_width: float,
    image_height: float,
    result_index: int,
    total_results: int,
) -> BoundingBox | None:
    """Estimate an image bbox from OCR text line position when exact OCR coords are unavailable."""
    if image_width <= 0 or image_height <= 0:
        return None

    lines = [line.strip() for line in (extracted_text or "").splitlines() if line.strip()]
    normalized_lines = [_normalize_text_for_bbox_search(line) for line in lines]

    target_index = -1
    if normalized_lines:
        # Prefer compact, row-like candidates before long quote strings.
        preferred_candidates = [
            f"{result.get('test_name', '')} {result.get('value', '')} {result.get('unit', '')}".strip(),
            f"{result.get('test_name', '')} {result.get('value', '')}".strip(),
            str(result.get("value", "")).strip(),
            str(result.get("test_name", "")).strip(),
            str(citation.get("quote_or_value", "")).strip(),
        ]
        for candidate in preferred_candidates:
            normalized_candidate = _normalize_text_for_bbox_search(candidate)
            if len(normalized_candidate) < 2:
                continue
            for i, normalized_line in enumerate(normalized_lines):
                if any(skip in normalized_line for skip in ("interpretation", "recommended", "released by", "lab director")):
                    continue
                if normalized_candidate in normalized_line:
                    target_index = i
                    break
            if target_index >= 0:
                break

    if target_index < 0:
        safe_total = max(total_results, 1)
        y_center_ratio = (result_index + 1) / (safe_total + 1)
    else:
        y_center_ratio = (target_index + 0.5) / max(len(lines), 1)

    # Keep a relatively broad horizontal band because line wraps vary by OCR engine.
    band_height = max(image_height * 0.055, 28.0)
    y_center = max(0.0, min(image_height, y_center_ratio * image_height))
    y0 = max(0.0, y_center - (band_height / 2.0))
    y1 = min(image_height, y_center + (band_height / 2.0))
    if y1 <= y0:
        y1 = min(image_height, y0 + 20.0)

    return BoundingBox(
        page=0,
        x0=image_width * 0.05,
        y0=y0,
        x1=image_width * 0.95,
        y1=y1,
        page_width=image_width,
        page_height=image_height,
    )


def _strip_json_fence(raw: str) -> str:
    """Strip optional markdown code fences from model output."""
    cleaned = raw.strip()
    if cleaned.startswith("```"):
        cleaned = cleaned.split("\n", 1)[1] if "\n" in cleaned else cleaned[3:]
        if cleaned.endswith("```"):
            cleaned = cleaned[:-3].strip()
    return cleaned


def _extract_first_json_object(raw: str) -> dict | None:
    """Leniently parse the first JSON object from model output."""
    cleaned = _strip_json_fence(raw)
    try:
        parsed = json.loads(cleaned)
        if isinstance(parsed, dict):
            return parsed
    except Exception:
        pass

    start = cleaned.find("{")
    end = cleaned.rfind("}")
    if start >= 0 and end > start:
        snippet = cleaned[start:end + 1]
        try:
            parsed = json.loads(snippet)
            if isinstance(parsed, dict):
                return parsed
        except Exception:
            return None
    return None


def _offset_bbox_map_to_page(
    bbox_map: dict[str, dict],
    offset_x: float,
    offset_y: float,
    page_width: float,
    page_height: float,
) -> dict[str, dict]:
    """Offset a bbox map from cropped-image space into full-page space."""
    out: dict[str, dict] = {}
    for field_id, bbox in (bbox_map or {}).items():
        if not isinstance(bbox, dict):
            continue
        out[field_id] = {
            "page": 0,
            "x0": max(0.0, min(float(bbox.get("x0", 0.0)) + offset_x, page_width)),
            "y0": max(0.0, min(float(bbox.get("y0", 0.0)) + offset_y, page_height)),
            "x1": max(0.0, min(float(bbox.get("x1", 0.0)) + offset_x, page_width)),
            "y1": max(0.0, min(float(bbox.get("y1", 0.0)) + offset_y, page_height)),
            "page_width": page_width,
            "page_height": page_height,
        }
    return out


def _sanitize_vision_bbox_map_for_results(
    vision_bbox_map: dict[str, dict],
    results: list[dict],
) -> dict[str, dict]:
    """Reject unreliable vision boxes (e.g., many fields mapped to same row)."""
    if not vision_bbox_map or not results:
        return vision_bbox_map or {}

    ordered_field_ids: list[str] = []
    for result in results:
        citation = result.get("source_citation") or {}
        field_id = str(citation.get("field_or_chunk_id", "")).strip()
        if field_id:
            ordered_field_ids.append(field_id)
    if len(ordered_field_ids) <= 1:
        return vision_bbox_map

    row_signatures: list[tuple[float, float, float, float]] = []
    y_centers: list[float] = []
    filtered: dict[str, dict] = {}
    for field_id in ordered_field_ids:
        bbox = vision_bbox_map.get(field_id)
        if not isinstance(bbox, dict):
            continue
        try:
            x0 = float(bbox.get("x0", 0.0))
            y0 = float(bbox.get("y0", 0.0))
            x1 = float(bbox.get("x1", 0.0))
            y1 = float(bbox.get("y1", 0.0))
        except (TypeError, ValueError):
            continue
        sig = (round(x0, 1), round(y0, 1), round(x1, 1), round(y1, 1))
        row_signatures.append(sig)
        y_centers.append((y0 + y1) / 2.0)
        filtered[field_id] = bbox

    if len(filtered) <= 1:
        return filtered

    unique_rows = len(set(row_signatures))
    unique_y_bands = len(set(round(y / 6.0) for y in y_centers))
    expected = len(filtered)
    has_non_monotonic_rows = any(y_centers[i] + 3.0 < y_centers[i - 1] for i in range(1, len(y_centers)))
    if unique_rows < expected or unique_y_bands < expected or has_non_monotonic_rows:
        logger.warning(
            "vision bbox map rejected: expected=%d unique_rows=%d unique_y_bands=%d non_monotonic=%s",
            expected,
            unique_rows,
            unique_y_bands,
            has_non_monotonic_rows,
        )
        return {}

    return filtered


def _estimate_table_row_bbox(
    table_bbox: dict,
    row_index: int,
    row_count: int,
    page_width: float,
    page_height: float,
) -> dict | None:
    """Estimate a row bbox inside a lab-results table by row order."""
    if row_count <= 0:
        return None
    try:
        tx0 = float(table_bbox.get("x0", 0.0))
        ty0 = float(table_bbox.get("y0", 0.0))
        tx1 = float(table_bbox.get("x1", 0.0))
        ty1 = float(table_bbox.get("y1", 0.0))
    except (TypeError, ValueError):
        return None
    if tx1 <= tx0 or ty1 <= ty0:
        return None

    width = tx1 - tx0
    height = ty1 - ty0
    # Typical lab table: title bar + header row + N result rows + interpretation/footer.
    data_start = ty0 + (0.26 * height)
    data_end = ty0 + (0.72 * height)
    if data_end <= data_start:
        return None
    row_height = (data_end - data_start) / row_count
    y0 = data_start + (row_index * row_height) + (0.10 * row_height)
    y1 = data_start + ((row_index + 1) * row_height) - (0.10 * row_height)
    x0 = tx0 + (0.02 * width)
    x1 = tx1 - (0.02 * width)

    y0 = max(0.0, min(y0, page_height))
    y1 = max(0.0, min(y1, page_height))
    x0 = max(0.0, min(x0, page_width))
    x1 = max(0.0, min(x1, page_width))
    if y1 <= y0 or x1 <= x0:
        return None
    return {
        "page": 0,
        "x0": x0,
        "y0": y0,
        "x1": x1,
        "y1": y1,
        "page_width": page_width,
        "page_height": page_height,
    }


def _slugify_field_id(value: str) -> str:
    """Normalize a field identifier to snake_case style."""
    cleaned = re.sub(r"[^a-zA-Z0-9]+", "_", str(value or "").strip().lower())
    cleaned = re.sub(r"_+", "_", cleaned).strip("_")
    return cleaned


def _sanitize_lab_response_payload(response: dict, document_id: str) -> dict:
    """Normalize Claude lab payload so schema-required citation fields are present."""
    if not isinstance(response, dict):
        return {"results": []}

    results = response.get("results")
    if not isinstance(results, list):
        response["results"] = []
        return response

    for index, result in enumerate(results):
        if not isinstance(result, dict):
            continue
        test_name = str(result.get("test_name") or "").strip()
        value = str(result.get("value") or "").strip()
        citation = result.get("source_citation")
        if not isinstance(citation, dict):
            citation = {}
            result["source_citation"] = citation

        source_id = str(citation.get("source_id") or "").strip()
        if not source_id:
            citation["source_id"] = document_id

        source_type = str(citation.get("source_type") or "").strip()
        if source_type not in {"lab_pdf", "intake_form", "guideline"}:
            citation["source_type"] = "lab_pdf"

        field_id = str(citation.get("field_or_chunk_id") or "").strip()
        if not field_id:
            base = _slugify_field_id(test_name) or f"lab_result_{index + 1}"
            citation["field_or_chunk_id"] = f"{base}_result"

        quote = str(citation.get("quote_or_value") or "").strip()
        if not quote:
            citation["quote_or_value"] = f"{test_name} {value}".strip() or f"Lab result {index + 1}"

        if citation.get("page_or_section") is None:
            citation["page_or_section"] = 1

    return response


def _enrich_citation_with_bbox(citation_dict: dict, page_words: list[dict]) -> dict:
    """Add bbox to a citation dict if the quote can be located in the PDF."""
    quote = citation_dict.get("quote_or_value", "")
    bbox = _find_bbox_for_quote(quote, page_words)
    if bbox:
        citation_dict["bbox"] = bbox.model_dump()
    return citation_dict


class DocumentExtractor:
    """Extracts structured data from PDFs and images using pdfplumber and Claude."""

    def __init__(self, anthropic_api_key: str) -> None:
        self._client = anthropic.Anthropic(api_key=anthropic_api_key)

    def extract_lab(
        self,
        file_bytes: bytes,
        document_id: str,
        media_type: str = "application/pdf",
    ) -> LabReport | None:
        """Extract lab results from a PDF or image and return a LabReport, or None on failure."""
        try:
            is_image = _is_image_media_type(media_type)
            image_dimensions: tuple[float, float] | None = None
            # Bytes + media type used for every Vision call. For images we
            # auto-trim uniform borders first so Claude's internal downscale
            # has more useful pixels to work with; the trim metadata lets us
            # translate any bbox returned by Vision back into the original
            # image's coordinate space (which is what the UI renders against).
            vision_bytes = file_bytes
            vision_media_type = media_type
            trim_meta: dict = {
                "offset_x": 0.0,
                "offset_y": 0.0,
                "trimmed": False,
            }

            if is_image:
                text = self._extract_text_from_image(file_bytes, media_type)
                page_words = _extract_page_words_from_image(file_bytes)
                image_dimensions = _extract_image_dimensions(file_bytes)
                vision_bytes, trim_meta = _auto_trim_image_borders(file_bytes)
                if trim_meta.get("trimmed"):
                    vision_media_type = "image/png"
                    logger.info(
                        "Auto-trimmed image borders before vision",
                        extra={
                            "document_id": document_id,
                            "offset_x": trim_meta.get("offset_x"),
                            "offset_y": trim_meta.get("offset_y"),
                            "trimmed_width": trim_meta.get("trimmed_width"),
                            "trimmed_height": trim_meta.get("trimmed_height"),
                        },
                    )
            else:
                page_words = _extract_page_words(file_bytes)
                text = self._extract_text_from_pdf(file_bytes)

            response = self._call_claude(LAB_SYSTEM_PROMPT, text)
            response = _sanitize_lab_response_payload(response, document_id)

            # Enrich each result's citation with bbox
            results = response.get("results", [])
            vision_bbox_map: dict[str, dict] = {}
            table_bbox: dict | None = None
            table_crop: tuple[bytes, float, float] | None = None
            if is_image and image_dimensions is not None and results:
                image_width, image_height = image_dimensions
                # All vision calls use trimmed bytes/dimensions. The bbox
                # returned by Vision lives in trimmed-image space; we shift
                # back to original-image space below via trim_meta.
                trimmed_width = float(trim_meta.get("trimmed_width", image_width))
                trimmed_height = float(trim_meta.get("trimmed_height", image_height))
                table_bbox_trimmed = self._extract_lab_table_bbox_from_image_with_vision(
                    file_bytes=vision_bytes,
                    media_type=vision_media_type,
                    image_width=trimmed_width,
                    image_height=trimmed_height,
                )
                if table_bbox_trimmed:
                    table_crop = self._crop_image_to_bbox(vision_bytes, table_bbox_trimmed)
                    if table_crop is not None:
                        cropped_bytes, cropped_width, cropped_height = table_crop
                        local_boxes = self._extract_lab_bboxes_from_image_with_vision(
                            file_bytes=cropped_bytes,
                            media_type=vision_media_type,
                            results=results,
                            image_width=cropped_width,
                            image_height=cropped_height,
                        )
                        vision_bbox_map = _offset_bbox_map_to_page(
                            local_boxes,
                            offset_x=float(table_bbox_trimmed["x0"]) + float(trim_meta.get("offset_x", 0.0)),
                            offset_y=float(table_bbox_trimmed["y0"]) + float(trim_meta.get("offset_y", 0.0)),
                            page_width=image_width,
                            page_height=image_height,
                        )
                # table_bbox is what later fallbacks consume; keep it in
                # ORIGINAL-image space so _estimate_table_row_bbox produces
                # rows that line up with the rendered (untrimmed) image.
                if table_bbox_trimmed:
                    table_bbox = {
                        "x0": float(table_bbox_trimmed["x0"]) + float(trim_meta.get("offset_x", 0.0)),
                        "y0": float(table_bbox_trimmed["y0"]) + float(trim_meta.get("offset_y", 0.0)),
                        "x1": float(table_bbox_trimmed["x1"]) + float(trim_meta.get("offset_x", 0.0)),
                        "y1": float(table_bbox_trimmed["y1"]) + float(trim_meta.get("offset_y", 0.0)),
                    }
                if not vision_bbox_map:
                    local_boxes = self._extract_lab_bboxes_from_image_with_vision(
                        file_bytes=vision_bytes,
                        media_type=vision_media_type,
                        results=results,
                        image_width=trimmed_width,
                        image_height=trimmed_height,
                    )
                    vision_bbox_map = {
                        field_id: _bbox_dict_to_original_space(bbox, trim_meta)
                        for field_id, bbox in (local_boxes or {}).items()
                    }
            vision_bbox_map = _sanitize_vision_bbox_map_for_results(vision_bbox_map, results)
            if is_image and image_dimensions is not None and results:
                image_width, image_height = image_dimensions
                trimmed_width = float(trim_meta.get("trimmed_width", image_width))
                trimmed_height = float(trim_meta.get("trimmed_height", image_height))
                if len(results) <= _MAX_RESULTS_FOR_SINGLE_ROW_VISION:
                    for result in results:
                        citation = result.get("source_citation") or {}
                        field_id = str(citation.get("field_or_chunk_id", "")).strip()
                        if not field_id:
                            continue

                        single_bbox: dict | None = None
                        # Prefer single-target detection inside cropped results table ROI when available.
                        if table_bbox is not None and table_crop is not None:
                            cropped_bytes, cropped_width, cropped_height = table_crop
                            local_single = self._extract_single_lab_bbox_from_image_with_vision(
                                file_bytes=cropped_bytes,
                                media_type=vision_media_type,
                                test_name=str(result.get("test_name", "")),
                                value=str(result.get("value", "")),
                                unit=str(result.get("unit", "")),
                                quote_or_value=str(citation.get("quote_or_value", "")),
                                image_width=cropped_width,
                                image_height=cropped_height,
                            )
                            if local_single:
                                # table_bbox is already in original-image
                                # space (we shifted it after the trim above),
                                # so cropped-space → original is a single
                                # offset by table_bbox's top-left.
                                mapped = _offset_bbox_map_to_page(
                                    {"_single": local_single},
                                    offset_x=float(table_bbox["x0"]),
                                    offset_y=float(table_bbox["y0"]),
                                    page_width=image_width,
                                    page_height=image_height,
                                )
                                single_bbox = mapped.get("_single")

                        if single_bbox is None:
                            local_single = self._extract_single_lab_bbox_from_image_with_vision(
                                file_bytes=vision_bytes,
                                media_type=vision_media_type,
                                test_name=str(result.get("test_name", "")),
                                value=str(result.get("value", "")),
                                unit=str(result.get("unit", "")),
                                quote_or_value=str(citation.get("quote_or_value", "")),
                                image_width=trimmed_width,
                                image_height=trimmed_height,
                            )
                            if local_single:
                                single_bbox = _bbox_dict_to_original_space(local_single, trim_meta)
                        if single_bbox:
                            vision_bbox_map[field_id] = single_bbox
                else:
                    logger.info(
                        "Skipping per-row vision bbox refinement for large image lab result set",
                        extra={"result_count": len(results)},
                    )
            for index, result in enumerate(results):
                if "source_citation" not in result:
                    continue
                citation = result["source_citation"]

                if page_words:
                    _enrich_citation_with_bbox(citation, page_words)
                    if not citation.get("bbox"):
                        for candidate in _iter_lab_bbox_search_candidates(result, citation):
                            if len(candidate) < 2:
                                continue
                            bbox = _find_bbox_for_quote(candidate, page_words)
                            if bbox:
                                citation["bbox"] = bbox.model_dump()
                                break

                # Vision-based image bbox fallback (higher precision than line-position heuristic).
                field_id = str(citation.get("field_or_chunk_id", "")).strip()
                if is_image and not citation.get("bbox") and field_id in vision_bbox_map:
                    citation["bbox"] = vision_bbox_map[field_id]

                # Deterministic table-row fallback: keep cites separated by row order.
                if is_image and not citation.get("bbox") and image_dimensions is not None and table_bbox is not None:
                    row_bbox = _estimate_table_row_bbox(
                        table_bbox=table_bbox,
                        row_index=index,
                        row_count=max(len(results), 1),
                        page_width=image_dimensions[0],
                        page_height=image_dimensions[1],
                    )
                    if row_bbox:
                        citation["bbox"] = row_bbox

                # Heuristic image fallback: derive line-position bbox from extracted text.
                if is_image and not citation.get("bbox") and image_dimensions is not None:
                    fallback_bbox = _estimate_lab_bbox_from_image_text(
                        result=result,
                        citation=citation,
                        extracted_text=text,
                        image_width=image_dimensions[0],
                        image_height=image_dimensions[1],
                        result_index=index,
                        total_results=len(results),
                    )
                    if fallback_bbox:
                        citation["bbox"] = fallback_bbox.model_dump()

            return self._parse_lab_response(response, document_id)
        except Exception:
            logger.exception("Failed to extract lab results", extra={"document_id": document_id})
            return None

    def _extract_single_lab_bbox_from_image_with_vision(
        self,
        file_bytes: bytes,
        media_type: str,
        test_name: str,
        value: str,
        unit: str,
        quote_or_value: str,
        image_width: float,
        image_height: float,
    ) -> dict | None:
        """Locate one specific lab result row bbox in an image."""
        if image_width <= 0 or image_height <= 0:
            return None
        claude_media_type = _normalize_media_type_for_claude(media_type)
        b64_data = base64.standard_b64encode(file_bytes).decode("ascii")
        prompt = (
            "Locate exactly one result row in this lab report image.\n"
            "The row must match this target:\n"
            f'- test_name: "{test_name}"\n'
            f'- value: "{value}"\n'
            f'- unit: "{unit}"\n'
            f'- quote_or_value: "{quote_or_value}"\n'
            "Return a tight bbox around only that row's cells/text, not table headers.\n"
            "If uncertain, return null.\n"
            'Return JSON only: {"bbox":{"x0":number,"y0":number,"x1":number,"y1":number} | null}\n'
            f"Image size (pixels): width={int(image_width)}, height={int(image_height)}."
        )
        try:
            message = self._client.messages.create(
                model="claude-sonnet-4-20250514",
                max_tokens=500,
                system="You localize a specific row in medical lab images. Return strict JSON only.",
                messages=[
                    {
                        "role": "user",
                        "content": [
                            {
                                "type": "image",
                                "source": {
                                    "type": "base64",
                                    "media_type": claude_media_type,
                                    "data": b64_data,
                                },
                            },
                            {"type": "text", "text": prompt},
                        ],
                    }
                ],
            )
            raw = message.content[0].text if message.content else ""
            parsed = _extract_first_json_object(raw) or {}
            bbox = parsed.get("bbox")
            if not isinstance(bbox, dict):
                return None
            x0 = max(0.0, min(float(bbox.get("x0", 0.0)), image_width))
            y0 = max(0.0, min(float(bbox.get("y0", 0.0)), image_height))
            x1 = max(0.0, min(float(bbox.get("x1", 0.0)), image_width))
            y1 = max(0.0, min(float(bbox.get("y1", 0.0)), image_height))
            if x1 <= x0 or y1 <= y0:
                return None
            return {
                "page": 0,
                "x0": x0,
                "y0": y0,
                "x1": x1,
                "y1": y1,
                "page_width": image_width,
                "page_height": image_height,
            }
        except Exception:
            logger.exception("Vision single-row bbox extraction failed")
            return None

    def _crop_image_to_bbox(self, image_bytes: bytes, bbox: dict) -> tuple[bytes, float, float] | None:
        """Crop image bytes to bbox and return (png_bytes, width, height)."""
        try:
            img = Image.open(io.BytesIO(image_bytes))
            x0 = max(0, int(float(bbox.get("x0", 0))))
            y0 = max(0, int(float(bbox.get("y0", 0))))
            x1 = min(img.width, int(float(bbox.get("x1", img.width))))
            y1 = min(img.height, int(float(bbox.get("y1", img.height))))
            if x1 <= x0 or y1 <= y0:
                return None
            cropped = img.crop((x0, y0, x1, y1))
            out = io.BytesIO()
            cropped.save(out, format="PNG")
            return out.getvalue(), float(cropped.width), float(cropped.height)
        except Exception:
            logger.exception("Failed to crop image for table ROI bbox")
            return None

    def _extract_lab_table_bbox_from_image_with_vision(
        self,
        file_bytes: bytes,
        media_type: str,
        image_width: float,
        image_height: float,
    ) -> dict | None:
        """Locate the lab-results table region in an image."""
        claude_media_type = _normalize_media_type_for_claude(media_type)
        b64_data = base64.standard_b64encode(file_bytes).decode("ascii")
        prompt = (
            "Locate ONLY the rectangular results table that contains columns like TEST/RESULT/FLAG/REFERENCE/UNITS. "
            "Exclude headers, demographics, and footer/signature text.\n"
            "Return JSON only: "
            '{"table_bbox":{"x0":number,"y0":number,"x1":number,"y1":number} | null}\n'
            f"Image size (pixels): width={int(image_width)}, height={int(image_height)}."
        )
        try:
            message = self._client.messages.create(
                model="claude-sonnet-4-20250514",
                max_tokens=500,
                system="You detect table coordinates in medical images. Return strict JSON only.",
                messages=[
                    {
                        "role": "user",
                        "content": [
                            {
                                "type": "image",
                                "source": {
                                    "type": "base64",
                                    "media_type": claude_media_type,
                                    "data": b64_data,
                                },
                            },
                            {"type": "text", "text": prompt},
                        ],
                    }
                ],
            )
            raw = message.content[0].text if message.content else ""
            parsed = _extract_first_json_object(raw) or {}
            bbox = parsed.get("table_bbox")
            if not isinstance(bbox, dict):
                return None
            x0 = max(0.0, min(float(bbox.get("x0", 0.0)), image_width))
            y0 = max(0.0, min(float(bbox.get("y0", 0.0)), image_height))
            x1 = max(0.0, min(float(bbox.get("x1", 0.0)), image_width))
            y1 = max(0.0, min(float(bbox.get("y1", 0.0)), image_height))
            if x1 <= x0 or y1 <= y0:
                return None
            return {"x0": x0, "y0": y0, "x1": x1, "y1": y1}
        except Exception:
            logger.exception("Vision table ROI extraction failed for lab image")
            return None

    def _extract_lab_bboxes_from_image_with_vision(
        self,
        file_bytes: bytes,
        media_type: str,
        results: list[dict],
        image_width: float,
        image_height: float,
    ) -> dict[str, dict]:
        """Ask Claude Vision to locate each lab result row in image coordinates."""
        if not results or image_width <= 0 or image_height <= 0:
            return {}

        targets: list[dict] = []
        for result in results:
            citation = result.get("source_citation") or {}
            field_id = str(citation.get("field_or_chunk_id", "")).strip()
            if not field_id:
                continue
            targets.append({
                "field_or_chunk_id": field_id,
                "test_name": str(result.get("test_name", "")).strip(),
                "value": str(result.get("value", "")).strip(),
                "unit": str(result.get("unit", "")).strip(),
                "quote_or_value": str(citation.get("quote_or_value", "")).strip(),
            })
        if not targets:
            return {}

        claude_media_type = _normalize_media_type_for_claude(media_type)
        b64_data = base64.standard_b64encode(file_bytes).decode("ascii")

        prompt = (
            "Find the bounding box for each requested lab result in the attached clinical image. "
            "Return JSON only in this shape:\n"
            '{"boxes":[{"field_or_chunk_id":"string","bbox":{"x0":number,"y0":number,"x1":number,"y1":number} | null}]}\n'
            f"Image size (pixels): width={int(image_width)}, height={int(image_height)}.\n"
            "Coordinates must be in original image pixel space with origin at top-left.\n"
            "Choose the row containing BOTH the test name and numeric value.\n"
            "Do NOT return section headers (for example, rows like 'HBA1C & DIABETES MONITORING') "
            "and do NOT return footer/signature blocks.\n"
            "Return a tight box around the result row text/cells only.\n"
            "Set bbox to null if you cannot confidently locate it.\n"
            f"Targets:\n{json.dumps(targets, ensure_ascii=True)}"
        )

        try:
            message = self._client.messages.create(
                model="claude-sonnet-4-20250514",
                max_tokens=1200,
                system=(
                    "You locate coordinates in clinical document images. "
                    "Return strictly valid JSON, no prose."
                ),
                messages=[
                    {
                        "role": "user",
                        "content": [
                            {
                                "type": "image",
                                "source": {
                                    "type": "base64",
                                    "media_type": claude_media_type,
                                    "data": b64_data,
                                },
                            },
                            {"type": "text", "text": prompt},
                        ],
                    }
                ],
            )
            raw = message.content[0].text if message.content else ""
            parsed = _extract_first_json_object(raw) or {}
        except Exception:
            logger.exception("Vision bbox extraction failed for lab image")
            return {}

        boxes = parsed.get("boxes", []) if isinstance(parsed, dict) else []
        out: dict[str, dict] = {}
        for entry in boxes:
            if not isinstance(entry, dict):
                continue
            field_id = str(entry.get("field_or_chunk_id", "")).strip()
            bbox = entry.get("bbox")
            if not field_id or not isinstance(bbox, dict):
                continue
            try:
                x0 = max(0.0, min(float(bbox.get("x0", 0.0)), image_width))
                y0 = max(0.0, min(float(bbox.get("y0", 0.0)), image_height))
                x1 = max(0.0, min(float(bbox.get("x1", 0.0)), image_width))
                y1 = max(0.0, min(float(bbox.get("y1", 0.0)), image_height))
            except (TypeError, ValueError):
                continue
            if x1 <= x0 or y1 <= y0:
                continue
            out[field_id] = {
                "page": 0,
                "x0": x0,
                "y0": y0,
                "x1": x1,
                "y1": y1,
                "page_width": image_width,
                "page_height": image_height,
            }
        return out

    def extract_intake(
        self,
        file_bytes: bytes,
        document_id: str,
        media_type: str = "application/pdf",
    ) -> IntakeForm | None:
        """Extract intake form data from a PDF or image and return an IntakeForm, or None on failure."""
        try:
            is_image = _is_image_media_type(media_type)

            if is_image:
                text = self._extract_text_from_image(file_bytes, media_type)
                page_words = _extract_page_words_from_image(file_bytes)
            else:
                page_words = _extract_page_words(file_bytes)
                text = self._extract_text_from_pdf(file_bytes)

            response = self._call_claude(INTAKE_SYSTEM_PROMPT, text)

            # Enrich the top-level citation with bbox
            if page_words and "source_citation" in response:
                _enrich_citation_with_bbox(response["source_citation"], page_words)

            return self._parse_intake_response(response, document_id)
        except Exception:
            logger.exception("Failed to extract intake form", extra={"document_id": document_id})
            return None

    def extract_intake_field_bboxes(
        self,
        file_bytes: bytes,
        media_type: str,
        extracted_data: dict,
    ) -> dict[str, dict]:
        """Locate per-field bounding boxes for an image intake form via Claude Vision.

        Mirrors the lab path: auto-trim uniform borders before the Vision call
        so Claude's internal preprocessing keeps coordinate stability, then
        translate every returned bbox back into the original image's
        coordinate space (which is what the UI renders against).

        Returns a mapping of `field_or_chunk_id` → bbox dict in original-image
        space. Empty dict on PDFs, on extraction failure, or when Vision
        cannot confidently locate any field. Never raises.
        """
        if not _is_image_media_type(media_type):
            return {}

        targets = _build_intake_field_targets(extracted_data)
        if not targets:
            return {}

        try:
            image_width, image_height = _extract_image_dimensions(file_bytes)
        except Exception:
            logger.exception("Failed to read intake image dimensions for bbox detection")
            return {}
        if image_width <= 0 or image_height <= 0:
            return {}

        vision_bytes, trim_meta = _auto_trim_image_borders(file_bytes)
        vision_media_type = "image/png" if trim_meta.get("trimmed") else media_type
        trimmed_width = float(trim_meta.get("trimmed_width", image_width))
        trimmed_height = float(trim_meta.get("trimmed_height", image_height))

        local_boxes = self._extract_intake_field_bboxes_with_vision(
            file_bytes=vision_bytes,
            media_type=vision_media_type,
            targets=targets,
            image_width=trimmed_width,
            image_height=trimmed_height,
        )
        if not local_boxes:
            return {}

        return {
            field_id: _bbox_dict_to_original_space(bbox, trim_meta)
            for field_id, bbox in local_boxes.items()
        }

    def _extract_intake_field_bboxes_with_vision(
        self,
        file_bytes: bytes,
        media_type: str,
        targets: list[dict],
        image_width: float,
        image_height: float,
    ) -> dict[str, dict]:
        """Ask Claude Vision to locate each intake-form section bbox."""
        if not targets or image_width <= 0 or image_height <= 0:
            return {}

        claude_media_type = _normalize_media_type_for_claude(media_type)
        b64_data = base64.standard_b64encode(file_bytes).decode("ascii")

        prompt = (
            "Find the bounding box for each requested intake-form section in the attached "
            "patient intake document image.\n"
            "Return JSON only in this shape:\n"
            '{"boxes":[{"field_or_chunk_id":"string","bbox":{"x0":number,"y0":number,"x1":number,"y1":number} | null}]}\n'
            f"Image size (pixels): width={int(image_width)}, height={int(image_height)}.\n"
            "Coordinates must be in original image pixel space with origin at top-left.\n"
            "Each target gives a section label and a sample of the text it contains. "
            "Return a tight bbox around the entire section (heading + values), not just one row, "
            "so the highlight visually points the clinician at the right block of the form.\n"
            "Set bbox to null if you cannot confidently locate the section.\n"
            f"Targets:\n{json.dumps(targets, ensure_ascii=True)}"
        )

        try:
            message = self._client.messages.create(
                model="claude-sonnet-4-20250514",
                max_tokens=1500,
                system=(
                    "You locate section coordinates in clinical intake forms. "
                    "Return strictly valid JSON, no prose."
                ),
                messages=[
                    {
                        "role": "user",
                        "content": [
                            {
                                "type": "image",
                                "source": {
                                    "type": "base64",
                                    "media_type": claude_media_type,
                                    "data": b64_data,
                                },
                            },
                            {"type": "text", "text": prompt},
                        ],
                    }
                ],
            )
            raw = message.content[0].text if message.content else ""
            parsed = _extract_first_json_object(raw) or {}
        except Exception:
            logger.exception("Vision intake-field bbox extraction failed")
            return {}

        boxes = parsed.get("boxes", []) if isinstance(parsed, dict) else []
        out: dict[str, dict] = {}
        for entry in boxes:
            if not isinstance(entry, dict):
                continue
            field_id = str(entry.get("field_or_chunk_id", "")).strip()
            bbox = entry.get("bbox")
            if not field_id or not isinstance(bbox, dict):
                continue
            try:
                x0 = max(0.0, min(float(bbox.get("x0", 0.0)), image_width))
                y0 = max(0.0, min(float(bbox.get("y0", 0.0)), image_height))
                x1 = max(0.0, min(float(bbox.get("x1", 0.0)), image_width))
                y1 = max(0.0, min(float(bbox.get("y1", 0.0)), image_height))
            except (TypeError, ValueError):
                continue
            if x1 <= x0 or y1 <= y0:
                continue
            out[field_id] = {
                "page": 0,
                "x0": x0,
                "y0": y0,
                "x1": x1,
                "y1": y1,
                "page_width": image_width,
                "page_height": image_height,
            }
        return out

    def _extract_text_from_pdf(self, pdf_bytes: bytes) -> str:
        """Extract text from PDF using pdfplumber, falling back to Claude Vision if sparse."""
        text = ""
        with pdfplumber.open(io.BytesIO(pdf_bytes)) as pdf:
            for page in pdf.pages:
                page_text = page.extract_text()
                if page_text:
                    text += page_text + "\n"

        if len(text.strip()) < _MIN_TEXT_LENGTH:
            logger.info("pdfplumber extracted insufficient text (%d chars), falling back to vision", len(text.strip()))
            return self._extract_with_vision_pdf(pdf_bytes)

        return text.strip()

    def _extract_text_from_image(self, image_bytes: bytes, media_type: str) -> str:
        """Send an image to Claude Vision for OCR text extraction."""
        b64_data = base64.standard_b64encode(image_bytes).decode("ascii")
        claude_media_type = _normalize_media_type_for_claude(media_type)

        message = self._client.messages.create(
            model="claude-sonnet-4-20250514",
            max_tokens=4096,
            messages=[
                {
                    "role": "user",
                    "content": [
                        {
                            "type": "image",
                            "source": {
                                "type": "base64",
                                "media_type": claude_media_type,
                                "data": b64_data,
                            },
                        },
                        {
                            "type": "text",
                            "text": "Extract all visible text from this clinical document image. Return only the raw text content, preserving the layout as much as possible.",
                        },
                    ],
                }
            ],
        )

        return message.content[0].text

    def _extract_with_vision_pdf(self, pdf_bytes: bytes) -> str:
        """Send PDF to Claude Vision as a base64 document for OCR extraction."""
        b64_data = base64.standard_b64encode(pdf_bytes).decode("ascii")

        message = self._client.messages.create(
            model="claude-sonnet-4-20250514",
            max_tokens=4096,
            messages=[
                {
                    "role": "user",
                    "content": [
                        {
                            "type": "document",
                            "source": {
                                "type": "base64",
                                "media_type": "application/pdf",
                                "data": b64_data,
                            },
                        },
                        {
                            "type": "text",
                            "text": "Extract all visible text from this document. Return only the raw text content, preserving the layout as much as possible.",
                        },
                    ],
                }
            ],
        )

        return message.content[0].text

    def _call_claude(self, system: str, text: str) -> dict:
        """Call Claude for structured extraction and return parsed JSON."""
        message = self._client.messages.create(
            model="claude-sonnet-4-20250514",
            max_tokens=4096,
            system=system,
            messages=[
                {
                    "role": "user",
                    "content": text,
                }
            ],
        )

        raw = message.content[0].text.strip()
        # Strip markdown code fences if present
        if raw.startswith("```"):
            raw = raw.split("\n", 1)[1] if "\n" in raw else raw[3:]
            if raw.endswith("```"):
                raw = raw[:-3].strip()
        return json.loads(raw)

    def _parse_lab_response(self, response: dict, document_id: str) -> LabReport | None:
        """Parse a Claude JSON response into a LabReport, or None if invalid."""
        try:
            return LabReport(
                results=response["results"],
                source_document_id=document_id,
            )
        except Exception as exc:
            logger.warning(
                "Failed to parse lab response: %s | raw response keys: %s | first result: %s",
                exc,
                list(response.keys()),
                response.get("results", [{}])[0] if response.get("results") else "no results",
                extra={"document_id": document_id},
            )
            return None

    def _parse_intake_response(self, response: dict, document_id: str) -> IntakeForm | None:
        """Parse a Claude JSON response into an IntakeForm, or None if invalid."""
        try:
            return IntakeForm(
                demographics=response["demographics"],
                chief_concern=response["chief_concern"],
                current_medications=response["current_medications"],
                allergies=response["allergies"],
                active_problems=response.get("active_problems", []),
                surgical_history=response.get("surgical_history", []),
                social_history=response.get("social_history"),
                family_history=response["family_history"],
                source_citation=response["source_citation"],
                source_document_id=document_id,
            )
        except Exception as exc:
            logger.warning(
                "Failed to parse intake response: %s | raw response keys: %s",
                exc,
                list(response.keys()),
                extra={"document_id": document_id},
            )
            return None


def compute_extraction_confidence(data: dict | None, doc_type: str | None) -> float | None:
    """Compute a 0–1 confidence score for an extraction result based on field-fill rate.

    The score reflects how completely the document was parsed — it does NOT assess
    clinical accuracy. A score of 1.0 means every key field was populated; 0.0 means
    the extraction produced no usable data.

    Rules:
    - ``lab_pdf``:    fraction of results that have both ``test_name`` and ``value``.
    - ``intake_form``: fraction of six key fields that are non-null/non-empty:
                        chief_concern, demographics.first_name, demographics.last_name,
                        demographics.dob, current_medications (any), active_problems (any).
    - Unknown or None doc_type → returns None (not applicable).
    - data is None → returns 0.0 (extraction produced nothing).
    """
    if data is None:
        return 0.0

    if doc_type == "lab_pdf":
        results = data.get("results", [])
        if not results:
            return 0.0
        filled = sum(
            1 for r in results
            if r.get("test_name") and r.get("value") is not None and r.get("value") != ""
        )
        return round(filled / len(results), 3)

    if doc_type == "intake_form":
        demographics = data.get("demographics") or {}
        scored: list[bool] = [
            bool(data.get("chief_concern")),
            bool(demographics.get("first_name")),
            bool(demographics.get("last_name")),
            bool(demographics.get("dob")),
            bool(data.get("current_medications")),   # truthy when list is non-empty
            bool(data.get("active_problems")),
        ]
        return round(sum(scored) / len(scored), 3)

    return None


# Backwards-compatible alias
PdfExtractor = DocumentExtractor

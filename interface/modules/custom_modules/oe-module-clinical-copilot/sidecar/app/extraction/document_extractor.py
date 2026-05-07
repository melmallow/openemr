"""Document extraction module supporting PDFs and images via pdfplumber and Claude Vision."""

import base64
import io
import json
import logging

import anthropic
import pdfplumber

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


def _find_bbox_for_quote(quote: str, page_words: list[dict]) -> BoundingBox | None:
    """Search page words for a substring match and return the enclosing bounding box."""
    if not quote or not quote.strip():
        return None

    needle = quote.lower().strip()

    for page in page_words:
        words = page["words"]
        if not words:
            continue

        # Build a running text with word indices so we can map character offsets back to words
        running_text = ""
        word_spans: list[tuple[int, int, int]] = []  # (char_start, char_end, word_index)
        for wi, w in enumerate(words):
            char_start = len(running_text)
            running_text += w["text"].lower()
            char_end = len(running_text)
            word_spans.append((char_start, char_end, wi))
            running_text += " "  # space between words

        # Search for the needle in the running text
        pos = running_text.find(needle)
        if pos == -1:
            continue

        # Find which words overlap with the matched range
        match_end = pos + len(needle)
        x0, y0, x1, y1 = float("inf"), float("inf"), 0.0, 0.0
        for char_start, char_end, wi in word_spans:
            if char_end > pos and char_start < match_end:
                w = words[wi]
                x0 = min(x0, float(w["x0"]))
                y0 = min(y0, float(w["top"]))
                x1 = max(x1, float(w["x1"]))
                y1 = max(y1, float(w["bottom"]))

        if x0 < float("inf"):
            return BoundingBox(
                page=page["page_index"],
                x0=x0,
                y0=y0,
                x1=x1,
                y1=y1,
                page_width=page["width"],
                page_height=page["height"],
            )

    return None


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

            if is_image:
                text = self._extract_text_from_image(file_bytes, media_type)
                page_words: list[dict] = []
            else:
                page_words = _extract_page_words(file_bytes)
                text = self._extract_text_from_pdf(file_bytes)

            response = self._call_claude(LAB_SYSTEM_PROMPT, text)

            # Enrich each result's citation with bbox (PDF only)
            if page_words:
                for result in response.get("results", []):
                    if "source_citation" in result:
                        _enrich_citation_with_bbox(result["source_citation"], page_words)
                        # Fallback: search for the raw value when quote didn't match
                        if not result["source_citation"].get("bbox"):
                            value = result.get("value", "")
                            if value and len(value) >= 2:
                                bbox = _find_bbox_for_quote(value, page_words)
                                if bbox:
                                    result["source_citation"]["bbox"] = bbox.model_dump()

            return self._parse_lab_response(response, document_id)
        except Exception:
            logger.exception("Failed to extract lab results", extra={"document_id": document_id})
            return None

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
                page_words: list[dict] = []
            else:
                page_words = _extract_page_words(file_bytes)
                text = self._extract_text_from_pdf(file_bytes)

            response = self._call_claude(INTAKE_SYSTEM_PROMPT, text)

            # Enrich the top-level citation with bbox (PDF only)
            if page_words and "source_citation" in response:
                _enrich_citation_with_bbox(response["source_citation"], page_words)

            return self._parse_intake_response(response, document_id)
        except Exception:
            logger.exception("Failed to extract intake form", extra={"document_id": document_id})
            return None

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


# Backwards-compatible alias
PdfExtractor = DocumentExtractor

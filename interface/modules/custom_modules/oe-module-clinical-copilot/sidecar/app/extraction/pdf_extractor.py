"""PDF extraction module using pdfplumber and Claude Vision."""

import base64
import io
import json
import logging

import anthropic
import pdfplumber

from app.extraction.schemas import IntakeForm, LabReport

logger = logging.getLogger(__name__)

LAB_SYSTEM_PROMPT = """\
You are a clinical document extraction assistant. Extract lab results from the provided text.

Rules:
- Extract ONLY fields that are explicitly visible in the document.
- Set missing or illegible values to null.
- Never infer or guess values that are not present.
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
- Return strict JSON matching this schema:

{
  "demographics": {"first_name": "", "last_name": "", "dob": "", ...},
  "chief_concern": "string",
  "current_medications": [{"name": "", "dose": "", "frequency": ""}],
  "allergies": [{"substance": "", "reaction": ""}],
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


class PdfExtractor:
    """Extracts structured data from PDF documents using pdfplumber and Claude."""

    def __init__(self, anthropic_api_key: str) -> None:
        self._client = anthropic.Anthropic(api_key=anthropic_api_key)

    def extract_lab(self, pdf_bytes: bytes, document_id: str) -> LabReport | None:
        """Extract lab results from a PDF and return a LabReport, or None on failure."""
        try:
            text = self._extract_text(pdf_bytes)
            response = self._call_claude(LAB_SYSTEM_PROMPT, text)
            return self._parse_lab_response(response, document_id)
        except Exception:
            logger.exception("Failed to extract lab results", extra={"document_id": document_id})
            return None

    def extract_intake(self, pdf_bytes: bytes, document_id: str) -> IntakeForm | None:
        """Extract intake form data from a PDF and return an IntakeForm, or None on failure."""
        try:
            text = self._extract_text(pdf_bytes)
            response = self._call_claude(INTAKE_SYSTEM_PROMPT, text)
            return self._parse_intake_response(response, document_id)
        except Exception:
            logger.exception("Failed to extract intake form", extra={"document_id": document_id})
            return None

    def _extract_text(self, pdf_bytes: bytes) -> str:
        """Extract text from PDF using pdfplumber, falling back to Claude Vision if sparse."""
        text = ""
        with pdfplumber.open(io.BytesIO(pdf_bytes)) as pdf:
            for page in pdf.pages:
                page_text = page.extract_text()
                if page_text:
                    text += page_text + "\n"

        if len(text.strip()) < _MIN_TEXT_LENGTH:
            logger.info("pdfplumber extracted insufficient text (%d chars), falling back to vision", len(text.strip()))
            return self._extract_with_vision(pdf_bytes)

        return text.strip()

    def _extract_with_vision(self, pdf_bytes: bytes) -> str:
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
        except (KeyError, ValueError, TypeError):
            logger.warning("Failed to parse lab response", extra={"document_id": document_id})
            return None

    def _parse_intake_response(self, response: dict, document_id: str) -> IntakeForm | None:
        """Parse a Claude JSON response into an IntakeForm, or None if invalid."""
        try:
            return IntakeForm(
                demographics=response["demographics"],
                chief_concern=response["chief_concern"],
                current_medications=response["current_medications"],
                allergies=response["allergies"],
                family_history=response["family_history"],
                source_citation=response["source_citation"],
                source_document_id=document_id,
            )
        except (KeyError, ValueError, TypeError):
            logger.warning("Failed to parse intake response", extra={"document_id": document_id})
            return None

"""Backwards-compatible re-export — use document_extractor instead."""

from app.extraction.document_extractor import DocumentExtractor as PdfExtractor
from app.extraction.document_extractor import (
    _enrich_citation_with_bbox,
    _extract_page_words,
    _find_bbox_for_quote,
)

__all__ = [
    "PdfExtractor",
    "_extract_page_words",
    "_find_bbox_for_quote",
    "_enrich_citation_with_bbox",
]

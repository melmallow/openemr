"""Pydantic schemas for document extraction results."""

from datetime import date
from typing import Literal

from pydantic import BaseModel


class Citation(BaseModel):
    """Machine-readable citation for an extracted or retrieved fact."""

    source_type: Literal["lab_pdf", "intake_form", "guideline"]
    source_id: str
    page_or_section: int | str
    field_or_chunk_id: str
    quote_or_value: str


class LabResult(BaseModel):
    """A single lab test result extracted from a PDF."""

    test_name: str
    value: str
    unit: str
    reference_range: str
    collection_date: date
    abnormal_flag: bool
    source_citation: Citation


class LabReport(BaseModel):
    """Full extraction output for a lab PDF."""

    results: list[LabResult]
    source_document_id: str


class IntakeForm(BaseModel):
    """Full extraction output for a patient intake form."""

    demographics: dict
    chief_concern: str
    current_medications: list[dict]
    allergies: list[dict]
    family_history: list[dict]
    source_citation: Citation
    source_document_id: str

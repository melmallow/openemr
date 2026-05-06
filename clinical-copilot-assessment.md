# Requirement: Document Ingestion and Extraction — Assessment

## Requirement

> Implement `attach_and_extract(patient_id, file_path, doc_type)` or an equivalent tool. It must support `lab_pdf` and `intake_form`. It must store the source document in OpenEMR, return strict-schema JSON, and persist derived facts as appropriate FHIR resources or OpenEMR records.

## Sub-requirement Assessment

### 1. `attach_and_extract()` function or equivalent

**Partially met.** There is no single callable function with that signature. Instead, the equivalent is the **POST `/api/copilot/extract-documents`** endpoint in `CopilotController.php`, which bulk-processes all unextracted documents for a patient. Key differences:

- **No `file_path` parameter** — documents must already exist in OpenEMR's `documents` table. The endpoint queries for them by patient ID and category. There is no way to attach *and* extract a new file in one call.
- **No per-document invocation** — it's a batch operation that finds all unextracted docs, not a targeted `attach_and_extract(patient_id, file_path, doc_type)`.

**Gap:** The "attach" part is missing. The workflow assumes documents are uploaded separately through OpenEMR's existing document UI, then extraction is triggered as a second step.

### 2. Supports `lab_pdf` and `intake_form`

**Fully met.** Both types are explicitly supported with dedicated extraction logic and Pydantic schemas. OpenEMR categories map to them: "Lab Report" → `lab_pdf`, "Patient Information" → `intake_form`.

### 3. Stores source document in OpenEMR

**Met (with caveat).** Source documents are stored in OpenEMR's `documents` table, but they must be stored *before* extraction is called — the extraction endpoint doesn't handle storage itself.

### 4. Returns strict-schema JSON

**Fully met.** The Python sidecar uses Pydantic models (`LabReport`, `IntakeForm`, `Citation`) to validate extracted data. Schemas include test results with values/units/ranges/flags for labs, and demographics/medications/allergies/family history for intake forms. All include source citations.

### 5. Persists derived facts as FHIR resources or OpenEMR records

**Partially met.** Derived facts are persisted as **native OpenEMR records** (not FHIR):

- **Lab results** → `procedure_order` / `procedure_report` / `procedure_result` tables
- **Intake data** → `lists` table (allergy, medication, medical_problem, family_history types)

This satisfies "FHIR resources **or** OpenEMR records." However, no FHIR resources are created, so if downstream consumers expect FHIR, they won't find them.

## Summary

| Sub-requirement | Status | Notes |
|---|---|---|
| `attach_and_extract()` function | **Partial** | No "attach" — documents must pre-exist in OpenEMR. No single-document targeted call. |
| Supports `lab_pdf` | **Yes** | Full extraction + persistence pipeline |
| Supports `intake_form` | **Yes** | Full extraction + persistence pipeline |
| Stores source document in OpenEMR | **Yes*** | Must be stored beforehand; extraction doesn't handle upload |
| Returns strict-schema JSON | **Yes** | Pydantic-validated schemas with citations |
| Persists as FHIR or OpenEMR records | **Yes** | Uses OpenEMR tables (procedure_*, lists), not FHIR |

## Primary Gap

The main gap is the **lack of a unified "attach and extract" operation**. The requirement calls for a single tool/function that accepts a `file_path`, stores the document, extracts it, and returns JSON — all in one call. Currently the attach (document upload) and extract steps are decoupled, requiring the document to already be in the `documents` table before extraction runs.

---

# Requirement: Structured Schemas — Assessment

## Requirement

> Use Pydantic, Zod, or equivalent strict schemas. Required lab fields include at least test name, value, unit, reference range, collection date, abnormal flag, and source citation. Required intake fields include demographics fields, chief concern, current medications, allergies, family history, and source citation.

## Implementation

Schemas are defined in `sidecar/app/extraction/schemas.py` using **Pydantic `BaseModel`** classes with strict typing.

### Lab Schema (`LabResult`)

| Required Field | Present | Type | Notes |
|---|---|---|---|
| test_name | **Yes** | `str` | |
| value | **Yes** | `str` | |
| unit | **Yes** | `str` | |
| reference_range | **Yes** | `str` | |
| collection_date | **Yes** | `date` | Strongly typed as `datetime.date` |
| abnormal_flag | **Yes** | `bool` | |
| source_citation | **Yes** | `Citation` | Typed model with source_type, source_id, page_or_section, field_or_chunk_id, quote_or_value |

Wrapped in `LabReport(results: list[LabResult], source_document_id: str)`.

### Intake Schema (`IntakeForm`)

| Required Field | Present | Type | Notes |
|---|---|---|---|
| demographics | **Yes** | `Demographics` | Typed model: first_name, last_name, dob, sex, address, phone, email, insurance (all `str \| None`) |
| chief_concern | **Yes** | `str` | |
| current_medications | **Yes** | `list[Medication]` | Typed model: name, dose, frequency (all required `str`) |
| allergies | **Yes** | `list[Allergy]` | Typed model: substance, reaction (all required `str`) |
| family_history | **Yes** | `list[FamilyHistoryEntry]` | Typed model: relation, condition (all required `str`) |
| source_citation | **Yes** | `Citation` | Same typed citation model as labs |

### Citation Schema (`Citation`)

Shared across both doc types:

```python
class Citation(BaseModel):
    source_type: Literal["lab_pdf", "intake_form", "guideline"]
    source_id: str
    page_or_section: int | str
    field_or_chunk_id: str
    quote_or_value: str
```

## Summary

| Sub-requirement | Status | Notes |
|---|---|---|
| Uses Pydantic (strict schema framework) | **Yes** | All extraction output validated at runtime |
| Lab: test_name, value, unit, reference_range, collection_date, abnormal_flag | **Yes** | All fields present with native types |
| Lab: source_citation | **Yes** | Typed `Citation` model |
| Intake: demographics fields | **Yes** | Typed `Demographics` model with explicit fields |
| Intake: chief_concern | **Yes** | Required `str` |
| Intake: current_medications | **Yes** | `list[Medication]` with name/dose/frequency |
| Intake: allergies | **Yes** | `list[Allergy]` with substance/reaction |
| Intake: family_history | **Yes** | `list[FamilyHistoryEntry]` with relation/condition |
| Intake: source_citation | **Yes** | Typed `Citation` model |

## Verdict

**Fully met.** All required fields are present with strict Pydantic typing. Nested objects use dedicated models (not bare `dict`), ensuring runtime validation rejects malformed extraction output.

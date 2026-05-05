# Stage 1: Document Ingestion — Lab PDF and Intake Form

**Date:** 2026-05-04
**Status:** Draft

## Overview

When the copilot widget loads, it silently extracts structured data from any
un-processed Lab Report or Patient Information documents associated with the
current patient. Derived facts are persisted into OpenEMR's standard tables
(procedure chain for labs, lists for intake items) with every record linked back
to its source document. Extraction is idempotent — each document is processed
exactly once.

## Architecture

### Data Flow

```
1. Copilot widget loads on patient chart
     |
2. Frontend fires POST /api/copilot/extract-documents (fire-and-forget)
     |
3. PHP fetches all Lab Report + Patient Information documents for the patient
   (documents + categories_to_documents + categories, same query as GET /documents)
     |
4. For each document, PHP checks dedup: do derived records already exist?
   - Labs: any procedure_result with this document_id?
   - Intake: any lists row with [copilot:extracted:doc_id:N] marker?
   If yes, skip.
     |
5. For un-extracted documents:
   a. PHP reads file bytes from OpenEMR document storage
   b. PHP SidecarClient sends base64 + doc_type to Python POST /extract
   c. Python PdfExtractor returns strict-schema JSON (LabReport or IntakeForm)
   d. PHP DocumentStorageService persists derived facts
     |
6. PHP returns extraction summary (document count, skip count, error count)
   Frontend ignores the response — data is silently ready.
```

### Component Responsibilities

| Component | Responsibility |
|-----------|---------------|
| `copilot-chat.js` | Fire extraction request on widget init (and reinit), ignore response |
| `CopilotController::extractDocuments()` | Orchestrate: fetch docs, check dedup, read bytes, call sidecar, persist |
| `SidecarClient::extract()` | Send file to Python sidecar (already exists) |
| `PdfExtractor` (Python) | Extract structured JSON from PDF (already exists) |
| `DocumentStorageService::persistLabResults()` | Create procedure_order/report/result chain |
| `DocumentStorageService::persistIntakeData()` | Create lists rows for allergies, medications, problems |

## New Endpoint

### `POST /api/copilot/extract-documents`

Resolves patient from session (same pattern as other copilot endpoints). Finds
all un-extracted documents and processes them.

**Request:** Empty body (patient resolved from session).

**Response:**
```json
{
  "data": {
    "total": 3,
    "extracted": 2,
    "skipped": 1,
    "errors": []
  }
}
```

**Behavior:**
- Auth check, patient context resolution, ACL check (same as all copilot endpoints)
- Queries documents filtered to Lab Report and Patient Information categories
- For each document, checks dedup before extracting
- Processes sequentially (small document count per patient)
- Logs errors per document but continues processing remaining documents
- Returns summary; frontend does not use the response

## Document Type Detection

The `doc_type` sent to the sidecar is derived from the document's category:
- Category "Lab Report" -> `doc_type = "lab_pdf"`
- Category "Patient Information" -> `doc_type = "intake_form"`

## Persistence

### Lab Results: Procedure Chain

For each extracted `LabReport`, create:

1. **`procedure_order`** — one per document
   - `patient_id` = patient pid
   - `date_ordered` = now
   - `date_collected` = earliest collection_date from results
   - `order_status` = `'complete'`
   - `history_order` = `'1'` (imported, not a new clinical order)
   - `procedure_order_type` = `'laboratory_test'`

2. **`procedure_report`** — one per document
   - `procedure_order_id` = FK to above
   - `date_report` = now
   - `date_collected` = earliest collection_date from results
   - `report_status` = `'final'`

3. **`procedure_result`** — one per extracted test result
   - `procedure_report_id` = FK to above
   - `result_text` = test_name
   - `result` = value
   - `units` = unit
   - `range` = reference_range
   - `date` = collection_date
   - `abnormal` = abnormal_flag mapped to `'yes'`/`'no'`
   - `document_id` = source documents.id (traceability)
   - `result_status` = `'final'`

### Intake Data: Lists Table

For each extracted `IntakeForm`, create rows in `lists`:

**Allergies** (`type = 'allergy'`):
- `title` = allergy name
- `begdate` = now
- `pid` = patient pid
- `comments` = `[copilot:extracted:doc_id:N]` (traceability marker)
- `activity` = 1

**Medications** (`type = 'medication'`):
- `title` = medication name
- `begdate` = now
- `pid` = patient pid
- `comments` = `[copilot:extracted:doc_id:N]`
- `activity` = 1

**Medical Problems** (from chief_concern, `type = 'medical_problem'`):
- `title` = chief concern text
- `begdate` = now
- `pid` = patient pid
- `comments` = `[copilot:extracted:doc_id:N]`
- `activity` = 1

**Family History** (`type = 'family_history'`):
- `title` = condition
- `pid` = patient pid
- `comments` = includes relation + `[copilot:extracted:doc_id:N]`
- `activity` = 1

## Deduplication

Dedup is checked per document before any extraction occurs:

- **Labs:** `SELECT COUNT(*) FROM procedure_result WHERE document_id = ?`
- **Intake:** `SELECT COUNT(*) FROM lists WHERE pid = ? AND comments LIKE '%[copilot:extracted:doc_id:N]%'`

If either query returns > 0 for a given document, that document is skipped
entirely. This makes the endpoint idempotent — calling it multiple times
produces the same result.

## Traceability

Every derived record links back to its source document:

- `procedure_result.document_id` -> `documents.id` (native FK in schema)
- `lists.comments` contains `[copilot:extracted:doc_id:N]` where N is `documents.id`

This allows querying "which facts came from this document?" in both directions.

## Frontend Changes

### Widget Init

In `copilot-chat.js`, after the widget initializes (and on `reinit` for patient
switches), fire:

```javascript
fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/extract-documents', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { APICSRFTOKEN: apiCsrf }
});
// No .then() — fire and forget
```

### Documents Panel Enhancement

Add an extraction status indicator per document:
- Green dot or checkmark if the document has been extracted
- No indicator if not yet extracted (will be extracted on next load)

This requires the `GET /api/copilot/documents` endpoint to include an
`extracted` boolean per document in its response. The backend checks for
existing derived records (same dedup queries) and includes the flag.

## Existing Code (No Changes Needed)

| Component | Status |
|-----------|--------|
| Python `PdfExtractor` + Pydantic schemas | Ready |
| Python `POST /extract` endpoint | Ready |
| PHP `SidecarClient::extract()` | Ready |
| PHP `DocumentStorageService::storeDocument()` | Stub — kept for future in-copilot upload |

## Files Modified

| File | Change |
|------|--------|
| `src/Controller/CopilotController.php` | Add `extractDocuments()` method, update `documents()` to include extracted flag |
| `src/Bootstrap.php` | Register `POST /api/copilot/extract-documents` route |
| `src/Service/DocumentStorageService.php` | Implement `persistLabResults()` and `persistIntakeData()` with real DB writes |
| `public/js/copilot-chat.js` | Fire extraction on init/reinit, add status indicator in documents panel |
| `public/css/copilot-chat.css` | Style for extraction status indicator |

## Out of Scope

- Uploading documents from within the copilot (future enhancement, scaffolding kept)
- Surfacing extraction results proactively in chat (future — data is silently ready)
- Background/async extraction (sequential is sufficient for small doc counts)
- Updating patient demographics from intake form (future consideration)

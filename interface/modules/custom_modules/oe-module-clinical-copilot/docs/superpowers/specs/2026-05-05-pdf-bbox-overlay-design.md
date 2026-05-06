# PDF Bounding-Box Overlay Design

## Problem

Requirement 5 (Citation Contract) requires a visual PDF bounding-box overlay so clinicians can see exactly where an extracted value came from in the source document. Currently, document source citations link to the raw PDF in a new tab with no highlights.

## Solution

Add bbox coordinate extraction during PDF processing, carry those coordinates through the citation schema, and render an in-panel PDF viewer with highlight overlays when a citation is clicked.

## Architecture

### 1. Backend: BoundingBox extraction (pdf_extractor.py)

After Claude extracts structured data from a PDF, do a second pass over pdfplumber's word-level position data to locate the `quote_or_value` text in the PDF and capture its bounding box.

**New model** in `schemas.py`:

```python
class BoundingBox(BaseModel):
    page: int            # 0-indexed page number
    x0: float
    y0: float
    x1: float
    y1: float
    page_width: float    # original page dimensions for scaling
    page_height: float
```

**Citation** gets an optional `bbox: BoundingBox | None = None` field.

**Matching strategy**: For each `source_citation.quote_or_value`, search pdfplumber `page.words` for a sequence of words whose concatenated text contains the quote. Merge the bounding boxes of all matching words into a single enclosing rectangle. If no match is found, `bbox` stays `None`.

### 2. Frontend: In-panel PDF viewer (copilot-chat.js)

When a `[Source: Doc #ID - name]` citation is clicked:

- Intercept the click (instead of opening a new tab)
- Hide the chat view, show a PDF viewer panel (reusing the documents panel area)
- Show the back button to return to chat
- Load pdf.js from CDN (`https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.9.155/pdf.min.mjs`)
- Fetch the PDF from `controller.php?document&retrieve&patient_id=X&document_id=Y`
- Render the target page to a canvas
- Draw semi-transparent yellow rectangles over bbox coordinates, scaled using `bbox.page_width` / `bbox.page_height` ratios against the canvas size

**Bbox data flow**: The citation's bbox is already in the API response payload. When rendering `[Source: Doc #ID - name]` links, store the associated bboxes in a JS map keyed by `docId`. The click handler reads from this map.

### 3. Styling (copilot-chat.css)

- `.copilot-pdf-viewer`: container with scroll, fits the sidebar width
- `.copilot-pdf-canvas`: rendered PDF page
- `.copilot-pdf-highlight`: absolutely-positioned yellow overlay (`rgba(255, 255, 0, 0.3)`) with a 2px border

## Files Changed

| File | Change |
|------|--------|
| `sidecar/app/extraction/schemas.py` | Add `BoundingBox` model, optional `bbox` on `Citation` |
| `sidecar/app/extraction/pdf_extractor.py` | Add bbox extraction via pdfplumber word positions |
| `public/js/copilot-chat.js` | PDF viewer with highlight overlay, citation click interception |
| `public/css/copilot-chat.css` | Viewer and highlight styling |

## Not in scope

- Multi-page navigation (render only the cited page)
- Zoom controls
- Guideline/patient-record citation overlays (no source PDF to overlay)

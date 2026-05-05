# Copilot Documents Panel & Collapsible Widget

**Date:** 2026-05-04
**Status:** Draft

## Overview

Two UI enhancements to the Clinical Copilot chat widget:

1. **Collapsible widget** — minimize/expand toggle so the copilot doesn't block the patient dashboard
2. **Documents panel** — a toggled view listing Lab Report and intake form PDFs associated with the current patient

## Feature 1: Collapsible Widget

### Behavior

- New minimize button in the copilot header (right side, near existing controls)
- Click minimizes the widget to just the header bar (title + expand button), pinned to its current position
- Click the header bar (or expand button) restores the full widget
- Collapsed state persisted in `sessionStorage` key: `clinicalCopilotCollapsed:{pid}`
- Widget starts expanded by default on first load

### UI

- Minimize icon: chevron-down or dash icon
- When collapsed: header bar only, ~40px tall, same width, shows "Clinical Copilot" title + expand icon
- Transition: CSS transition for smooth collapse/expand (height or max-height)

## Feature 2: Documents Panel

### Behavior

- New "Documents" button in the copilot header (alongside History, New Conversation, etc.)
- Toggles a panel view that replaces the chat message area (same pattern as History)
- Panel shows a list of documents filtered to categories: **Lab Report** and **Patient Information** (intake forms)
- Each list item displays: document name, date, category label
- No click actions on documents (future: open, discuss)
- Panel fetches data on toggle-open; shows a loading spinner while fetching
- Empty state: "No lab reports or intake forms found for this patient."

### New Endpoint

**`GET /api/copilot/documents`**

Resolves patient from PHP session (same as other copilot endpoints). Returns documents filtered to relevant categories.

**Response:**
```json
{
  "data": [
    {
      "id": 42,
      "name": "lab-report-2026-04-30.pdf",
      "date": "2026-04-30 14:22:00",
      "category": "Lab Report",
      "mimetype": "application/pdf",
      "size": 204800
    }
  ]
}
```

**Implementation:**
- Added to `CopilotController` as a new route handler
- Uses `PatientContextResolver` for patient session resolution
- Queries `documents` table joined with `categories_to_documents` and `categories`
- Filters: `categories.name IN ('Lab Report', 'Patient Information')` and `documents.deleted = 0` and `documents.foreign_id = :pid`
- Orders by `documents.date DESC`
- CSRF and ACL checks consistent with existing endpoints

### Frontend Panel

- Rendered in `copilot-chat.js` as a new view state (like history view)
- When Documents panel is active, chat messages are hidden; closing panel restores chat
- Document list rendered as simple cards:
  ```
  [PDF icon] lab-report-2026-04-30.pdf
  Apr 30, 2026 - Lab Report
  ```
- Responsive within the widget's existing width

## Files Modified

| File | Change |
|------|--------|
| `public/js/copilot-chat.js` | Add collapse toggle, documents button, documents panel rendering, fetch call |
| `public/css/copilot-chat.css` | Collapsed state styles, documents panel styles |
| `src/Controller/CopilotController.php` | New `documents()` handler method |
| `src/Bootstrap.php` | Register `GET /api/copilot/documents` route |

## Out of Scope

- Clicking documents to open/view them
- Uploading documents from the copilot
- Extracting/parsing PDF content
- Document search or filtering within the panel

## Future

This panel is the foundation for the multimodal evidence agent workflow: user sees a document in the list, clicks "Analyze" (future), copilot extracts labs/intake data from the PDF and persists structured results.

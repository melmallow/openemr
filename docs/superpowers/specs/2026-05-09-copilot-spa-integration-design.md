# Copilot SPA Integration — Design Spec

## Overview

Integrate the Clinical Co-Pilot chat panel into the patient dashboard SPA as a
React component. The SPA version provides full feature parity with the existing
vanilla JS widget (`copilot-chat.js`) while using OAuth Bearer token
authentication instead of CSRF/session auth.

Both frontends coexist:
- **Legacy OpenEMR** — existing vanilla JS widget, injected via PHP hooks, CSRF/session auth
- **Patient Dashboard SPA** — new React `<CopilotChat />` component, OAuth Bearer auth

No backend changes are required.

---

## Scope

### In Scope

- Chat messaging with streaming-style display
- Pre-visit patient briefing
- Conversation history (load/resume past conversations)
- User feedback (thumbs up/down on responses)
- Suggested prompts (6 categories, 12 prompts)
- Documents tab (upload, list, delete, trigger extraction)
- PDF viewer modal with citation bounding-box highlights
- Minimize/expand toggle
- Resize via drag handle
- localStorage persistence for UI state and conversation history

### Out of Scope

- Changes to the PHP copilot controller or Python sidecar
- Copilot availability outside patient-scoped routes
- New copilot features beyond what the existing widget provides

---

## Architecture

### Placement

A fixed-position overlay panel in the bottom-right corner of the viewport.
Rendered on all `/patient/:id/*` routes by mounting `<CopilotChat />` inside
`PatientLayout`, alongside the existing `<Outlet />`.

The panel floats over dashboard content. It does not push or resize the
underlying layout.

### Auth

All API calls use the existing `restFetch` client from `api/client.ts`, which
attaches the OAuth Bearer token via the `Authorization` header. No CSRF tokens
or session bridge are needed — the copilot endpoints are standard OpenEMR REST
routes that accept OAuth.

### Data Flow

```
User types message
  → useCopilotChat dispatches 'sending' action
  → POST /api/copilot/chat (via restFetch, Bearer token)
  → Response includes content, citations, verification, conversationId
  → useCopilotChat dispatches 'received' action
  → MessageList re-renders with new MessageCard
  → Conversation saved to localStorage
```

---

## Component Tree

```
PatientLayout
├── PatientHeader
├── SubNav
├── Outlet (dashboard, issues, history, etc.)
└── CopilotChat                    ← fixed position overlay
    ├── CopilotHeader              (title, minimize/expand, new chat, history, docs, clear)
    ├── SuggestedPrompts           (6 categories, 12 prompts, shown when chat is empty)
    ├── MessageList                (scrollable chat history)
    │   └── MessageCard            (role badge, content, citations, feedback buttons)
    │       └── CitationTag        (clickable source reference)
    ├── MessageComposer            (textarea + send button)
    ├── DocumentsPanel             (upload, list, extract status — toggled via header button)
    └── PdfViewerModal             (PDF.js with bbox highlighting — opened from citations)
```

### Component Responsibilities

**CopilotChat** — top-level container. Manages UI state (minimized, active tab,
panel dimensions). Checks `/api/copilot/status` on mount; renders nothing if
copilot is disabled. Persists UI state to localStorage.

**CopilotHeader** — title bar with control buttons. Buttons: new conversation,
history, documents, clear view, retry, minimize/expand. Drag handle for resize
in top-left corner.

**SuggestedPrompts** — grid of prompt chips shown when the message list is empty.
Clicking a prompt populates the composer and sends immediately. Categories:
Pre-Visit, Medications, Labs, Visit History, Preventive Care, Vitals.

**MessageList** — scrollable container rendering `MessageCard` components.
Auto-scrolls to bottom on new messages.

**MessageCard** — single message bubble. Shows role badge ("You" or "Copilot"),
message content, and optional citations. Copilot messages include thumbs
up/down feedback buttons. Citations render as `CitationTag` components.

**CitationTag** — clickable badge showing the source label (e.g., "Lab Report
p.2"). Clicking opens `PdfViewerModal` with the relevant page and bounding box
highlighted.

**MessageComposer** — textarea with send button. Supports Enter to send,
Shift+Enter for newline. Disabled while a response is pending.

**DocumentsPanel** — toggled via the header documents button. Lists uploaded
documents with status indicators. Provides upload button (file picker for PDFs)
and extract button. Shows extraction status per document.

**PdfViewerModal** — full-screen modal rendering a PDF via PDF.js (or
`react-pdf`). Highlights the cited bounding box region. Close button returns to
chat.

---

## Custom Hooks

### useCopilotChat

Manages conversation state via `useReducer`.

**State shape:**
```typescript
interface CopilotChatState {
  messages: CopilotMessage[];
  conversationId: string | null;
  isLoading: boolean;
  error: string | null;
}
```

**Actions:** `send`, `received`, `error`, `loadHistory`, `clear`, `newConversation`

**API calls:**
- `POST /api/copilot/chat` — send message, receive response
- `GET /api/copilot/history/:conversationUuid` — load past conversation

**Persistence:** saves messages and conversationId to localStorage keyed by
`copilot-chat-${patientId}`.

### useCopilotBriefing

Fetches the pre-visit briefing via React Query.

```typescript
useQuery({
  queryKey: ['copilot-briefing', patientId],
  queryFn: () => restFetch(`/copilot/briefing?pid=${patientId}`),
});
```

### useCopilotDocuments

Manages document CRUD and extraction.

**API calls:**
- `GET /api/copilot/documents?pid=${patientId}` — list documents
- `POST /api/copilot/documents/upload` — upload PDF (multipart/form-data)
- `DELETE /api/copilot/documents/${documentId}` — delete document
- `POST /api/copilot/extract-documents` — trigger extraction
- `GET /api/copilot/extracted-data?pid=${patientId}` — fetch results

Uses React Query for the list and extracted data. Mutations invalidate the
documents query key on success.

### useCopilotFeedback

Sends feedback via mutation.

```typescript
useMutation({
  mutationFn: (feedback: { messageId: string; rating: 'up' | 'down' }) =>
    restFetch('/copilot/feedback', { method: 'POST', body: JSON.stringify(feedback) }),
});
```

---

## API Endpoints

All endpoints are existing OpenEMR REST routes. No changes needed.

| Endpoint | Method | Hook | Purpose |
|----------|--------|------|---------|
| `/copilot/status` | GET | CopilotChat | Check if copilot is enabled |
| `/copilot/chat` | POST | useCopilotChat | Send message, receive response with citations |
| `/copilot/briefing` | GET | useCopilotBriefing | Deterministic pre-visit summary |
| `/copilot/history/:uuid` | GET | useCopilotChat | Load past conversation |
| `/copilot/feedback` | POST | useCopilotFeedback | Record thumbs up/down |
| `/copilot/documents` | GET | useCopilotDocuments | List uploaded documents |
| `/copilot/documents/upload` | POST | useCopilotDocuments | Upload PDF |
| `/copilot/documents/:id` | DELETE | useCopilotDocuments | Delete document |
| `/copilot/extract-documents` | POST | useCopilotDocuments | Trigger extraction |
| `/copilot/extracted-data` | GET | useCopilotDocuments | Fetch extracted results |

---

## Panel Behavior

- **Default size:** 560px wide, 78vh tall (matches existing widget)
- **Resizable:** drag handle in top-left corner
- **Minimizable:** collapses to a small tab showing "Clinical Co-Pilot" title
- **Size persistence:** panel dimensions and minimized state saved to localStorage
- **Conversation persistence:** messages and conversationId saved to localStorage,
  keyed by `copilot-chat-${patientId}`
- **Patient context change:** panel unmounts when navigating away from a patient
  route, remounts fresh for a new patient
- **Copilot disabled:** if `GET /copilot/status` returns disabled, the component
  renders nothing

---

## File Structure

```
patient-dashboard-spa/src/
  api/
    copilot.ts                      # Copilot API types and fetch functions
  hooks/
    useCopilotChat.ts               # Chat state management (useReducer)
    useCopilotBriefing.ts           # Pre-visit briefing (React Query)
    useCopilotDocuments.ts          # Document CRUD and extraction
    useCopilotFeedback.ts           # Thumbs up/down mutation
  components/
    copilot/
      CopilotChat.tsx               # Top-level container, UI state, status check
      CopilotHeader.tsx             # Title bar, control buttons, resize handle
      SuggestedPrompts.tsx          # Prompt chips grid
      MessageList.tsx               # Scrollable message container
      MessageCard.tsx               # Single message with citations and feedback
      CitationTag.tsx               # Clickable citation badge
      MessageComposer.tsx           # Textarea + send button
      DocumentsPanel.tsx            # Document list, upload, extract
      PdfViewerModal.tsx            # PDF.js viewer with bbox highlights
```

---

## Types

```typescript
interface CopilotMessage {
  id: string;
  role: 'user' | 'copilot';
  content: string;
  citations?: CopilotCitation[];
  verification?: {
    status: string;
    [key: string]: unknown;
  };
  timestamp: string;
  feedbackRating?: 'up' | 'down';
}

interface CopilotCitation {
  tool: string;
  source_type: string;
  label?: string;
  page?: number;
  bbox?: { x: number; y: number; width: number; height: number };
  document_id?: string;
}

interface CopilotDocument {
  id: string;
  filename: string;
  doc_type: 'lab_pdf' | 'intake_form';
  status: 'uploaded' | 'extracted' | 'error';
  uploaded_at: string;
}

interface CopilotChatRequest {
  message: string;
  conversationId?: string;
  pid: string;
  file?: string;        // base64-encoded PDF
  doc_type?: string;
}

interface CopilotChatResponse {
  content: string;
  citations: CopilotCitation[];
  verification?: { status: string; [key: string]: unknown };
  request_id: string;
  conversationId: string;
}
```

---

## Styling

The existing widget uses a dedicated CSS file (`copilot-chat.css`). The React
version will use the same visual design (colors, spacing, typography) but
implemented with Bootstrap 5 utility classes consistent with the rest of the
SPA. Component-specific styles that cannot be expressed with utilities will use
CSS modules or a scoped CSS file at `components/copilot/copilot.css`.

---

## No Backend Changes

The PHP copilot controller (`CopilotController.php`) receives requests through
OpenEMR's REST API framework, which already handles OAuth Bearer token
validation. The patient ID is passed as a request parameter (`pid`). The sidecar
communication is entirely server-side. No changes are needed to:

- `CopilotController.php`
- `Bootstrap.php` (event hooks — these only affect the legacy widget)
- The Python sidecar
- Any database schema

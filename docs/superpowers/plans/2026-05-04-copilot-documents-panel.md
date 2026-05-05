# Copilot Documents Panel & Collapsible Widget Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a Documents panel (toggled view listing patient lab reports and intake forms) and a minimize/expand toggle to the Clinical Copilot chat widget.

**Architecture:** New `GET /api/copilot/documents` endpoint queries the `documents` table filtered to Lab Report and Patient Information categories. Frontend adds two header buttons (Documents, Minimize) and a panel view that replaces the chat area when active.

**Tech Stack:** PHP 8.2 (controller endpoint), vanilla JavaScript (frontend), CSS

---

## File Structure

| File | Responsibility |
|------|---------------|
| `src/Controller/CopilotController.php` | New `documents()` method returning filtered document list |
| `src/Bootstrap.php` | Register `GET /api/copilot/documents` route |
| `public/js/copilot-chat.js` | Collapse toggle, Documents button, Documents panel view |
| `public/css/copilot-chat.css` | Collapsed state styles, documents panel styles |

All paths relative to: `interface/modules/custom_modules/oe-module-clinical-copilot/`

---

### Task 1: Add `GET /api/copilot/documents` endpoint

**Files:**
- Modify: `src/Controller/CopilotController.php`
- Modify: `src/Bootstrap.php`

- [ ] **Step 1: Register the route in Bootstrap.php**

In `addApiRoutes()`, add the new route after the feedback route (line 69):

```php
$event->addToRouteMap('GET /api/copilot/documents', static function ($request) {
    return (new CopilotController())->documents($request);
});
```

- [ ] **Step 2: Add the `documents()` method to CopilotController**

Add this method after the `feedback()` method (before `renderWidget()`):

```php
/**
 * List lab reports and intake forms for the active patient.
 *
 * GET /api/copilot/documents
 */
public function documents(HttpRestRequest $request): Response
{
    RestConfig::request_authorization_check($request, 'patients', 'demo');

    $patientUuid = $this->patientContextResolver->resolveActivePatientUuidString($request);
    if ($patientUuid === '') {
        return RestControllerHelper::responseHandler(['error' => 'No active patient in session. Open a patient chart first.'], null, 400);
    }

    if (!$this->hasPatientAccess($request, $patientUuid)) {
        return RestControllerHelper::responseHandler(['error' => 'Not authorized for this patient.'], null, 403);
    }

    $pid = (int) $request->getSession()->get('pid', 0);

    $sql = "SELECT d.id, d.name, d.date, d.mimetype, d.size, c.name AS category
            FROM documents d
            JOIN categories_to_documents ctd ON ctd.document_id = d.id
            JOIN categories c ON c.id = ctd.category_id
            WHERE d.foreign_id = ?
              AND d.deleted = 0
              AND c.name IN ('Lab Report', 'Patient Information')
            ORDER BY d.date DESC";

    $results = \OpenEMR\Common\Database\QueryUtils::fetchRecords($sql, [$pid]);

    $documents = [];
    foreach ($results as $row) {
        $documents[] = [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'date' => $row['date'],
            'category' => $row['category'],
            'mimetype' => $row['mimetype'],
            'size' => (int) $row['size'],
        ];
    }

    return RestControllerHelper::responseHandler($documents, null, 200);
}
```

- [ ] **Step 3: Add the QueryUtils use statement if not present**

At the top of `CopilotController.php`, no new `use` statement is needed — we use the fully-qualified `\OpenEMR\Common\Database\QueryUtils` inline since it's a single usage.

- [ ] **Step 4: Verify endpoint works**

Open a patient chart, then in browser devtools console:

```javascript
fetch(window.location.origin + '/apis/default/api/copilot/documents', {
    method: 'GET',
    credentials: 'same-origin',
    headers: { 'APICSRFTOKEN': top.api_csrf_token_js || document.getElementById('clinical-copilot-root').dataset.apiCsrf }
}).then(r => r.json()).then(console.log);
```

Expected: `{ data: [...] }` with any documents in Lab Report or Patient Information categories (or empty array).

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Controller/CopilotController.php \
       interface/modules/custom_modules/oe-module-clinical-copilot/src/Bootstrap.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): add GET /api/copilot/documents endpoint"
```

---

### Task 2: Add collapsible widget (minimize/expand)

**Files:**
- Modify: `public/js/copilot-chat.js`
- Modify: `public/css/copilot-chat.css`

- [ ] **Step 1: Add collapsed CSS styles**

Append to `copilot-chat.css`:

```css
/* ── Collapsed widget state ── */

#clinical-copilot-root.copilot-collapsed {
    height: auto !important;
    min-height: unset;
}

#clinical-copilot-root.copilot-collapsed .copilot-history,
#clinical-copilot-root.copilot-collapsed .copilot-composer,
#clinical-copilot-root.copilot-collapsed .copilot-suggestions,
#clinical-copilot-root.copilot-collapsed .copilot-resize-handle,
#clinical-copilot-root.copilot-collapsed .copilot-documents-panel {
    display: none;
}

#clinical-copilot-root.copilot-collapsed .copilot-header {
    border-bottom: none;
}

.copilot-minimize-btn {
    font-size: 0.7rem;
    border: 1px solid #d3d3d3;
    background: #fafafa;
    border-radius: 4px;
    padding: 0.2rem 0.45rem;
    cursor: pointer;
}
```

- [ ] **Step 2: Add the minimize button to renderShell()**

In `copilot-chat.js`, in the `renderShell()` function, add a minimize button inside the `.copilot-controls` div. Replace line 85 (the retry button closing) with:

```javascript
'<button id="copilot-retry" type="button" class="copilot-control-btn" disabled>Retry</button>',
'<button id="copilot-minimize" type="button" class="copilot-minimize-btn" title="Minimize">&#x2212;</button>',
```

(The `&#x2212;` is a minus sign. When collapsed it will change to `+`.)

- [ ] **Step 3: Add collapse/expand logic**

After the element references block (after line 74, `var suggestionsEl = ...`), add:

```javascript
var minimizeButton = document.getElementById('copilot-minimize');
var collapsedStorageKey = 'clinicalCopilotCollapsed:' + state.pid;

function isCollapsed() {
    return root.classList.contains('copilot-collapsed');
}

function setCollapsed(collapsed) {
    if (collapsed) {
        root.classList.add('copilot-collapsed');
        if (minimizeButton) { minimizeButton.innerHTML = '&#x002B;'; minimizeButton.title = 'Expand'; }
    } else {
        root.classList.remove('copilot-collapsed');
        if (minimizeButton) { minimizeButton.innerHTML = '&#x2212;'; minimizeButton.title = 'Minimize'; }
    }
    try { sessionStorage.setItem(collapsedStorageKey, collapsed ? '1' : '0'); } catch (e) {}
}

// Restore collapsed state
(function () {
    try {
        if (sessionStorage.getItem(collapsedStorageKey) === '1') {
            setCollapsed(true);
        }
    } catch (e) {}
})();

if (minimizeButton) {
    minimizeButton.addEventListener('click', function () {
        setCollapsed(!isCollapsed());
    });
}
```

- [ ] **Step 4: Update reinit() to reset collapsed storage key**

In the `reinit` function (around line 1075), after the line `briefingCacheKey = ...`, add:

```javascript
collapsedStorageKey = 'clinicalCopilotCollapsed:' + pid;
```

- [ ] **Step 5: Test minimize/expand**

Open a patient chart. The copilot should show. Click the `-` button — widget collapses to header only. Click `+` — widget expands. Refresh page — state persists.

- [ ] **Step 6: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/public/js/copilot-chat.js \
       interface/modules/custom_modules/oe-module-clinical-copilot/public/css/copilot-chat.css
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): add minimize/expand toggle to chat widget"
```

---

### Task 3: Add Documents panel UI

**Files:**
- Modify: `public/js/copilot-chat.js`
- Modify: `public/css/copilot-chat.css`

- [ ] **Step 1: Add Documents panel CSS**

Append to `copilot-chat.css`:

```css
/* ── Documents panel ── */

.copilot-documents-panel {
    overflow-y: auto;
    padding: 0.75rem;
    flex: 1 1 0;
    font-size: 0.85rem;
}

.copilot-documents-panel h3 {
    font-size: 0.8rem;
    font-weight: 600;
    color: #333;
    margin: 0 0 0.5rem 0;
}

.copilot-doc-item {
    display: flex;
    align-items: flex-start;
    gap: 0.5rem;
    padding: 0.5rem;
    border: 1px solid #e8e8e8;
    border-radius: 6px;
    margin-bottom: 0.4rem;
    background: #fafafa;
}

.copilot-doc-icon {
    flex-shrink: 0;
    font-size: 1.2rem;
    line-height: 1;
    margin-top: 0.1rem;
}

.copilot-doc-info {
    flex: 1;
    min-width: 0;
}

.copilot-doc-name {
    font-weight: 500;
    font-size: 0.8rem;
    color: #1a2744;
    word-break: break-word;
}

.copilot-doc-meta {
    font-size: 0.7rem;
    color: #777;
    margin-top: 0.15rem;
}

.copilot-doc-empty {
    color: #999;
    font-style: italic;
    font-size: 0.8rem;
    padding: 1rem 0;
    text-align: center;
}

.copilot-doc-loading {
    color: #666;
    font-size: 0.8rem;
    padding: 1rem 0;
    text-align: center;
}
```

- [ ] **Step 2: Add Documents button to renderShell()**

In `renderShell()`, add a Documents button in the controls div, after the History button:

```javascript
'<button id="copilot-docs-btn" type="button" class="copilot-control-btn">Documents</button>',
```

The full controls section becomes:

```javascript
'<div class="copilot-controls">',
'<button id="copilot-new" type="button" class="copilot-control-btn">New conversation</button>',
'<button id="copilot-history-btn" type="button" class="copilot-control-btn">History</button>',
'<button id="copilot-docs-btn" type="button" class="copilot-control-btn">Documents</button>',
'<button id="copilot-clear" type="button" class="copilot-control-btn">Clear view</button>',
'<button id="copilot-retry" type="button" class="copilot-control-btn" disabled>Retry</button>',
'<button id="copilot-minimize" type="button" class="copilot-minimize-btn" title="Minimize">&#x2212;</button>',
'</div>',
```

- [ ] **Step 3: Add documents panel element to the shell**

In `renderShell()`, add the documents panel div (hidden by default) after the history div:

```javascript
'<div class="copilot-documents-panel" id="copilot-documents-panel" style="display:none;"></div>',
```

The full shell becomes:

```javascript
function renderShell() {
    root.innerHTML = [
        '<div class="copilot-resize-handle" id="copilot-resize-handle"></div>',
        '<div class="copilot-header">',
        '<div class="copilot-title">Clinical Co-Pilot</div>',
        '<div class="copilot-controls">',
        '<button id="copilot-new" type="button" class="copilot-control-btn">New conversation</button>',
        '<button id="copilot-history-btn" type="button" class="copilot-control-btn">History</button>',
        '<button id="copilot-docs-btn" type="button" class="copilot-control-btn">Documents</button>',
        '<button id="copilot-clear" type="button" class="copilot-control-btn">Clear view</button>',
        '<button id="copilot-retry" type="button" class="copilot-control-btn" disabled>Retry</button>',
        '<button id="copilot-minimize" type="button" class="copilot-minimize-btn" title="Minimize">&#x2212;</button>',
        '</div>',
        '</div>',
        '<div class="copilot-history" id="copilot-history"></div>',
        '<div class="copilot-documents-panel" id="copilot-documents-panel" style="display:none;"></div>',
        '<div class="copilot-composer">',
        '<textarea id="copilot-message" placeholder="Ask about this patient..."></textarea>',
        '<button id="copilot-send" type="button">Send</button>',
        '</div>',
        '<div class="copilot-suggestions" id="copilot-suggestions"></div>'
    ].join('');
}
```

- [ ] **Step 4: Add Documents panel toggle and fetch logic**

After the collapse/expand logic block, add:

```javascript
var docsButton = document.getElementById('copilot-docs-btn');
var docsPanel = document.getElementById('copilot-documents-panel');
var docsPanelActive = false;

function showDocumentsPanel() {
    docsPanelActive = true;
    if (historyEl) { historyEl.style.display = 'none'; }
    if (suggestionsEl) { suggestionsEl.style.display = 'none'; }
    var composer = root.querySelector('.copilot-composer');
    if (composer) { composer.style.display = 'none'; }
    if (docsPanel) { docsPanel.style.display = ''; }
    fetchDocuments();
}

function hideDocumentsPanel() {
    docsPanelActive = false;
    if (docsPanel) { docsPanel.style.display = 'none'; }
    if (historyEl) { historyEl.style.display = ''; }
    if (suggestionsEl) { suggestionsEl.style.display = ''; }
    var composer = root.querySelector('.copilot-composer');
    if (composer) { composer.style.display = ''; }
}

async function fetchDocuments() {
    if (!docsPanel) { return; }
    docsPanel.innerHTML = '<div class="copilot-doc-loading">Loading documents...</div>';

    var apiCsrf = getApiCsrfToken();
    if (!apiCsrf) {
        docsPanel.innerHTML = '<div class="copilot-doc-empty">Unable to load documents (no CSRF token).</div>';
        return;
    }

    try {
        if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
            top.restoreSession();
        }
        var url = resolveApiBaseUrl() + '/apis/default/api/copilot/documents';
        var response = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { APICSRFTOKEN: apiCsrf }
        });
        var payload = await response.json().catch(function () { return {}; });
        var docs = unwrapApiPayload(payload);

        if (!response.ok) {
            docsPanel.innerHTML = '<div class="copilot-doc-empty">Failed to load documents.</div>';
            return;
        }

        if (!Array.isArray(docs) || docs.length === 0) {
            docsPanel.innerHTML = '<div class="copilot-doc-empty">No lab reports or intake forms found for this patient.</div>';
            return;
        }

        renderDocumentsList(docs);
    } catch (e) {
        docsPanel.innerHTML = '<div class="copilot-doc-empty">Error loading documents.</div>';
    }
}

function renderDocumentsList(docs) {
    if (!docsPanel) { return; }
    var html = '<h3>Patient Documents</h3>';
    docs.forEach(function (doc) {
        var icon = doc.mimetype === 'application/pdf' ? '&#x1F4C4;' : '&#x1F4CE;';
        var dateStr = doc.date ? new Date(doc.date).toLocaleDateString() : '';
        var sizeStr = doc.size ? formatFileSize(doc.size) : '';
        var meta = [dateStr, doc.category, sizeStr].filter(Boolean).join(' \u00B7 ');
        html += '<div class="copilot-doc-item">' +
            '<span class="copilot-doc-icon">' + icon + '</span>' +
            '<div class="copilot-doc-info">' +
            '<div class="copilot-doc-name">' + escapeHtml(doc.name || 'Untitled') + '</div>' +
            '<div class="copilot-doc-meta">' + escapeHtml(meta) + '</div>' +
            '</div></div>';
    });
    docsPanel.innerHTML = html;
}

function formatFileSize(bytes) {
    if (bytes < 1024) { return bytes + ' B'; }
    if (bytes < 1048576) { return Math.round(bytes / 1024) + ' KB'; }
    return (bytes / 1048576).toFixed(1) + ' MB';
}

if (docsButton) {
    docsButton.addEventListener('click', function () {
        if (docsPanelActive) {
            hideDocumentsPanel();
        } else {
            showDocumentsPanel();
        }
    });
}
```

- [ ] **Step 5: Add escapeHtml helper if not already present**

Check if `escapeHtml` exists in the file. If not, add it near the other utility functions:

```javascript
function escapeHtml(str) {
    var div = document.createElement('div');
    div.appendChild(document.createTextNode(str));
    return div.innerHTML;
}
```

- [ ] **Step 6: Hide documents panel on "New conversation" and "Clear view"**

In the existing click handlers for `newButton` and `clearButton`, add `hideDocumentsPanel()` at the start of each handler so switching back to chat also closes the documents panel.

Find where `newButton.addEventListener('click', ...)` is and add `hideDocumentsPanel();` as the first line inside the callback. Same for `clearButton`.

- [ ] **Step 7: Reset documents state in reinit()**

In the `reinit` function, add after `clearTranscriptView();`:

```javascript
docsPanelActive = false;
if (docsPanel) { docsPanel.style.display = 'none'; docsPanel.innerHTML = ''; }
if (historyEl) { historyEl.style.display = ''; }
if (suggestionsEl) { suggestionsEl.style.display = ''; }
var composer = root.querySelector('.copilot-composer');
if (composer) { composer.style.display = ''; }
```

- [ ] **Step 8: Test the documents panel**

1. Upload a document to a patient via Patient > Documents > Lab Report category
2. Open the copilot widget
3. Click "Documents" button — panel shows with the document listed
4. Click "Documents" again — returns to chat view
5. Test with a patient that has no documents — shows empty state message

- [ ] **Step 9: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/public/js/copilot-chat.js \
       interface/modules/custom_modules/oe-module-clinical-copilot/public/css/copilot-chat.css
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): add documents panel listing lab reports and intake forms"
```

---

## Verification Checklist

After all tasks are complete:

1. Open a patient chart — copilot widget appears
2. Click minimize — widget collapses to header bar only
3. Refresh — collapsed state persists
4. Expand — full widget returns
5. Click Documents — chat area hides, documents panel shows
6. Documents panel lists any Lab Report or Patient Information docs for this patient
7. Click Documents again — returns to chat
8. "New conversation" button also closes documents panel
9. Switch patients — documents panel resets correctly

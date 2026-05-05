# Stage 1: Document Ingestion Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** When the copilot widget loads, silently extract structured data from un-processed Lab Report and Patient Information documents, persist derived facts into OpenEMR's procedure and lists tables with full traceability and deduplication.

**Architecture:** New `POST /api/copilot/extract-documents` endpoint orchestrates the pipeline: fetch patient documents, check dedup, read file bytes, send to Python sidecar for extraction, persist results. Frontend fires this on init and ignores the response. The `GET /api/copilot/documents` endpoint gains an `extracted` flag per document.

**Tech Stack:** PHP 8.2 (OpenEMR module), vanilla JavaScript, Python FastAPI sidecar (existing)

---

## File Structure

All paths relative to `interface/modules/custom_modules/oe-module-clinical-copilot/`

| File | Responsibility |
|------|---------------|
| `src/Service/DocumentStorageService.php` | Real DB writes for lab results (procedure chain) and intake data (lists table) |
| `src/Controller/CopilotController.php` | New `extractDocuments()` method, update `documents()` to include `extracted` flag |
| `src/Bootstrap.php` | Register `POST /api/copilot/extract-documents` route |
| `public/js/copilot-chat.js` | Fire extraction on init/reinit, show extraction status in Documents panel |
| `public/css/copilot-chat.css` | Extraction status indicator styles |

---

### Task 1: Implement `persistLabResults()` in DocumentStorageService

**Files:**
- Modify: `src/Service/DocumentStorageService.php`

- [ ] **Step 1: Replace the stub `persistLabResults()` method**

Replace the entire `persistLabResults` method body with real DB writes. The method creates a `procedure_order` → `procedure_report` → `procedure_result` chain, with each result's `document_id` set for traceability.

```php
public function persistLabResults(string $patientUuid, int $documentId, array $extractedLabs): void
{
    $results = $extractedLabs['results'] ?? [];
    if (!is_array($results) || $results === []) {
        return;
    }

    // Resolve pid from UUID
    $pid = $this->resolvePidFromUuid($patientUuid);
    if ($pid <= 0) {
        $this->logger->warning('Cannot persist lab results: unable to resolve pid', [
            'patient_uuid' => $patientUuid,
        ]);
        return;
    }

    // Determine earliest collection date from results
    $earliestDate = null;
    foreach ($results as $r) {
        if (!is_array($r)) {
            continue;
        }
        $d = $r['collection_date'] ?? null;
        if (is_string($d) && ($earliestDate === null || $d < $earliestDate)) {
            $earliestDate = $d;
        }
    }
    $collectionDate = $earliestDate ?? date('Y-m-d H:i:s');
    $now = date('Y-m-d H:i:s');

    // 1. Create procedure_order
    $orderId = \OpenEMR\Common\Database\QueryUtils::sqlInsert(
        "INSERT INTO procedure_order
            (patient_id, date_ordered, date_collected, order_status,
             history_order, procedure_order_type, activity)
         VALUES (?, ?, ?, 'complete', '1', 'laboratory_test', 1)",
        [$pid, $now, $collectionDate]
    );

    // 2. Create procedure_report
    $reportId = \OpenEMR\Common\Database\QueryUtils::sqlInsert(
        "INSERT INTO procedure_report
            (procedure_order_id, procedure_order_seq, date_collected,
             date_report, report_status)
         VALUES (?, 1, ?, ?, 'final')",
        [$orderId, $collectionDate, $now]
    );

    // 3. Create procedure_result per extracted test
    foreach ($results as $result) {
        if (!is_array($result)) {
            continue;
        }
        $abnormal = !empty($result['abnormal_flag']) ? 'yes' : 'no';
        $resultDate = $result['collection_date'] ?? $collectionDate;

        \OpenEMR\Common\Database\QueryUtils::sqlInsert(
            "INSERT INTO procedure_result
                (procedure_report_id, result_text, result, units, `range`,
                 `date`, abnormal, document_id, result_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'final')",
            [
                $reportId,
                $result['test_name'] ?? '',
                $result['value'] ?? '',
                $result['unit'] ?? '',
                $result['reference_range'] ?? '',
                $resultDate,
                $abnormal,
                $documentId,
            ]
        );

        $this->logger->info('Persisted lab result', [
            'patient_uuid' => $patientUuid,
            'document_id' => $documentId,
            'test_name' => $result['test_name'] ?? 'unknown',
            'procedure_report_id' => $reportId,
        ]);
    }
}
```

- [ ] **Step 2: Add the `resolvePidFromUuid()` helper method**

Add this private method at the bottom of the class (before the closing brace):

```php
private function resolvePidFromUuid(string $patientUuid): int
{
    $row = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
        "SELECT pid FROM patient_data WHERE uuid = ?",
        [\OpenEMR\Common\Uuid\UuidRegistry::uuidToBytes($patientUuid)]
    );

    if ($row === [] || !isset($row[0]['pid'])) {
        return 0;
    }

    return (int) $row[0]['pid'];
}
```

- [ ] **Step 3: Add the UuidRegistry use statement**

No `use` statement needed — `UuidRegistry` and `QueryUtils` are referenced fully-qualified inline, matching the existing pattern in this file.

- [ ] **Step 4: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DocumentStorageService.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): implement persistLabResults with procedure chain writes"
```

---

### Task 2: Implement `persistIntakeData()` in DocumentStorageService

**Files:**
- Modify: `src/Service/DocumentStorageService.php`

- [ ] **Step 1: Replace the stub `persistIntakeData()` method**

Replace the entire `persistIntakeData` method body with real DB writes to the `lists` table. Each row gets a traceability marker in `comments`.

```php
public function persistIntakeData(string $patientUuid, int $documentId, array $extractedIntake): void
{
    $pid = $this->resolvePidFromUuid($patientUuid);
    if ($pid <= 0) {
        $this->logger->warning('Cannot persist intake data: unable to resolve pid', [
            'patient_uuid' => $patientUuid,
        ]);
        return;
    }

    $now = date('Y-m-d H:i:s');
    $marker = '[copilot:extracted:doc_id:' . $documentId . ']';

    // Allergies
    $allergies = $extractedIntake['allergies'] ?? [];
    if (is_array($allergies)) {
        foreach ($allergies as $allergy) {
            if (!is_array($allergy)) {
                continue;
            }
            $title = $allergy['name'] ?? $allergy['title'] ?? '';
            if ($title === '') {
                continue;
            }
            $this->insertListRow($pid, 'allergy', $title, $now, $marker);
        }
    }

    // Medications
    $medications = $extractedIntake['current_medications'] ?? [];
    if (is_array($medications)) {
        foreach ($medications as $med) {
            if (!is_array($med)) {
                continue;
            }
            $title = $med['name'] ?? $med['title'] ?? '';
            if ($title === '') {
                continue;
            }
            $this->insertListRow($pid, 'medication', $title, $now, $marker);
        }
    }

    // Chief concern as medical problem
    $chiefConcern = $extractedIntake['chief_concern'] ?? '';
    if (is_string($chiefConcern) && $chiefConcern !== '') {
        $this->insertListRow($pid, 'medical_problem', $chiefConcern, $now, $marker);
    }

    // Family history
    $familyHistory = $extractedIntake['family_history'] ?? [];
    if (is_array($familyHistory)) {
        foreach ($familyHistory as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $condition = $entry['condition'] ?? $entry['title'] ?? '';
            if ($condition === '') {
                continue;
            }
            $relation = $entry['relation'] ?? '';
            $comment = ($relation !== '' ? $relation . ' — ' : '') . $marker;
            $this->insertListRow($pid, 'family_history', $condition, $now, $comment);
        }
    }

    $this->logger->info('Persisted intake data', [
        'patient_uuid' => $patientUuid,
        'document_id' => $documentId,
        'allergy_count' => is_array($allergies) ? count($allergies) : 0,
        'medication_count' => is_array($medications) ? count($medications) : 0,
        'family_history_count' => is_array($familyHistory) ? count($familyHistory) : 0,
        'has_chief_concern' => $chiefConcern !== '',
    ]);
}
```

- [ ] **Step 2: Add the `insertListRow()` helper method**

Add this private method after `resolvePidFromUuid()`:

```php
private function insertListRow(int $pid, string $type, string $title, string $date, string $comments): void
{
    \OpenEMR\Common\Database\QueryUtils::sqlInsert(
        "INSERT INTO lists (pid, type, title, begdate, `date`, comments, activity, `user`)
         VALUES (?, ?, ?, ?, ?, ?, 1, 'copilot')",
        [$pid, $type, $title, $date, $date, $comments]
    );
}
```

- [ ] **Step 3: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DocumentStorageService.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): implement persistIntakeData with lists table writes"
```

---

### Task 3: Add dedup check methods to DocumentStorageService

**Files:**
- Modify: `src/Service/DocumentStorageService.php`
- Modify: `src/Service/DocumentStorageServiceInterface.php`

- [ ] **Step 1: Add `isDocumentExtracted()` to the interface**

In `DocumentStorageServiceInterface.php`, add after the `persistIntakeData` declaration:

```php
/**
 * Check if a document has already been extracted (dedup guard).
 */
public function isDocumentExtracted(int $documentId, int $pid): bool;
```

- [ ] **Step 2: Implement `isDocumentExtracted()` in DocumentStorageService**

Add this public method after `persistIntakeData()`:

```php
public function isDocumentExtracted(int $documentId, int $pid): bool
{
    // Check labs: procedure_result rows linked to this document
    $labRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
        "SELECT COUNT(*) AS cnt FROM procedure_result WHERE document_id = ?",
        [$documentId]
    );
    if (isset($labRows[0]['cnt']) && (int) $labRows[0]['cnt'] > 0) {
        return true;
    }

    // Check intake: lists rows with the copilot extraction marker
    $marker = '%[copilot:extracted:doc_id:' . $documentId . ']%';
    $listRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
        "SELECT COUNT(*) AS cnt FROM lists WHERE pid = ? AND comments LIKE ?",
        [$pid, $marker]
    );
    if (isset($listRows[0]['cnt']) && (int) $listRows[0]['cnt'] > 0) {
        return true;
    }

    return false;
}
```

- [ ] **Step 3: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DocumentStorageService.php \
       interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DocumentStorageServiceInterface.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): add isDocumentExtracted dedup check"
```

---

### Task 4: Add `POST /api/copilot/extract-documents` endpoint

**Files:**
- Modify: `src/Controller/CopilotController.php`
- Modify: `src/Bootstrap.php`

- [ ] **Step 1: Register the route in Bootstrap.php**

In `addApiRoutes()`, add after the documents route:

```php
$event->addToRouteMap('POST /api/copilot/extract-documents', static function ($request) {
    return (new CopilotController())->extractDocuments($request);
});
```

- [ ] **Step 2: Add `extractDocuments()` method to CopilotController**

Add this method after the `documents()` method. This is the main orchestration endpoint — it fetches documents, checks dedup, reads file bytes, calls the sidecar, and persists results.

```php
/**
 * Silently extract structured data from un-processed patient documents.
 *
 * POST /api/copilot/extract-documents
 *
 * Called fire-and-forget on widget init. Processes each Lab Report and
 * Patient Information document that hasn't been extracted yet.
 */
public function extractDocuments(HttpRestRequest $request): Response
{
    ob_start();

    RestConfig::request_authorization_check($request, 'patients', 'demo');

    $patientUuid = $this->patientContextResolver->resolveActivePatientUuidString($request);
    if ($patientUuid === '') {
        ob_end_clean();
        return RestControllerHelper::responseHandler(['error' => 'No active patient in session.'], null, 400);
    }

    if (!$this->hasPatientAccess($request, $patientUuid)) {
        ob_end_clean();
        return RestControllerHelper::responseHandler(['error' => 'Not authorized for this patient.'], null, 403);
    }

    $pid = (int) $request->getSession()->get('pid', 0);

    // Fetch all Lab Report + Patient Information documents
    $sql = "SELECT d.id, d.url, d.mimetype, c.name AS category
            FROM documents d
            JOIN categories_to_documents ctd ON ctd.document_id = d.id
            JOIN categories c ON c.id = ctd.category_id
            WHERE d.foreign_id = ?
              AND d.deleted = 0
              AND c.name IN ('Lab Report', 'Patient Information')
            ORDER BY d.date DESC";

    $documents = \OpenEMR\Common\Database\QueryUtils::fetchRecords($sql, [$pid]);

    $storage = new \OpenEMR\Modules\ClinicalCopilot\Service\DocumentStorageService();
    $sidecar = new \OpenEMR\Modules\ClinicalCopilot\Service\SidecarClient();

    $total = count($documents);
    $extracted = 0;
    $skipped = 0;
    $errors = [];

    foreach ($documents as $doc) {
        $docId = (int) $doc['id'];
        $category = $doc['category'] ?? '';

        // Dedup: skip if already extracted
        if ($storage->isDocumentExtracted($docId, $pid)) {
            $skipped++;
            continue;
        }

        // Map category to doc_type for the sidecar
        $docType = $category === 'Lab Report' ? 'lab_pdf' : 'intake_form';

        // Read file bytes from OpenEMR document storage
        try {
            $document = new \Document($docId);
            $fileBytes = $document->get_data();
            if ($fileBytes === '' || $fileBytes === false) {
                $errors[] = ['document_id' => $docId, 'error' => 'empty_file'];
                continue;
            }
        } catch (\Throwable $e) {
            $errors[] = ['document_id' => $docId, 'error' => 'read_failed'];
            error_log('[CopilotController] Failed to read document ' . $docId . ': ' . $e->getMessage());
            continue;
        }

        // Send to sidecar for extraction
        $fileBase64 = base64_encode($fileBytes);
        $result = $sidecar->extract($fileBase64, $docType, $patientUuid);

        if (isset($result['error']) && $result['error'] !== null) {
            $errors[] = ['document_id' => $docId, 'error' => $result['error']];
            continue;
        }

        $extractedData = $result['extracted_data'] ?? null;
        if (!is_array($extractedData)) {
            $errors[] = ['document_id' => $docId, 'error' => 'no_extracted_data'];
            continue;
        }

        // Persist derived facts
        if ($docType === 'lab_pdf') {
            $storage->persistLabResults($patientUuid, $docId, $extractedData);
        } else {
            $storage->persistIntakeData($patientUuid, $docId, $extractedData);
        }

        $extracted++;
    }

    $strayOutput = ob_get_clean();
    if ($strayOutput !== '' && $strayOutput !== false) {
        error_log('[CopilotController] Discarded stray output (extract-documents): ' . substr($strayOutput, 0, 500));
    }

    return RestControllerHelper::responseHandler([
        'total' => $total,
        'extracted' => $extracted,
        'skipped' => $skipped,
        'errors' => $errors,
    ], null, 200);
}
```

- [ ] **Step 3: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Controller/CopilotController.php \
       interface/modules/custom_modules/oe-module-clinical-copilot/src/Bootstrap.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): add POST /api/copilot/extract-documents endpoint"
```

---

### Task 5: Add `extracted` flag to `GET /api/copilot/documents` response

**Files:**
- Modify: `src/Controller/CopilotController.php`

- [ ] **Step 1: Update the `documents()` method to include extraction status**

Replace the document-building loop in the `documents()` method (the `foreach ($results as $row)` block) with a version that checks extraction status per document:

```php
$storage = new \OpenEMR\Modules\ClinicalCopilot\Service\DocumentStorageService();

$documents = [];
foreach ($results as $row) {
    $docId = (int) $row['id'];
    $documents[] = [
        'id' => $docId,
        'name' => $row['name'],
        'date' => $row['date'],
        'category' => $row['category'],
        'mimetype' => $row['mimetype'],
        'size' => (int) $row['size'],
        'extracted' => $storage->isDocumentExtracted($docId, $pid),
    ];
}
```

- [ ] **Step 2: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Controller/CopilotController.php
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): add extracted flag to documents endpoint response"
```

---

### Task 6: Fire extraction on widget init and show status in Documents panel

**Files:**
- Modify: `public/js/copilot-chat.js`
- Modify: `public/css/copilot-chat.css`

- [ ] **Step 1: Add `triggerExtraction()` function**

In `copilot-chat.js`, add this function after the `escapeHtml()` function (around line 199):

```javascript
function triggerExtraction() {
    var apiCsrf = getApiCsrfToken();
    if (!apiCsrf) { return; }
    try {
        if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
            top.restoreSession();
        }
        fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/extract-documents', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { APICSRFTOKEN: apiCsrf }
        });
        // Fire and forget — no .then()
    } catch (e) {
        // Silently ignore extraction errors
    }
}
```

- [ ] **Step 2: Call `triggerExtraction()` on widget init**

At the end of the init section (just before the `window.ClinicalCopilot = {` line, around line 1240), add:

```javascript
triggerExtraction();
```

- [ ] **Step 3: Call `triggerExtraction()` on reinit**

Inside the `reinit` function, after the briefing restore/fetch block (just before the closing `}` of reinit), add:

```javascript
triggerExtraction();
```

- [ ] **Step 4: Update `renderDocumentsList()` to show extraction status**

Replace the `renderDocumentsList` function with a version that shows a status indicator:

```javascript
function renderDocumentsList(docs) {
    if (!docsPanel) { return; }
    var html = '<h3>Patient Documents</h3>';
    docs.forEach(function (doc) {
        var icon = doc.mimetype === 'application/pdf' ? '&#x1F4C4;' : '&#x1F4CE;';
        var dateStr = doc.date ? new Date(doc.date).toLocaleDateString() : '';
        var sizeStr = doc.size ? formatFileSize(doc.size) : '';
        var meta = [dateStr, doc.category, sizeStr].filter(Boolean).join(' \u00B7 ');
        var statusHtml = doc.extracted
            ? '<span class="copilot-doc-status copilot-doc-extracted" title="Extracted">&#x2713;</span>'
            : '';
        html += '<div class="copilot-doc-item">' +
            '<span class="copilot-doc-icon">' + icon + '</span>' +
            '<div class="copilot-doc-info">' +
            '<div class="copilot-doc-name">' + escapeHtml(doc.name || 'Untitled') + statusHtml + '</div>' +
            '<div class="copilot-doc-meta">' + escapeHtml(meta) + '</div>' +
            '</div></div>';
    });
    docsPanel.innerHTML = html;
}
```

- [ ] **Step 5: Add extraction status CSS**

Append to `copilot-chat.css`:

```css
/* -- Extraction status indicator -- */

.copilot-doc-status {
    display: inline-block;
    margin-left: 0.4rem;
    font-size: 0.7rem;
    vertical-align: middle;
}

.copilot-doc-extracted {
    color: #166534;
    background: #dcfce7;
    border-radius: 50%;
    width: 1rem;
    height: 1rem;
    line-height: 1rem;
    text-align: center;
    font-weight: 700;
}
```

- [ ] **Step 6: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/public/js/copilot-chat.js \
       interface/modules/custom_modules/oe-module-clinical-copilot/public/css/copilot-chat.css
git commit --trailer "Assisted-by: Claude Code" -m "feat(copilot): fire extraction on init and show status in documents panel"
```

---

## Verification Checklist

After all tasks are complete:

1. Upload a lab PDF to a patient via Patient > Documents > Lab Report category
2. Upload an intake form PDF via Patient > Documents > Patient Information category
3. Open the patient chart — copilot widget loads, silently fires extraction
4. Wait a few seconds, then click Documents — documents show green checkmarks
5. Check OpenEMR database:
   - `procedure_order` has a new row for the lab with `history_order = '1'`
   - `procedure_report` linked to that order with `report_status = 'final'`
   - `procedure_result` rows with `document_id` pointing to the source document
   - `lists` rows with `[copilot:extracted:doc_id:N]` in comments
6. Refresh the page — extraction is skipped (dedup), no duplicate records created
7. Switch patients — extraction fires for the new patient
8. Patient's Labs tab shows the extracted lab results

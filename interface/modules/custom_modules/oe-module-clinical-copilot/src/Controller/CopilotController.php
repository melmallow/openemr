<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Controller;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\AuditEventLogger;
use OpenEMR\Modules\ClinicalCopilot\Repository\FeedbackRepository;
use OpenEMR\Modules\ClinicalCopilot\Service\ConversationService;
use OpenEMR\Modules\ClinicalCopilot\Service\CopilotOrchestrator;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientContextResolver;
use OpenEMR\RestControllers\Config\RestConfig;
use OpenEMR\RestControllers\RestControllerHelper;
use Symfony\Component\HttpFoundation\Response;

final readonly class CopilotController
{
    /** Maximum allowed message length (characters) to prevent token waste and abuse. */
    private const MAX_MESSAGE_LENGTH = 4000;

    public function __construct(
        private CopilotConfig $config = new CopilotConfig(),
        private CopilotOrchestrator $orchestrator = new CopilotOrchestrator(),
        private ConversationService $conversationService = new ConversationService(),
        private AuditEventLogger $auditLogger = new AuditEventLogger(),
        private PatientContextResolver $patientContextResolver = new PatientContextResolver(),
        private FeedbackRepository $feedbackRepository = new FeedbackRepository(),
    ) {
    }

    public function status(HttpRestRequest $request): Response
    {
        RestConfig::request_authorization_check($request, 'patients', 'demo');
        return RestControllerHelper::responseHandler([
            'ok' => $this->config->isEnabled(),
            'module' => 'clinical-copilot',
            'version' => '0.1.0',
        ], null, 200);
    }

    public function chat(HttpRestRequest $request): Response
    {
        // Capture any stray output (PHP notices, echo in loaded libs, etc.)
        // that would corrupt the JSON response body.
        ob_start();

        RestConfig::request_authorization_check($request, 'patients', 'demo');

        $payload = (array) json_decode((string) file_get_contents('php://input'), true);
        $message = (string) ($payload['message'] ?? 'Prepare a pre-visit briefing.');

        // Guard against excessively long messages that waste LLM tokens
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            ob_end_clean();
            return RestControllerHelper::responseHandler(
                ['error' => 'Message too long. Please limit to ' . self::MAX_MESSAGE_LENGTH . ' characters.'],
                null,
                400
            );
        }

        $fileBase64 = isset($payload['file']) && is_string($payload['file']) ? $payload['file'] : null;
        $docType = isset($payload['doc_type']) && is_string($payload['doc_type']) ? $payload['doc_type'] : null;
        $patientUuid = $this->patientContextResolver->resolveActivePatientUuidString($request);
        $conversationUuid = isset($payload['conversationId']) && $payload['conversationId'] !== ''
            ? (string) $payload['conversationId']
            : bin2hex(random_bytes(16));

        if (!$this->config->isEnabled()) {
            ob_end_clean();
            return RestControllerHelper::responseHandler(['error' => 'Clinical Co-Pilot is disabled.'], null, 503);
        }

        if ($patientUuid === '') {
            ob_end_clean();
            return RestControllerHelper::responseHandler(['error' => 'No active patient in session. Open a patient chart first.'], null, 400);
        }

        if (!$this->hasPatientAccess($request, $patientUuid)) {
            ob_end_clean();
            return RestControllerHelper::responseHandler(['error' => 'Not authorized for this patient.'], null, 403);
        }

        $session = $request->getSession();
        $userId = (int) $session->get('authUserID', 0);

        $requestMetadata = [
            'user_id' => hash('sha256', (string) $userId),
            'session_id' => hash('sha256', session_id()),
            'patient_context' => $patientUuid !== '' ? 'present' : 'absent',
            'source' => 'openemr_clinical_copilot',
            'environment' => $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'development',
            'file_base64' => $fileBase64,
            'doc_type' => $docType,
        ];

        // Load prior turns so the LLM can answer follow-up questions in context
        $conversationHistory = $this->conversationService->getHistory($conversationUuid, $userId, $patientUuid);

        $result = $this->orchestrator->processMessage($patientUuid, $message, $requestMetadata, false, $conversationHistory);
        $this->conversationService->recordExchange(
            $conversationUuid,
            $patientUuid,
            $userId,
            $message,
            $result
        );

        $this->auditLogger->logQuery(
            (int) $session->get('pid', 0),
            (string) $session->get('authUser', ''),
            (string) $session->get('authProvider', ''),
        );

        // Strip tool_results from client response — frontend doesn't use it.
        unset($result['tool_results']);

        // Discard any stray output that accumulated during processing
        $strayOutput = ob_get_clean();
        if ($strayOutput !== '' && $strayOutput !== false) {
            error_log('[CopilotController] Discarded stray output: ' . substr($strayOutput, 0, 500));
        }

        return RestControllerHelper::responseHandler($result + ['conversationId' => $conversationUuid], null, 200);
    }

    /**
     * Fast deterministic briefing — always bypasses the LLM to return
     * structured patient data in under 4 seconds.
     */
    public function briefing(HttpRestRequest $request): Response
    {
        ob_start();

        RestConfig::request_authorization_check($request, 'patients', 'demo');

        $patientUuid = $this->patientContextResolver->resolveActivePatientUuidString($request);
        $conversationUuid = bin2hex(random_bytes(16));

        if (!$this->config->isEnabled()) {
            ob_end_clean();
            return RestControllerHelper::responseHandler(['error' => 'Clinical Co-Pilot is disabled.'], null, 503);
        }

        if ($patientUuid === '') {
            ob_end_clean();
            return RestControllerHelper::responseHandler(['error' => 'No active patient in session. Open a patient chart first.'], null, 400);
        }

        if (!$this->hasPatientAccess($request, $patientUuid)) {
            ob_end_clean();
            return RestControllerHelper::responseHandler(['error' => 'Not authorized for this patient.'], null, 403);
        }

        $session = $request->getSession();
        $userId = (int) $session->get('authUserID', 0);

        $requestMetadata = [
            'user_id' => hash('sha256', (string) $userId),
            'session_id' => hash('sha256', session_id()),
            'patient_context' => 'present',
            'source' => 'openemr_clinical_copilot',
            'environment' => $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'development',
        ];

        $message = 'Prepare a pre-visit briefing.';
        $result = $this->orchestrator->processMessage($patientUuid, $message, $requestMetadata, forceDeterministic: true);
        $this->conversationService->recordExchange(
            $conversationUuid,
            $patientUuid,
            $userId,
            $message,
            $result
        );

        $this->auditLogger->logQuery(
            (int) $session->get('pid', 0),
            (string) $session->get('authUser', ''),
            (string) $session->get('authProvider', ''),
        );

        unset($result['tool_results']);

        $strayOutput = ob_get_clean();
        if ($strayOutput !== '' && $strayOutput !== false) {
            error_log('[CopilotController] Discarded stray output (briefing): ' . substr($strayOutput, 0, 500));
        }

        return RestControllerHelper::responseHandler($result + ['conversationId' => $conversationUuid], null, 200);
    }

    public function history(string $conversationUuid, HttpRestRequest $request): Response
    {
        RestConfig::request_authorization_check($request, 'patients', 'demo');

        $patientUuid = $this->patientContextResolver->resolveActivePatientUuidString($request);
        if ($patientUuid === '') {
            return RestControllerHelper::responseHandler(['error' => 'No active patient in session. Open a patient chart first.'], null, 400);
        }

        if (!$this->hasPatientAccess($request, $patientUuid)) {
            return RestControllerHelper::responseHandler(['error' => 'Not authorized for this patient.'], null, 403);
        }

        $userId = (int) $request->getSession()->get('authUserID', 0);
        $history = $this->conversationService->getHistory($conversationUuid, $userId, $patientUuid);
        return RestControllerHelper::responseHandler(['conversationId' => $conversationUuid, 'messages' => $history], null, 200);
    }

    /**
     * Record physician feedback (thumbs up / down) for a copilot response.
     *
     * POST /api/copilot/feedback
     * Body: { request_id: string, rating: "up"|"down", comment?: string, conversation_id?: string }
     *
     * The request_id is the tracer root-span ID returned in the chat/briefing response.
     * Feedback is stored in copilot_feedback and forwarded to the observability
     * backend (LangFuse or LangSmith) via TracerInterface::createFeedback().
     *
     * Low-rated responses that passed verification are the most valuable
     * training signal for improving verifiers over time.
     *
     * HIPAA note: comments must not contain PHI. This is documented in the
     * UI but not enforced server-side — clinicians are accountable for what
     * they write in free-text fields.
     */
    public function feedback(HttpRestRequest $request): Response
    {
        RestConfig::request_authorization_check($request, 'patients', 'demo');

        $payload = (array) json_decode((string) file_get_contents('php://input'), true);

        $requestId      = trim((string) ($payload['request_id'] ?? ''));
        $rating         = trim((string) ($payload['rating'] ?? ''));
        $comment        = trim((string) ($payload['comment'] ?? ''));
        $conversationId = trim((string) ($payload['conversation_id'] ?? ''));

        if ($requestId === '') {
            return RestControllerHelper::responseHandler(['error' => 'request_id is required.'], null, 400);
        }

        if (!in_array($rating, ['up', 'down'], true)) {
            return RestControllerHelper::responseHandler(['error' => 'rating must be "up" or "down".'], null, 400);
        }

        $userId = (int) $request->getSession()->get('authUserID', 0);
        $score  = $rating === 'up' ? 1.0 : 0.0;

        // Store in local DB (for analysis independent of observability backend).
        $this->feedbackRepository->record(
            requestId: $requestId,
            conversationUuidHex: $conversationId,
            userId: $userId,
            rating: $rating,
            comment: $comment,
        );

        // Forward to tracer backend (LangFuse or LangSmith) so ratings appear
        // alongside traces in the observability dashboard.
        $this->orchestrator->recordFeedback($requestId, $score, $comment);

        return RestControllerHelper::responseHandler(['ok' => true], null, 200);
    }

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

        return RestControllerHelper::responseHandler($documents, null, 200);
    }

    /**
     * Delete a document and all its extracted data (labs, allergies, medications, etc.).
     *
     * DELETE /api/copilot/documents/:documentId
     */
    public function deleteDocument(HttpRestRequest $request, int $documentId): Response
    {
        ob_start();

        try {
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

            // Verify the document belongs to this patient
            $docRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT id FROM documents WHERE id = ? AND foreign_id = ? AND deleted = 0",
                [$documentId, $pid]
            );

            if ($docRows === []) {
                ob_end_clean();
                return RestControllerHelper::responseHandler(['error' => 'Document not found.'], null, 404);
            }

            $storage = new \OpenEMR\Modules\ClinicalCopilot\Service\DocumentStorageService();
            $storage->deleteDocumentAndExtractions($documentId, $pid);

            ob_end_clean();

            return RestControllerHelper::responseHandler(['deleted' => true, 'document_id' => $documentId], null, 200);
        } catch (\Throwable $e) {
            ob_end_clean();
            error_log('[CopilotController] deleteDocument error: ' . $e->getMessage());
            return RestControllerHelper::responseHandler(['error' => 'Failed to delete document.'], null, 500);
        }
    }

    /**
     * Upload a document (Lab Report or Intake Form) for the active patient.
     *
     * POST /api/copilot/documents/upload
     * Body: { file: base64, filename: string, category: "Lab Report"|"Patient Information", mimetype?: string }
     */
    public function uploadDocument(HttpRestRequest $request): Response
    {
        ob_start();

        try {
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

            $payload = (array) json_decode((string) file_get_contents('php://input'), true);
            $fileBase64 = trim((string) ($payload['file'] ?? ''));
            $filename   = trim((string) ($payload['filename'] ?? ''));
            $category   = trim((string) ($payload['category'] ?? ''));
            $mimetype   = trim((string) ($payload['mimetype'] ?? 'application/pdf'));

            if ($fileBase64 === '' || $filename === '') {
                ob_end_clean();
                return RestControllerHelper::responseHandler(['error' => 'file and filename are required.'], null, 400);
            }

            $allowedCategories = ['Lab Report', 'Patient Information'];
            if (!in_array($category, $allowedCategories, true)) {
                ob_end_clean();
                return RestControllerHelper::responseHandler(['error' => 'category must be "Lab Report" or "Patient Information".'], null, 400);
            }

            if (!self::isSupportedMimetype($mimetype)) {
                ob_end_clean();
                return RestControllerHelper::responseHandler(['error' => 'Unsupported file type.'], null, 400);
            }

            $fileBytes = base64_decode($fileBase64, true);
            if ($fileBytes === false || $fileBytes === '') {
                ob_end_clean();
                return RestControllerHelper::responseHandler(['error' => 'Invalid base64 file data.'], null, 400);
            }

            $pid = (int) $request->getSession()->get('pid', 0);

            // Look up the category ID
            $catRow = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT id FROM categories WHERE name = ?",
                [$category]
            );
            if ($catRow === []) {
                ob_end_clean();
                return RestControllerHelper::responseHandler(['error' => 'Category not found in database.'], null, 500);
            }
            $categoryId = (int) $catRow[0]['id'];

            // Create the document via OpenEMR's Document class
            $doc = new \Document();
            $error = $doc->createDocument(
                $pid,
                $categoryId,
                $filename,
                $mimetype,
                $fileBytes,
            );

            if ($error !== '') {
                ob_end_clean();
                error_log('[CopilotController] createDocument error: ' . $error);
                return RestControllerHelper::responseHandler(['error' => 'Failed to store document: ' . $error], null, 500);
            }

            $documentId = (int) $doc->get_id();

            ob_end_clean();

            return RestControllerHelper::responseHandler([
                'document_id' => $documentId,
                'filename' => $filename,
                'category' => $category,
            ], null, 200);
        } catch (\Throwable $e) {
            ob_end_clean();
            error_log('[CopilotController] uploadDocument error: ' . $e->getMessage());
            return RestControllerHelper::responseHandler(['error' => 'Failed to upload document.'], null, 500);
        }
    }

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
            $mimetype = $doc['mimetype'] ?? 'application/pdf';

            // Skip unsupported MIME types
            if (!self::isSupportedMimetype($mimetype)) {
                $errors[] = ['document_id' => $docId, 'error' => 'unsupported_mimetype'];
                continue;
            }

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
            $result = $sidecar->extract($fileBase64, $docType, $patientUuid, '', $mimetype);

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

            // Store the raw strict-schema extraction JSON
            $storage->persistRawExtraction($pid, $docId, $docType, $extractedData);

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

    /**
     * Return extracted lab results and intake data stored for the active patient.
     * Used by the dev debug panel in the Documents tab.
     *
     * GET /api/copilot/extracted-data
     */
    public function extractedData(HttpRestRequest $request): Response
    {
        ob_start();

        try {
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
            $storage = new \OpenEMR\Modules\ClinicalCopilot\Service\DocumentStorageService();

            // ── Lab results extracted from documents ──────────────────────────────
            $labRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT
                    pr.result_text  AS test_name,
                    pr.result       AS value,
                    pr.units,
                    pr.`range`      AS reference_range,
                    pr.abnormal,
                    pr.date         AS collection_date,
                    pr.document_id,
                    d.name          AS document_name,
                    pr.comments     AS source_citation_json
                 FROM procedure_result pr
                 LEFT JOIN documents d ON d.id = pr.document_id
                 WHERE d.foreign_id = ?
                   AND d.deleted = 0
                 ORDER BY pr.document_id, pr.procedure_result_id",
                [$pid]
            );

            // Decode source_citation JSON stored in comments
            foreach ($labRows as &$row) {
                $raw = $row['source_citation_json'] ?? null;
                unset($row['source_citation_json']);
                $row['source_citation'] = is_string($raw) ? json_decode($raw, true) : null;
            }
            unset($row);

            // ── Intake data extracted from documents ──────────────────────────────
            $intakeRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                "SELECT type, title, comments
                 FROM lists
                 WHERE pid = ?
                   AND comments LIKE '%[copilot:extracted:doc_id:%'
                 ORDER BY type, id",
                [$pid]
            );

            // Extract source_citation JSON from comments for each intake row
            foreach ($intakeRows as &$iRow) {
                $parts = explode("\n", $iRow['comments'] ?? '', 2);
                $iRow['comments'] = $parts[0]; // keep the human-readable part
                $citJson = $parts[1] ?? null;
                $iRow['source_citation'] = is_string($citJson) ? json_decode($citJson, true) : null;
            }
            unset($iRow);

            // ── Raw strict-schema extractions ─────────────────────────────────
            $rawExtractions = $storage->getRawExtractions($pid);

            ob_end_clean();

            return RestControllerHelper::responseHandler([
                'lab_results' => $labRows,
                'intake_data' => $intakeRows,
                'raw_extractions' => $rawExtractions,
            ], null, 200);
        } catch (\Throwable $e) {
            ob_end_clean();
            error_log('[CopilotController] extractedData error: ' . $e->getMessage());
            return RestControllerHelper::responseHandler([
                'error' => 'Failed to fetch extracted data.',
            ], null, 500);
        }
    }

    /**
     * Inject the copilot widget into the **top-level frame** so it remains
     * visible across tab switches (Dashboard → Visit History, etc.).
     *
     * On first load: creates root div, loads CSS + JS into top.document.
     * On patient switch: calls ClinicalCopilot.reinit() to update the widget.
     */
    public function renderWidget(int $pid): void
    {
        if ($pid <= 0 || !$this->config->isEnabled()) {
            return;
        }
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        $moduleBase = $webRoot . '/interface/modules/custom_modules/oe-module-clinical-copilot/public';
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $apiCsrf = CsrfUtils::collectCsrfToken(session: $session, subject: 'api');
        $cacheBust = (string) (filemtime(__DIR__ . '/../../public/js/copilot-chat.js') ?: time());

        $cfg = json_encode([
            'pid' => (string) $pid,
            'apiCsrf' => $apiCsrf,
            'base' => $moduleBase,
            'webRoot' => $webRoot,
            'v' => $cacheBust,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        echo <<<SCRIPT
        <script>
        (function() {
            var c = {$cfg};
            var d = top.document;

            // Beta banner — injected once into top.document, above the nav
            if (!d.getElementById("beta-dashboard-banner")) {
                var b = d.createElement("div");
                b.id = "beta-dashboard-banner";
                b.style.cssText = "background:linear-gradient(135deg,#f3edf8,#ebe4f4);border-bottom:1px solid #d4c6e8;padding:10px 16px;font-family:system-ui,sans-serif;font-size:13px;color:#4a2d6b;";
                b.innerHTML = '<div style="display:flex;align-items:center;gap:8px;">'
                    + '<span style="background:#7b1fa2;color:white;padding:2px 8px;border-radius:10px;font-weight:600;font-size:10px;letter-spacing:0.5px;flex-shrink:0;">BETA</span>'
                    + '<span><strong>New Patient Dashboard</strong> \u2014 Now with a Vitals card with trend indicators, plus drag-and-drop customizable layouts.</span>'
                    + '</div>'
                    + '<div style="margin-top:4px;font-size:12px;opacity:0.75;">'
                    + '\u2139\ufe0f Still in beta. If the dashboard appears blank or data doesn\u2019t load, click the patient name in the header to refresh.'
                    + '</div>';
                d.body.insertBefore(b, d.body.firstChild);
            }

            if (!d.getElementById("clinical-copilot-css")) {
                var l = d.createElement("link");
                l.id = "clinical-copilot-css";
                l.rel = "stylesheet";
                l.href = c.base + "/css/copilot-chat.css?v=" + c.v;
                d.head.appendChild(l);
            }
            var r = d.getElementById("clinical-copilot-root");
            if (!r) {
                r = d.createElement("div");
                r.id = "clinical-copilot-root";
                d.body.appendChild(r);
            }
            r.dataset.pid = c.pid;
            r.dataset.apiCsrf = c.apiCsrf;
            r.dataset.webRoot = c.webRoot;
            if (top.ClinicalCopilot && top.ClinicalCopilot.reinit) {
                top.ClinicalCopilot.reinit(c.pid, c.apiCsrf);
                return;
            }
            var u = d.createElement("script");
            u.src = c.base + "/js/copilot-chat-utils.js?v=" + c.v;
            d.body.appendChild(u);
            var s = d.createElement("script");
            s.src = c.base + "/js/copilot-chat.js?v=" + c.v;
            u.onload = function() { d.body.appendChild(s); };
            u.onerror = function() { d.body.appendChild(s); };
        })();
        </script>
        SCRIPT;
    }

    private function hasPatientAccess(HttpRestRequest $request, string $patientUuid): bool
    {
        if (AclMain::aclCheckCore('admin', 'super')) {
            return true;
        }

        $resolved = $this->patientContextResolver->resolveActivePatientUuidString($request);
        return $resolved !== '' && hash_equals($resolved, $patientUuid);
    }

    /**
     * MIME types supported for document extraction (PDFs and images).
     */
    private const SUPPORTED_MIMETYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/tiff',
        'image/bmp',
    ];

    private static function isSupportedMimetype(string $mimetype): bool
    {
        return in_array($mimetype, self::SUPPORTED_MIMETYPES, true);
    }
}

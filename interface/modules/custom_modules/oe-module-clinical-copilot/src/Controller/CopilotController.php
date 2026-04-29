<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Controller;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\AuditEventLogger;
use OpenEMR\Modules\ClinicalCopilot\Service\ConversationService;
use OpenEMR\Modules\ClinicalCopilot\Service\CopilotOrchestrator;
use OpenEMR\RestControllers\Config\RestConfig;
use OpenEMR\RestControllers\RestControllerHelper;

final class CopilotController
{
    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly CopilotOrchestrator $orchestrator = new CopilotOrchestrator(),
        private readonly ConversationService $conversationService = new ConversationService(),
        private readonly AuditEventLogger $auditLogger = new AuditEventLogger(),
    ) {
    }

    public function status(HttpRestRequest $request): array
    {
        RestConfig::request_authorization_check($request, 'patients', 'demo');
        return RestControllerHelper::responseHandler([
            'ok' => $this->config->isEnabled(),
            'module' => 'clinical-copilot',
            'version' => '0.1.0',
        ], null, 200);
    }

    public function chat(HttpRestRequest $request): array
    {
        RestConfig::request_authorization_check($request, 'patients', 'demo');
        $this->assertClinicalAcl();

        $payload = (array) json_decode((string) file_get_contents('php://input'), true);
        $message = (string) ($payload['message'] ?? 'Prepare a pre-visit briefing.');
        $patientUuid = (string) ($_SESSION['puuid'] ?? $payload['patientUuid'] ?? '');
        $conversationUuid = (string) ($payload['conversationId'] ?? bin2hex(random_bytes(16)));

        if (!$this->config->isEnabled()) {
            return RestControllerHelper::responseHandler(['error' => 'Clinical Co-Pilot is disabled.'], null, 503);
        }

        if (!$this->hasPatientAccess($patientUuid)) {
            return RestControllerHelper::responseHandler(['error' => 'Not authorized for this patient.'], null, 403);
        }

        $result = $this->orchestrator->processMessage($patientUuid, $message);
        $this->conversationService->appendMessage($conversationUuid, [
            'role' => 'user',
            'content' => $message,
        ]);
        $this->conversationService->appendMessage($conversationUuid, [
            'role' => 'assistant',
            'content' => (string) ($result['content'] ?? ''),
            'citations' => $result['citations'] ?? [],
        ]);

        $this->auditLogger->logQuery((int) ($_SESSION['pid'] ?? 0));

        return RestControllerHelper::responseHandler($result + ['conversationId' => $conversationUuid], null, 200);
    }

    public function history(string $conversationUuid, HttpRestRequest $request): array
    {
        RestConfig::request_authorization_check($request, 'patients', 'demo');
        $history = $this->conversationService->getHistory($conversationUuid);
        return RestControllerHelper::responseHandler(['conversationId' => $conversationUuid, 'messages' => $history], null, 200);
    }

    public function renderWidget(int $pid): void
    {
        if ($pid <= 0 || !$this->config->isEnabled()) {
            return;
        }
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        $moduleBase = $webRoot . '/interface/modules/custom_modules/oe-module-clinical-copilot/public';
        echo '<link rel="stylesheet" href="' . attr($moduleBase . '/css/copilot-chat.css') . '">';
        echo '<div id="clinical-copilot-root" data-pid="' . attr((string) $pid) . '"></div>';
        echo '<script src="' . attr($moduleBase . '/js/copilot-chat.js') . '"></script>';
    }

    private function assertClinicalAcl(): void
    {
        $checks = [
            ['patients', 'demo'],
            ['patients', 'med'],
            ['patients', 'rx'],
            ['patients', 'lab'],
            ['encounters', 'notes'],
        ];
        foreach ($checks as [$section, $permission]) {
            if (!AclMain::aclCheckCore($section, $permission)) {
                throw new \RuntimeException('Missing required ACL for Clinical Co-Pilot.');
            }
        }
    }

    private function hasPatientAccess(string $patientUuid): bool
    {
        if (AclMain::aclCheckCore('admin', 'super')) {
            return true;
        }

        $sessionPid = (string) ($_SESSION['puuid'] ?? '');
        return $sessionPid !== '' && hash_equals($sessionPid, $patientUuid);
    }
}

<?php

declare(strict_types=1);

/**
 * Clinical Co-Pilot bootstrap.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
 * @author Melissa Hargis
 * @copyright Copyright (c) 2026 OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\ClinicalCopilot;

use OpenEMR\Events\Patient\PatientUpdatedEvent;
use OpenEMR\Events\PatientDemographics\RenderEvent as PatientRenderEvent;
use OpenEMR\Events\RestApiExtend\RestApiCreateEvent;
use OpenEMR\Modules\ClinicalCopilot\Controller\CopilotController;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheService;
use OpenEMR\Services\PatientService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class Bootstrap
{
    public function __construct(private readonly EventDispatcherInterface $eventDispatcher)
    {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(RestApiCreateEvent::EVENT_HANDLE, $this->addApiRoutes(...));
        $this->eventDispatcher->addListener(PatientRenderEvent::EVENT_RENDER_POST_PAGELOAD, $this->injectChatWidget(...));
        $this->eventDispatcher->addListener(PatientUpdatedEvent::EVENT_HANDLE, $this->invalidateCopilotCacheOnPatientUpdate(...));
    }

    public function invalidateCopilotCacheOnPatientUpdate(PatientUpdatedEvent $event): void
    {
        $new = $event->getNewPatientData();
        if (!is_array($new) || empty($new['pid'])) {
            return;
        }
        $uuid = (new PatientService())->getUuid((string) $new['pid']);
        if (!is_string($uuid) || $uuid === '') {
            return;
        }
        (new CacheService())->invalidatePatientSlices($uuid);
    }

    public function addApiRoutes(RestApiCreateEvent $event): RestApiCreateEvent
    {
        $event->addToRouteMap('GET /api/copilot/status', static function ($request) {
            return (new CopilotController())->status($request);
        });

        $event->addToRouteMap('POST /api/copilot/chat', static function ($request) {
            return (new CopilotController())->chat($request);
        });

        $event->addToRouteMap('GET /api/copilot/briefing', static function ($request) {
            return (new CopilotController())->briefing($request);
        });

        $event->addToRouteMap('GET /api/copilot/history/:conversationUuid', static function ($conversationUuid, $request) {
            return (new CopilotController())->history((string) $conversationUuid, $request);
        });

        $event->addToRouteMap('POST /api/copilot/feedback', static function ($request) {
            return (new CopilotController())->feedback($request);
        });

        $event->addToRouteMap('GET /api/copilot/documents', static function ($request) {
            return (new CopilotController())->documents($request);
        });

        $event->addToRouteMap('DELETE /api/copilot/documents/:documentId', static function ($documentId, $request) {
            return (new CopilotController())->deleteDocument($request, (int) $documentId);
        });

        $event->addToRouteMap('POST /api/copilot/documents/upload', static function ($request) {
            return (new CopilotController())->uploadDocument($request);
        });

        $event->addToRouteMap('POST /api/copilot/extract-documents', static function ($request) {
            return (new CopilotController())->extractDocuments($request);
        });

        $event->addToRouteMap('GET /api/copilot/extracted-data', static function ($request) {
            return (new CopilotController())->extractedData($request);
        });

        return $event;
    }

    public function injectChatWidget(PatientRenderEvent $event): void
    {
        (new CopilotController())->renderWidget((int) $event->getPid());
    }
}

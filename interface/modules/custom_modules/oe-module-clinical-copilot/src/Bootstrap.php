<?php

declare(strict_types=1);

/**
 * Clinical Co-Pilot bootstrap.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
 * @author ChatGPT
 * @copyright Copyright (c) 2026 OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\ClinicalCopilot;

use OpenEMR\Events\PatientDemographics\RenderEvent as PatientRenderEvent;
use OpenEMR\Events\RestApiExtend\RestApiCreateEvent;
use OpenEMR\Modules\ClinicalCopilot\Controller\CopilotController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Bootstrap
{
    public function __construct(private readonly EventDispatcherInterface $eventDispatcher)
    {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(RestApiCreateEvent::EVENT_HANDLE, $this->addApiRoutes(...));
        $this->eventDispatcher->addListener(PatientRenderEvent::EVENT_RENDER_POST_PAGELOAD, $this->injectChatWidget(...));
    }

    public function addApiRoutes(RestApiCreateEvent $event): RestApiCreateEvent
    {
        $event->addToRouteMap('GET /api/copilot/status', static function ($request) {
            return (new CopilotController())->status($request);
        });

        $event->addToRouteMap('POST /api/copilot/chat', static function ($request) {
            return (new CopilotController())->chat($request);
        });

        $event->addToRouteMap('GET /api/copilot/history/:conversationUuid', static function ($conversationUuid, $request) {
            return (new CopilotController())->history((string) $conversationUuid, $request);
        });

        return $event;
    }

    public function injectChatWidget(PatientRenderEvent $event): void
    {
        (new CopilotController())->renderWidget((int) $event->getPid());
    }
}

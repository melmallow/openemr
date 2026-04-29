# Clinical Co-Pilot Module

This module provides an AI-assisted, read-only clinical copilot for OpenEMR.

## Implemented Surfaces

- API endpoints:
  - `GET /api/copilot/status`
  - `POST /api/copilot/chat`
  - `GET /api/copilot/history/:conversationUuid`
- Patient demographics page widget injection for chat UI.
- Clinical data tools over existing OpenEMR service layer.
- Response verification pass with source attribution and deterministic rule hooks.
- Basic observability stubs (audit logger + trace logger).
- Eval and unit-test scaffolding under `tests/`.

## Security and Access Boundaries

- Route-level auth via OpenEMR REST authorization path.
- ACL checks enforced for required clinical scopes.
- Patient scope check uses active session patient context unless admin.
- Module is read-only and does not write to clinical records.

## Compliance Notes

- External trace payloads should avoid direct PHI and use hashed identifiers.
- Prompt/user content should be treated as untrusted input.
- Conversation retention should be governed by local policy and can be transitioned from session-backed storage to database-backed retention windows.

## Reliability and Failure Modes

- Tool execution is isolated per tool name.
- Verification status is attached to each response.
- The controller returns explicit error responses for unauthorized and disabled states.


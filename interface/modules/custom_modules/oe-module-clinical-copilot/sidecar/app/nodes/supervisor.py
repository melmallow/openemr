"""Supervisor node: decides which workers to invoke."""

import time
from datetime import datetime, timezone

from app.state import CopilotState


def needs_evidence(message: str, extracted_data: dict | None) -> bool:
    """Heuristic: does the message or extracted data suggest evidence retrieval?"""
    evidence_keywords = [
        "guideline",
        "recommend",
        "evidence",
        "should",
        "standard of care",
        "best practice",
        "treatment",
        "manage",
        "target",
        "goal",
        "what changed",
        "pay attention",
    ]
    msg_lower = message.lower()
    if any(kw in msg_lower for kw in evidence_keywords):
        return True
    # If we extracted abnormal labs, we should retrieve guidelines
    if extracted_data and extracted_data.get("results"):
        for result in extracted_data.get("results", []):
            if isinstance(result, dict) and result.get("abnormal_flag"):
                return True
    return True  # default: always try evidence retrieval


def supervisor(state: CopilotState) -> CopilotState:
    """Decide which workers to route to."""
    t0 = time.time()

    decisions: list[str] = []
    reasons: list[str] = []

    if state.get("doc_file") is not None:
        decisions.append("intake_extractor")
        reasons.append("Document attached")

    if needs_evidence(state.get("user_message", ""), state.get("extracted_data")):
        decisions.append("evidence_retriever")
        reasons.append("Clinical evidence needed")

    if not decisions:
        decisions.append("evidence_retriever")
        reasons.append("Default: always try evidence")

    latency_ms = int((time.time() - t0) * 1000)

    trace_entry = {
        "node": "supervisor",
        "decision": decisions,
        "reason": " + ".join(reasons),
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "latency_ms": latency_ms,
    }

    tool_trace = list(state.get("tool_trace", []))
    tool_trace.append(trace_entry)

    return {**state, "tool_trace": tool_trace, "_next": decisions}

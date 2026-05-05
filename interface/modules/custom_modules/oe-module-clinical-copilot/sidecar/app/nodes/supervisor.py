"""Supervisor node: decides which workers to invoke based on pipeline state."""

import time
from datetime import datetime, timezone

from app.state import CopilotState


def supervisor(state: CopilotState) -> CopilotState:
    """Route to the next worker based on what has and hasn't been completed.

    Progression:
      1. Document present but not yet extracted → intake_extractor
      2. No evidence retrieved yet → evidence_retriever
      3. Both facts and evidence available → synthesizer
    """
    t0 = time.time()

    decisions: list[str] = []
    reasons: list[str] = []

    has_doc = state.get("doc_file") is not None
    has_extracted = state.get("extracted_data") is not None
    has_evidence = bool(state.get("evidence_chunks"))

    # Step 1: Extract structured data from document if not yet done
    if has_doc and not has_extracted:
        decisions.append("intake_extractor")
        reasons.append("Document present, extraction needed")

    # Step 2: Retrieve guideline evidence if not yet done
    if not has_evidence:
        decisions.append("evidence_retriever")
        reasons.append("Evidence retrieval needed")

    # Default: always retrieve evidence if no other work needed
    if not decisions:
        decisions.append("evidence_retriever")
        reasons.append("Default to evidence retrieval")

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

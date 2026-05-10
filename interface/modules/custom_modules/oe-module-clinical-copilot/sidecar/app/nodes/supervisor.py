"""Supervisor node: decides which workers to invoke based on pipeline state."""

import re
import time
from datetime import datetime, timezone

from app.observability import trace_span
from app.state import CopilotState

# ---------------------------------------------------------------------------
# Guideline-intent classifier
# ---------------------------------------------------------------------------
# Phrases that signal the user wants clinical guidance rather than a data
# lookup.  Checked case-insensitively as whole words / short phrases so that
# "should" matches "Should we …" but not "shoulder".
_GUIDELINE_PATTERNS: list[re.Pattern[str]] = [
    re.compile(p, re.IGNORECASE)
    for p in [
        r"\bshould\b",
        r"\brecommend",          # recommend / recommendation / recommended
        r"\bguideline",          # guideline / guidelines
        r"\bstandard of care\b",
        r"\bbest practice",
        r"\bevidence.based\b",
        r"\bappropriate\b",
        r"\bindicated\b",
        r"\bcontraindicated\b",
        r"\bis it safe\b",
        r"\bsafe to\b",
        r"\btarget\b",           # "what's the BP target"
        r"\bgoal\b",             # "what's the A1c goal"
        r"\bthreshold\b",
        r"\bfirst.line\b",
        r"\bsecond.line\b",
        r"\bprotocol\b",
        r"\bcriteria\b",
        r"\badvised\b",
        r"\baccording to\b",
        r"\bper guidelines?\b",
        r"\bdose adjustment\b",
        r"\bdosing\b",
        r"\bwhen should\b",
        r"\bwhat does .*guideline",
        r"\bwhat (?:are|is) the (?:recommended|standard|guideline)",
    ]
]


def _needs_guideline_evidence(message: str) -> bool:
    """Return True when the user's message signals a request for clinical guidance.

    Only questions that ask for recommendations, standards, or evidence-based
    thresholds should trigger the evidence retriever.  Plain data-lookup
    questions ("What medications is she on?", "Show me her allergies") do not.
    """
    return any(p.search(message) for p in _GUIDELINE_PATTERNS)


# ---------------------------------------------------------------------------
# Prognostic-intent classifier
# ---------------------------------------------------------------------------
_PROGNOSTIC_PATTERNS: list[re.Pattern[str]] = [
    re.compile(p, re.IGNORECASE)
    for p in [
        r"\bprogno(?:sis|stic)\b",
        r"\bsurvival\s+rate\b",
        r"\blife\s+expectancy\b",
        r"\bmortality\b",
        r"\bstaging\b",
        r"\bNYHA\b",
        r"\bCharlson\b",
        r"\bMELD\b",
        r"\bChild.Pugh\b",
        r"\bGOLD\s+stage\b",
        r"\bAPACHE\b",
        r"\bFramingham\b",
        r"\bASCVD\b",
        r"\b(?:5|10|five|ten).year\s+survival\b",
        r"\bmedian\s+survival\b",
        r"\bexpected\s+(?:outcome|course)\b",
    ]
]


def _needs_prognostic_evidence(message: str) -> bool:
    """Return True when the user's message signals a request for prognostic information."""
    return any(p.search(message) for p in _PROGNOSTIC_PATTERNS)


def supervisor(state: CopilotState) -> CopilotState:
    """Route to the next worker based on pipeline state and question intent.

    Routing logic:
      1. Document present, not yet extracted  → intake_extractor
      2. Question signals guideline intent    → evidence_retriever
      3. Neither needed                       → synthesizer directly
         (data-lookup questions answered from patient context alone)
    """
    t0 = time.time()

    has_doc = state.get("doc_file") is not None
    has_extracted = state.get("extracted_data") is not None
    has_evidence = bool(state.get("evidence_chunks"))
    message = state.get("user_message", "")

    # The supervisor is pure routing logic with no I/O, but we still wrap it
    # in a LangFuse span so the routing decision and the question-intent
    # signal are visible in the Tracing UI alongside the worker spans.
    with trace_span(
        name="supervisor",
        parent_id=state.get("request_id", ""),
        parent_observation_id=state.get("parent_observation_id", ""),
        metadata={
            "has_doc": has_doc,
            "has_extracted": has_extracted,
            "has_evidence": has_evidence,
            "message_length": len(message),
            "prognostic_intent_detected": _needs_prognostic_evidence(message),
        },
    ) as span_info:
        decisions: list[str] = []
        reasons: list[str] = []

        # Step 1: Extract document if one was uploaded and not yet processed
        if has_doc and not has_extracted:
            decisions.append("intake_extractor")
            reasons.append("Document present, extraction needed")

        # Step 2: Retrieve evidence when the question asks for guidelines or prognosis
        needs_guideline = not has_evidence and _needs_guideline_evidence(message)
        needs_prognostic = _needs_prognostic_evidence(message)

        if needs_guideline:
            decisions.append("evidence_retriever")
            reasons.append("Guideline intent detected")

        if needs_prognostic and "evidence_retriever" not in decisions:
            decisions.append("evidence_retriever")
            reasons.append("Prognostic intent detected")
        elif needs_prognostic:
            reasons.append("Prognostic intent detected")

        # Determine retrieval collection
        if needs_guideline and needs_prognostic:
            retrieval_collection = "both"
        elif needs_prognostic:
            retrieval_collection = "prognosis"
        else:
            retrieval_collection = "guidelines"

        # Step 3: No workers needed — go straight to synthesizer for data lookups
        if not decisions:
            decisions.append("synthesizer")
            reasons.append("Data lookup — no evidence retrieval needed")

        # Surface the actual routing outcome on the span so it can be
        # filtered/grouped in LangFuse without re-deriving from input.
        span = span_info.get("span")
        if span is not None:
            try:
                span.update(
                    output={"decisions": decisions, "reason": " + ".join(reasons)},
                )
            except Exception:  # noqa: BLE001 — telemetry must never break the graph
                pass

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

    return {
        **state,
        "tool_trace": tool_trace,
        "_next": decisions,
        "retrieval_collection": retrieval_collection,
        "parent_observation_id": span_info.get("span_id", "") or state.get("parent_observation_id", ""),
    }

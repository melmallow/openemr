"""Synthesizer node: generates final grounded answer from extracted data + evidence."""

import time
from datetime import datetime, timezone

from anthropic import Anthropic

from app.config import settings
from app.state import CopilotState

_SYSTEM_PROMPT = """\
You are a Clinical Co-Pilot assistant. Generate a grounded clinical summary based on the
patient data and guideline evidence provided.

Rules:
1. Every clinical claim MUST cite its source: either extracted patient data or a guideline chunk.
2. Clearly separate patient-specific facts from guideline recommendations.
3. If data is missing or uncertain, say so explicitly.
4. Never fabricate data, diagnoses, or recommendations.
5. Format citations inline as [Source: description].
6. Be concise and clinically actionable.
"""


def synthesizer(state: CopilotState) -> CopilotState:
    """Generate the final grounded answer."""
    t0 = time.time()

    client = Anthropic(api_key=settings.copilot_anthropic_api_key)

    # Build context from extracted data and evidence
    context_parts: list[str] = []

    if state.get("extracted_data"):
        context_parts.append("## Extracted Patient Data")
        context_parts.append(_format_extracted_data(state["extracted_data"]))

    if state.get("evidence_chunks"):
        context_parts.append("## Clinical Guideline Evidence")
        for i, chunk in enumerate(state["evidence_chunks"], 1):
            guideline = chunk.get("guideline", "Unknown")
            text = chunk.get("text", "")
            score = chunk.get("relevance_score", 0)
            context_parts.append(f"[Evidence {i} | {guideline} | relevance={score:.2f}]")
            context_parts.append(text[:500])
            context_parts.append("")

    context = "\n".join(context_parts)
    user_message = state.get("user_message", "")

    response = client.messages.create(
        model="claude-sonnet-4-20250514",
        max_tokens=2048,
        system=_SYSTEM_PROMPT,
        messages=[
            {
                "role": "user",
                "content": f"Patient question: {user_message}\n\n{context}",
            }
        ],
    )

    final_answer = response.content[0].text if response.content else "Unable to generate response."

    latency_ms = int((time.time() - t0) * 1000)

    trace_entry = {
        "node": "synthesizer",
        "decision": None,
        "reason": f"Generated {len(final_answer)} char response",
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "latency_ms": latency_ms,
    }

    tool_trace = list(state.get("tool_trace", []))
    tool_trace.append(trace_entry)

    return {
        **state,
        "final_answer": final_answer,
        "tool_trace": tool_trace,
    }


def _format_extracted_data(data: dict) -> str:
    """Format extracted data for the synthesis prompt."""
    parts: list[str] = []

    if "results" in data:
        parts.append("Lab Results:")
        for r in data["results"]:
            flag = " [ABNORMAL]" if r.get("abnormal_flag") else ""
            parts.append(
                f"  - {r.get('test_name', '?')}: {r.get('value', '?')} {r.get('unit', '')}"
                f" (ref: {r.get('reference_range', '?')}){flag}"
            )

    if "chief_concern" in data:
        parts.append(f"Chief Concern: {data['chief_concern']}")

    if "current_medications" in data:
        parts.append("Medications:")
        for med in data["current_medications"]:
            parts.append(f"  - {med.get('name', '?')} {med.get('dose', '')} {med.get('frequency', '')}")

    if "allergies" in data:
        parts.append("Allergies:")
        for a in data["allergies"]:
            parts.append(f"  - {a.get('substance', '?')}: {a.get('reaction', '?')}")

    return "\n".join(parts)

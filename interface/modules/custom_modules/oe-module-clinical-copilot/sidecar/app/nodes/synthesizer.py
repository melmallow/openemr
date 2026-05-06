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
1. Every clinical claim MUST cite its source using the exact format below.
2. Clearly separate patient-specific facts from guideline recommendations.
3. If data is missing or uncertain, say so explicitly.
4. Never fabricate data, diagnoses, or recommendations.
5. Be concise and clinically actionable.

Citation format — use EXACTLY one of these forms:
- For data from a patient document: [Source: Doc #ID - document name]
  Example: [Source: Doc #42 - Lab Report CBC Panel.pdf]
- For clinical guideline evidence: [Source: Guideline - guideline name]
  Example: [Source: Guideline - ADA Standards of Care 2024]
- For structured patient record data (when no source document is listed): [Source: Patient Record - section]
  Example: [Source: Patient Record - vitals]

Always prefer citing a specific document over generic "Patient Record" when documents are listed.
"""


def synthesizer(state: CopilotState) -> CopilotState:
    """Generate the final grounded answer."""
    t0 = time.time()

    client = Anthropic(api_key=settings.copilot_anthropic_api_key)

    # Build context from patient data, extracted data, and evidence
    context_parts: list[str] = []

    # Document references — tell the model which source documents exist
    doc_refs = state.get("document_references", [])
    if doc_refs:
        context_parts.append("## Source Documents on File")
        context_parts.append(
            "These documents have been uploaded and extracted for this patient. "
            "Cite them as [Source: Doc #ID - name] when referencing data from them."
        )
        for doc in doc_refs:
            doc_type = "Lab Report" if doc.get("category") == "Lab Report" else "Intake Form"
            context_parts.append(
                f"  - Doc #{doc.get('id', '?')} | {doc.get('name', 'Unknown')} | "
                f"{doc_type} | {doc.get('date', '')}"
            )
        context_parts.append("")

    if state.get("patient_context"):
        context_parts.append("## Patient Record (from OpenEMR)")
        context_parts.append(state["patient_context"])

    if state.get("extracted_data"):
        context_parts.append("## Extracted Document Data")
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
            detail = f"{med.get('name', '?')} {med.get('dose', '')} {med.get('frequency', '')}".strip()
            extras = []
            if med.get("route"):
                extras.append(med["route"])
            if med.get("reason"):
                extras.append(f"for {med['reason']}")
            if med.get("rxnorm"):
                extras.append(f"RxNorm:{med['rxnorm']}")
            if extras:
                detail += f" ({', '.join(extras)})"
            parts.append(f"  - {detail}")

    if "allergies" in data:
        parts.append("Allergies:")
        for a in data["allergies"]:
            detail = f"{a.get('substance', '?')}: {a.get('reaction', '?')}"
            if a.get("severity"):
                detail += f" [{a['severity']}]"
            parts.append(f"  - {detail}")

    if data.get("active_problems"):
        parts.append("Active Problems:")
        for p in data["active_problems"]:
            detail = p.get("condition", "?")
            codes = []
            if p.get("icd10"):
                codes.append(p["icd10"])
            if p.get("snomed_code"):
                codes.append(f"SNOMED:{p['snomed_code']}")
            if codes:
                detail += f" ({', '.join(codes)})"
            parts.append(f"  - {detail}")

    if data.get("surgical_history"):
        parts.append("Surgical History:")
        for s in data["surgical_history"]:
            parts.append(f"  - {s}")

    if data.get("social_history"):
        sh = data["social_history"]
        sh_parts = []
        if sh.get("tobacco"):
            sh_parts.append(f"Tobacco: {sh['tobacco']}")
        if sh.get("alcohol"):
            sh_parts.append(f"Alcohol: {sh['alcohol']}")
        if sh.get("exercise"):
            sh_parts.append(f"Exercise: {sh['exercise']}")
        if sh.get("occupation"):
            sh_parts.append(f"Occupation: {sh['occupation']}")
        if sh_parts:
            parts.append("Social History: " + "; ".join(sh_parts))

    if data.get("family_history"):
        parts.append("Family History:")
        for f in data["family_history"]:
            parts.append(f"  - {f.get('relation', '?')}: {f.get('condition', '?')}")

    return "\n".join(parts)
